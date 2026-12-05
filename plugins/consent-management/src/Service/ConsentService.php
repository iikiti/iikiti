<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDecision;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\Extension\ConsentManagement\Entity\ConsentGroup;
use iikiti\Extension\ConsentManagement\Entity\ConsentReceipt;
use iikiti\Extension\ConsentManagement\Entity\ConsentRecord;
use iikiti\Extension\ConsentManagement\Repository\ConsentGroupRepository;
use iikiti\Extension\ConsentManagement\Repository\ConsentReceiptRepository;
use iikiti\Extension\ConsentManagement\Repository\ConsentRecordRepository;
use iikiti\Extension\ConsentManagement\Repository\ConsentServiceDefinitionRepository;
use iikiti\Extension\ConsentManagement\Standards\Gpp\GppEncoderService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Core v2 Consent Management service: group-scoped consent storage,
 * immutable receipts with IP minimization, geo/state legal frameworks,
 * GPC auto-opt-out, IAB GPP/TCF/USP encoding, and AuditRecorder logging.
 */
final class ConsentService
{
	public const SESSION_COOKIE_NAME = 'iikiti_consent_sid';
	private const SUBJECT_ID_PATTERN = '/^[A-Za-z0-9._-]{8,128}$/D';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly Security $security,
		private readonly ConsentRecordRepository $recordRepository,
		private readonly ConsentReceiptRepository $receiptRepository,
		private readonly ConsentGroupRepository $groupRepository,
		private readonly ConsentServiceDefinitionRepository $serviceRepository,
		private readonly GeoLocationResolverInterface $geoResolver,
		private readonly LegalFrameworkRegistry $frameworkRegistry,
		private readonly GppEncoderService $gppEncoder,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire('%kernel.secret%')]
		private readonly string $signingSecret = '',
	) {
	}

	/**
	 * Resolve the ConsentGroup ID and effective config for a Site.
	 *
	 * @return array{groupId:int,group:?ConsentGroup,policyVersion:int,cookieDomain:?string,config:array<string,mixed>}
	 */
	public function resolveGroupContext(Site $site): array
	{
		$siteId = (int) ($site->getId() ?? 0);
		$group = $this->groupRepository->findForSiteId($siteId);
		$siteConfig = (array) $site->getConfiguration()->getPluginConfiguration('consent-management');

		if (null !== $group && null !== $group->getId()) {
			$merged = array_replace_recursive($this->defaultConfig(), $siteConfig, $group->getConfig());

			return [
				'groupId' => $group->getId(),
				'group' => $group,
				'policyVersion' => $group->getPolicyVersion(),
				'cookieDomain' => $group->getCookieDomain(),
				'config' => $merged,
			];
		}

		$merged = array_replace_recursive($this->defaultConfig(), $siteConfig);

		return [
			'groupId' => 0,
			'group' => null,
			'policyVersion' => max(1, (int) ($merged['version'] ?? 1)),
			'cookieDomain' => is_string($merged['cookie_domain'] ?? null) && '' !== trim($merged['cookie_domain']) ?
				trim($merged['cookie_domain']) :
				null,
			'config' => $merged,
		];
	}

	public function resolveDecision(Request $request, Site $site): ConsentDecision
	{
		$ctx = $this->resolveGroupContext($site);
		$geo = $this->geoResolver->resolve($request);
		$override = is_string($ctx['config']['framework_override'] ?? null) ? $ctx['config']['framework_override'] : null;
		$rule = $this->frameworkRegistry->resolve($geo, $override);
		$signals = $this->detectSignals($request);
		$gpcActive = true === ($signals['gpc'] ?? false);

		$siteId = (int) ($site->getId() ?? 0);
		$user = $this->security->getUser();
		$userId = $user instanceof User ? (int) $user->getId() : null;
		$subjectId = null === $userId ? $this->resolveSignedSubjectId($request, $ctx['groupId'], $siteId) : null;

		$record = $this->findRecord($ctx['groupId'], $userId, $subjectId, $siteId);
		if (null === $record) {
			$gpp = $this->gppEncoder->encode($rule, [ConsentCategory::NECESSARY => true], [], $signals, $ctx['config']);

			return new ConsentDecision(
				hasConsented: false,
				stale: true,
				categories: [ConsentCategory::NECESSARY => true],
				services: [],
				vendors: [],
				legalFramework: $rule->id,
				gppString: $gpp['gppString'],
				tcString: $gpp['tcString'],
				uspString: $gpp['uspString'],
				gpcActive: $gpcActive,
			);
		}

		$stale = $record->getPolicyVersion() !== $ctx['policyVersion'] || $record->isExpired();
		$categories = $record->getCategories();
		$effectiveGpc = $gpcActive || true === ($record->getSignals()['gpc'] ?? false);
		$gppString = $record->getGppString();
		$tcString = $record->getTcString();
		$uspString = $record->getUspString();

		// Enforce newly-enabled Sec-GPC: 1 over previously stored marketing consent.
		if ($rule->gpcMandatory && $gpcActive && true === ($categories[ConsentCategory::MARKETING] ?? false)) {
			$categories[ConsentCategory::MARKETING] = false;
			$reEncoded = $this->gppEncoder->encode($rule, $categories, $record->getVendors(), $signals, $ctx['config']);
			$gppString = $reEncoded['gppString'];
			$tcString = $reEncoded['tcString'];
			$uspString = $reEncoded['uspString'];
		}

		return new ConsentDecision(
			hasConsented: !$stale,
			stale: $stale,
			categories: $categories,
			services: $record->getServices(),
			vendors: $record->getVendors(),
			legalFramework: $record->getLegalFramework(),
			gppString: $gppString,
			tcString: $tcString,
			uspString: $uspString,
			gpcActive: $effectiveGpc,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getBootstrapPayload(Request $request, Site $site): array
	{
		$ctx = $this->resolveGroupContext($site);
		$geo = $this->geoResolver->resolve($request);
		$override = is_string($ctx['config']['framework_override'] ?? null) ? $ctx['config']['framework_override'] : null;
		$rule = $this->frameworkRegistry->resolve($geo, $override);
		$state = $this->getState($request, $site);

		$services = array_map(
			static fn ($s): array => $s->toArray(),
			$this->serviceRepository->findEnabledForGroup($ctx['group']?->getId()),
		);
		if ([] === $services) {
			$services = BuiltinServiceCatalog::all();
		}

		$leakToken = null;
		$sampleRate = max(0.0, min(0.25, (float) ($ctx['config']['leak_monitor_sample_rate'] ?? 0.05)));
		if (true === ($ctx['config']['leak_monitor_enabled'] ?? false) && (mt_rand(1, 10000) / 10000) <= $sampleRate) {
			$leakToken = $this->signLeakMonitorToken((int) ($site->getId() ?? 0));
		}

		return [
			'policyVersion' => $ctx['policyVersion'],
			'consentGroupId' => $ctx['groupId'],
			'geo' => ['country' => $geo->country, 'region' => $geo->region, 'source' => $geo->source],
			'legalFramework' => $rule->toArray(),
			'banner' => $ctx['config']['banner'] ?? [],
			'categories' => $ctx['config']['categories'] ?? ConsentCategory::STANDARD_CATEGORIES,
			'services' => $services,
			'consentMode' => [
				'mode' => $ctx['config']['consent_mode'] ?? 'basic',
				'urlPassthrough' => (bool) ($ctx['config']['url_passthrough'] ?? false),
				'adsDataRedaction' => (bool) ($ctx['config']['ads_data_redaction'] ?? true),
			],
			'leakMonitor' => [
				'enabled' => (bool) ($ctx['config']['leak_monitor_enabled'] ?? false),
				'sampleRate' => (float) ($ctx['config']['leak_monitor_sample_rate'] ?? 0.05),
				'token' => $leakToken,
			],
			'state' => $state,
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getState(Request $request, Site $site): array
	{
		$ctx = $this->resolveGroupContext($site);
		$geo = $this->geoResolver->resolve($request);
		$override = is_string($ctx['config']['framework_override'] ?? null) ? $ctx['config']['framework_override'] : null;
		$rule = $this->frameworkRegistry->resolve($geo, $override);
		$signals = $this->detectSignals($request);

		$siteId = (int) ($site->getId() ?? 0);
		$user = $this->security->getUser();
		$userId = $user instanceof User ? (int) $user->getId() : null;
		$subjectId = null === $userId ? $this->resolveSignedSubjectId($request, $ctx['groupId'], $siteId) : null;
		$record = $this->findRecord($ctx['groupId'], $userId, $subjectId, $siteId);

		if (null === $record) {
			$gpp = $this->gppEncoder->encode($rule, [ConsentCategory::NECESSARY => true], [], $signals, $ctx['config']);

			return [
				'hasConsented' => false,
				'stale' => true,
				'policyVersion' => 0,
				'configVersion' => $ctx['policyVersion'],
				'categories' => $this->normalizeCategories([]),
				'services' => [],
				'vendors' => [],
				'legalFramework' => $rule->id,
				'geoCountry' => $geo->country,
				'geoRegion' => $geo->region,
				'signals' => $signals,
				'gppString' => $gpp['gppString'],
				'tcString' => $gpp['tcString'],
				'uspString' => $gpp['uspString'],
				'proofToken' => null,
				'consentedAt' => null,
				'expiresAt' => null,
				'userId' => $userId,
				'subjectId' => $subjectId,
			];
		}

		$stale = $record->getPolicyVersion() !== $ctx['policyVersion'] || $record->isExpired();

		return [
			'hasConsented' => !$stale,
			'stale' => $stale,
			'policyVersion' => $record->getPolicyVersion(),
			'configVersion' => $ctx['policyVersion'],
			'categories' => $record->getCategories(),
			'services' => $record->getServices(),
			'vendors' => $record->getVendors(),
			'legalFramework' => $record->getLegalFramework(),
			'geoCountry' => $record->getGeoCountry(),
			'geoRegion' => $record->getGeoRegion(),
			'signals' => $record->getSignals(),
			'gppString' => $record->getGppString(),
			'tcString' => $record->getTcString(),
			'uspString' => $record->getUspString(),
			'proofToken' => $record->getLatestProofToken(),
			'consentedAt' => $record->getConsentedAt()->format(\DateTimeInterface::ATOM),
			'expiresAt' => $record->getExpiresAt()->format(\DateTimeInterface::ATOM),
			'userId' => $record->getUserId(),
			'subjectId' => $record->getSubjectId(),
		];
	}

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return array<string,mixed>
	 */
	public function record(array $payload, Request $request, Site $site, string $eventType = 'granted'): array
	{
		$ctx = $this->resolveGroupContext($site);
		$siteId = (int) ($site->getId() ?? 0);
		$geo = $this->geoResolver->resolve($request);
		$override = is_string($ctx['config']['framework_override'] ?? null) ? $ctx['config']['framework_override'] : null;
		$rule = $this->frameworkRegistry->resolve($geo, $override);
		$signals = $this->detectSignals($request);

		$categories = $this->normalizeCategories($payload['categories'] ?? []);
		$explicitGpcOverride = true === ($payload['overrideGpc'] ?? false);
		if ($rule->gpcMandatory && true === ($signals['gpc'] ?? false) && !$explicitGpcOverride) {
			$categories[ConsentCategory::MARKETING] = false;
		}

		$services = [];
		if (is_array($payload['services'] ?? null)) {
			foreach (array_slice($payload['services'], 0, 100, true) as $key => $val) {
				if (is_string($key) && '' !== trim($key)) {
					$services[substr(trim($key), 0, 64)] = (bool) $val;
				}
			}
		}

		$vendors = [];
		if (is_array($payload['vendors'] ?? null)) {
			foreach (array_slice($payload['vendors'], 0, 1000, true) as $id => $val) {
				if (is_numeric($id) && (int) $id > 0) {
					$vendors[(int) $id] = (bool) $val;
				}
			}
		}

		$user = $this->security->getUser();
		$userId = $user instanceof User ? (int) $user->getId() : null;
		$subjectId = null === $userId ? $this->resolveSignedSubjectId($request, $ctx['groupId'], $siteId) : null;
		if (null === $userId && null === $subjectId) {
			$subjectId = bin2hex(random_bytes(16));
		}

		$record = $this->findRecord($ctx['groupId'], $userId, $subjectId, $siteId);
		$isNew = null === $record;
		$before = $isNew ? null : $record->getCategories();
		if ($isNew) {
			$record = new ConsentRecord();
			$record->setConsentGroupId($ctx['groupId']);
			$record->setSiteId($siteId);
			$record->setUserId($userId);
			$record->setSubjectId($subjectId);
		}

		$encoded = $this->gppEncoder->encode($rule, $categories, $vendors, $signals, $ctx['config']);
		$proofToken = bin2hex(random_bytes(16));
		$now = new \DateTimeImmutable();
		$ttlDays = max(1, (int) ($ctx['config']['retention_days'] ?? $rule->defaultRetentionDays));

		$record->setSiteId($siteId);
		$record->setPolicyVersion($ctx['policyVersion']);
		$record->setCategories($categories);
		$record->setServices($services);
		$record->setVendors($vendors);
		$record->setLegalFramework($rule->id);
		$record->setGeoCountry($geo->country);
		$record->setGeoRegion($geo->region);
		$record->setSignals($signals);
		$record->setGppString($encoded['gppString']);
		$record->setTcString($encoded['tcString']);
		$record->setUspString($encoded['uspString']);
		$record->setLatestProofToken($proofToken);
		$record->setConsentedAt($now);
		$record->setExpiresAt($now->modify(sprintf('+%d days', $ttlDays)));
		$record->touch();

		$this->entityManager->persist($record);
		$this->entityManager->flush();

		$resolvedEventType = 'withdrawn' === $eventType ? 'withdrawn' : ($isNew ? 'granted' : 'updated');
		$bannerCopyHash = hash('sha256', (string) json_encode($ctx['config']['banner'] ?? []));
		$storedIp = $this->minimizeIp($request->getClientIp(), (bool) ($ctx['config']['store_raw_ip'] ?? false));

		$receipt = new ConsentReceipt(
			consentRecordId: $record->getId(),
			consentGroupId: $ctx['groupId'],
			siteId: $siteId,
			userId: $userId,
			subjectId: $subjectId,
			eventType: $resolvedEventType,
			proofToken: $proofToken,
			policyVersion: $ctx['policyVersion'],
			categories: $categories,
			services: $services,
			vendors: $vendors,
			legalFramework: $rule->id,
			geoCountry: $geo->country,
			geoRegion: $geo->region,
			signals: $signals,
			gppString: $encoded['gppString'],
			tcString: $encoded['tcString'],
			uspString: $encoded['uspString'],
			bannerCopyHash: $bannerCopyHash,
			ipAddress: $storedIp,
			userAgent: null !== $request->headers->get('User-Agent') ? substr($request->headers->get('User-Agent'), 0, 255) : null,
		);
		$this->entityManager->persist($receipt);
		$this->entityManager->flush();

		$auditAction = match ($resolvedEventType) {
			'withdrawn' => 'consent_withdrawn',
			'granted' => 'consent_granted',
			default => 'consent_updated',
		};
		$this->auditRecorder->record(
			summary: sprintf('Consent %s (framework %s, proof %s)', $resolvedEventType, $rule->id, $proofToken),
			action: $auditAction,
			objectType: 'ConsentRecord',
			objectId: $record->getId(),
			beforeState: $before,
			afterState: $categories,
			details: ['proof_token' => $proofToken, 'legal_framework' => $rule->id, 'consent_group_id' => $ctx['groupId']],
			siteId: $siteId,
		);

		return [
			'proofToken' => $proofToken,
			'categories' => $categories,
			'services' => $services,
			'vendors' => $vendors,
			'legalFramework' => $rule->id,
			'policyVersion' => $ctx['policyVersion'],
			'configVersion' => $ctx['policyVersion'],
			'stale' => false,
			'gppString' => $encoded['gppString'],
			'tcString' => $encoded['tcString'],
			'uspString' => $encoded['uspString'],
			'subjectId' => $subjectId,
			'cookieDomain' => $ctx['cookieDomain'],
			'consentGroupId' => $ctx['groupId'],
			'consentedAt' => $now->format(\DateTimeInterface::ATOM),
			'expiresAt' => $record->getExpiresAt()->format(\DateTimeInterface::ATOM),
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public function withdraw(Request $request, Site $site): array
	{
		return $this->record(
			[
				'categories' => [
					ConsentCategory::NECESSARY => true,
					ConsentCategory::FUNCTIONAL => false,
					ConsentCategory::ANALYTICS => false,
					ConsentCategory::MARKETING => false,
					ConsentCategory::EMBEDDED_MEDIA => false,
				],
				'services' => [],
				'vendors' => [],
			],
			$request,
			$site,
			'withdrawn',
		);
	}

	public function signSubjectId(string $subjectId, int $consentGroupId, int $siteId = 0): ?string
	{
		if ('' === $this->signingSecret || 1 !== preg_match(self::SUBJECT_ID_PATTERN, $subjectId)) {
			return null;
		}

		$scope = $consentGroupId > 0 ? 'g:'.$consentGroupId : 's:'.$siteId;
		$sig = rtrim(strtr(base64_encode(hash_hmac(
			'sha256',
			"iikiti-consent-v2\0".$scope."\0".$subjectId,
			$this->signingSecret,
			true,
		)), '+/', '-_'), '=');

		return $subjectId.'.'.$sig;
	}

	public function resolveSignedSubjectId(Request $request, int $consentGroupId, int $siteId = 0): ?string
	{
		if ('' === $this->signingSecret) {
			return null;
		}
		$cookie = $request->cookies->get(self::SESSION_COOKIE_NAME);
		if (!is_string($cookie) || '' === $cookie) {
			return null;
		}
		$dot = strrpos($cookie, '.');
		if (false === $dot) {
			return null;
		}
		$subjectId = substr($cookie, 0, $dot);
		$expected = $this->signSubjectId($subjectId, $consentGroupId, $siteId);

		return null !== $expected && hash_equals($expected, $cookie) ? $subjectId : null;
	}

	public function signLeakMonitorToken(int $siteId): ?string
	{
		if ('' === $this->signingSecret) {
			return null;
		}
		$exp = time() + 900;
		$payload = $siteId.':'.$exp;
		$sig = hash_hmac('sha256', 'iikiti-leak-token:'.$payload, $this->signingSecret);

		return base64_encode($payload.':'.$sig);
	}

	public function verifyLeakMonitorToken(string $token, int $siteId): bool
	{
		if ('' === $this->signingSecret) {
			return false;
		}
		$decoded = base64_decode($token, true);
		if (false === $decoded) {
			return false;
		}
		$parts = explode(':', $decoded);
		if (3 !== count($parts)) {
			return false;
		}
		[$tokSiteId, $exp, $sig] = $parts;
		if ((int) $tokSiteId !== $siteId || (int) $exp < time()) {
			return false;
		}
		$expected = hash_hmac('sha256', 'iikiti-leak-token:'.$tokSiteId.':'.$exp, $this->signingSecret);

		return hash_equals($expected, $sig);
	}

	/**
	 * @return array{gpc?:bool,dnt?:bool}
	 */
	public function detectSignals(Request $request): array
	{
		$signals = [];
		$gpc = $request->headers->get('Sec-GPC');
		if ('1' === $gpc || 'true' === $gpc) {
			$signals['gpc'] = true;
		}
		if ('1' === $request->headers->get('DNT')) {
			$signals['dnt'] = true;
		}

		return $signals;
	}

	public function findReceiptForRequest(string $proofToken, Request $request, Site $site): ?ConsentReceipt
	{
		$receipt = $this->receiptRepository->findByProofToken($proofToken);
		if (null === $receipt) {
			return null;
		}
		$siteId = (int) ($site->getId() ?? 0);
		$ctx = $this->resolveGroupContext($site);
		if ($receipt->getConsentGroupId() !== $ctx['groupId']) {
			return null;
		}
		if (0 === $ctx['groupId'] && $receipt->getSiteId() !== $siteId) {
			return null;
		}
		$user = $this->security->getUser();
		$userId = $user instanceof User ? (int) $user->getId() : null;
		$subjectId = $this->resolveSignedSubjectId($request, $ctx['groupId'], $siteId);

		if (null !== $userId && $receipt->getUserId() === $userId) {
			return $receipt;
		}
		if (null === $receipt->getUserId() && null !== $subjectId && $receipt->getSubjectId() === $subjectId) {
			return $receipt;
		}

		return null;
	}

	private function findRecord(int $consentGroupId, ?int $userId, ?string $subjectId, int $siteId = 0): ?ConsentRecord
	{
		if (null !== $userId) {
			return $this->recordRepository->findForUser($consentGroupId, $userId, $siteId);
		}
		if (null !== $subjectId) {
			return $this->recordRepository->findForSubject($consentGroupId, $subjectId, $siteId);
		}

		return null;
	}

	/**
	 * @return array<string,bool>
	 */
	private function normalizeCategories(mixed $raw): array
	{
		$normalized = [
			ConsentCategory::NECESSARY => true,
			ConsentCategory::FUNCTIONAL => false,
			ConsentCategory::ANALYTICS => false,
			ConsentCategory::MARKETING => false,
			ConsentCategory::EMBEDDED_MEDIA => false,
		];
		if (!is_array($raw)) {
			return $normalized;
		}
		foreach ($raw as $key => $val) {
			if (is_string($key) && ConsentCategory::isValid($key)) {
				$normalized[$key] = ConsentCategory::NECESSARY === $key ? true : (bool) $val;
			}
		}

		return $normalized;
	}

	private function minimizeIp(?string $ip, bool $storeRaw): ?string
	{
		if (null === $ip || '' === $ip) {
			return null;
		}
		if ($storeRaw) {
			return $ip;
		}
		// Default GDPR Art. 17 minimization: subnet truncation (/24 IPv4, /48 IPv6)
		$packed = @inet_pton($ip);
		if (false !== $packed) {
			if (4 === strlen($packed)) {
				$truncated = inet_ntop(substr($packed, 0, 3)."\x00");

				return is_string($truncated) ? $truncated.'/24' : null;
			}
			if (16 === strlen($packed)) {
				$truncated = inet_ntop(substr($packed, 0, 6).str_repeat("\x00", 10));

				return is_string($truncated) ? $truncated.'/48' : null;
			}
		}

		return null;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function defaultConfig(): array
	{
		return [
			'version' => 1,
			'blocking_mode' => 'balanced',
			'consent_mode' => 'basic',
			'url_passthrough' => false,
			'ads_data_redaction' => true,
			'tcf_cmp_id' => 0,
			'tcf_cmp_version' => 1,
			'store_raw_ip' => false,
			'leak_monitor_enabled' => false,
			'leak_monitor_sample_rate' => 0.05,
			'banner' => [
				'layout' => 'bar-bottom',
				'title' => 'We value your privacy',
				'description' => 'We use cookies and similar technologies to run this site, measure performance, and display embedded media. You can accept, reject, or customize your preferences at any time.',
				'acceptAllLabel' => 'Accept All',
				'rejectAllLabel' => 'Reject All',
				'customizeLabel' => 'Customize',
				'saveLabel' => 'Save Preferences',
				'doNotSellLabel' => 'Your Privacy Choices',
				'privacyPolicyUrl' => '/privacy-policy',
				'theme' => [],
			],
		];
	}
}
