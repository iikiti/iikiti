<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Controller\Api\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\ContentHealth\Entity\ContentHealthComplianceOverride;
use iikiti\Extension\ContentHealth\Entity\ContentHealthGlossaryTerm;
use iikiti\Extension\ContentHealth\Entity\ContentHealthRegulatoryRule;
use iikiti\Extension\ContentHealth\Entity\ContentHealthStyleGuide;
use iikiti\Extension\ContentHealth\Service\BrandLint\BrandComplianceLinterService;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/content-health')]
#[IsGranted('ROLE_EDITOR')]
final class BrandComplianceAdminController extends AbstractController
{
	/** @var list<string> */
	private const EDITOR_ROLES = ['ROLE_EDITOR', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	/** @var list<string> */
	private const ADMIN_ROLES = ['ROLE_ADMIN', 'ROLE_SYSTEM'];

	/** @var list<string> */
	private const OVERRIDE_ROLES = ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	private const MAX_OVERRIDDEN_CODES = 50;
	private const MAX_PREVIEW_TEXT_BYTES = 200_000;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SiteRepository $sites,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly PluginActivationChecker $activationChecker,
		private readonly ContentHealthSettings $settings,
		private readonly BrandComplianceLinterService $linter,
		private readonly AuditRecorder $audit,
	) {
	}

	#[Route('/style-guide', name: 'api_admin_ch_style_guide_get', methods: ['GET'])]
	public function getStyleGuide(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$locale = ContentHealthStyleGuide::normalizeLocale($request->query->get('locale'));

		$guide = $this->entityManager->getRepository(ContentHealthStyleGuide::class)->findOneBy([
			'siteId' => $siteId,
			'locale' => $locale,
		]);

		return $this->json([
			'siteId' => $siteId,
			'locale' => $locale,
			'item' => $guide instanceof ContentHealthStyleGuide ? $guide->toArray() : null,
		]);
	}

	#[Route('/style-guide', name: 'api_admin_ch_style_guide_put', methods: ['PUT'])]
	public function putStyleGuide(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$locale = ContentHealthStyleGuide::normalizeLocale(is_string($payload['locale'] ?? null) ? $payload['locale'] : '');

		$guide = $this->entityManager->getRepository(ContentHealthStyleGuide::class)->findOneBy([
			'siteId' => $siteId,
			'locale' => $locale,
		]);
		if (!$guide instanceof ContentHealthStyleGuide) {
			$guide = new ContentHealthStyleGuide($siteId, $locale);
			$this->entityManager->persist($guide);
		}

		if (is_string($payload['brandVoiceSummary'] ?? null)) {
			$guide->setBrandVoiceSummary($payload['brandVoiceSummary']);
		}
		if (is_string($payload['targetAudience'] ?? null)) {
			$guide->setTargetAudience($payload['targetAudience']);
		}
		if (is_string($payload['formality'] ?? null)) {
			$guide->setFormality($payload['formality']);
		}
		if (array_key_exists('readingLevelTarget', $payload)) {
			$guide->setReadingLevelTarget(is_numeric($payload['readingLevelTarget']) ? (int) $payload['readingLevelTarget'] : null);
		}
		if (array_key_exists('maxSentenceWords', $payload)) {
			$guide->setMaxSentenceWords(is_numeric($payload['maxSentenceWords']) ? (int) $payload['maxSentenceWords'] : null);
		}
		if (array_key_exists('maxExclamationPer100Words', $payload)) {
			$guide->setMaxExclamationPer100Words(is_numeric($payload['maxExclamationPer100Words']) ? (int) $payload['maxExclamationPer100Words'] : null);
		}
		if (isset($payload['disallowAllCaps'])) {
			$guide->setDisallowAllCaps((bool) $payload['disallowAllCaps']);
		}
		if (array_key_exists('passiveVoiceMaxPct', $payload)) {
			$guide->setPassiveVoiceMaxPct(is_numeric($payload['passiveVoiceMaxPct']) ? (int) $payload['passiveVoiceMaxPct'] : null);
		}
		if (is_array($payload['toneTraits'] ?? null)) {
			$guide->setToneTraits(array_values(array_filter($payload['toneTraits'], 'is_string')));
		}
		if (is_array($payload['dosList'] ?? null)) {
			$guide->setDosList(array_values(array_filter($payload['dosList'], 'is_string')));
		}
		if (is_array($payload['dontsList'] ?? null)) {
			$guide->setDontsList(array_values(array_filter($payload['dontsList'], 'is_string')));
		}
		if (isset($payload['enabled'])) {
			$guide->setEnabled((bool) $payload['enabled']);
		}

		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(['error' => 'A style guide already exists for this locale.'], Response::HTTP_CONFLICT);
		}
		$this->linter->invalidateSiteCache($siteId);

		$this->audit->record(
			summary: sprintf('Updated brand style guide for locale "%s".', '' !== $locale ? $locale : 'default'),
			action: 'health_style_guide_update',
			objectType: 'content_health_style_guide',
			objectId: $guide->getId(),
			siteId: $siteId,
		);

		return $this->privateJson(['item' => $guide->toArray()]);
	}

	#[Route('/glossary', name: 'api_admin_ch_glossary_list', methods: ['GET'])]
	public function listGlossary(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$terms = $this->entityManager->getRepository(ContentHealthGlossaryTerm::class)->findBy(
			['siteId' => $siteId],
			['phrase' => 'ASC', 'id' => 'ASC'],
		);

		return $this->json([
			'items' => array_map(static fn (ContentHealthGlossaryTerm $t): array => $t->toArray(), $terms),
		]);
	}

	#[Route('/glossary', name: 'api_admin_ch_glossary_create', methods: ['POST'])]
	public function createGlossaryTerm(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_string($payload['phrase'] ?? null) || '' === trim($payload['phrase'])) {
			return $this->json(['error' => 'A non-empty phrase is required.'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$locale = ContentHealthStyleGuide::normalizeLocale(is_string($payload['locale'] ?? null) ? $payload['locale'] : '');
		$normalized = ContentHealthGlossaryTerm::normalizePhrase($payload['phrase']);

		$existing = $this->entityManager->getRepository(ContentHealthGlossaryTerm::class)->findOneBy([
			'siteId' => $siteId,
			'locale' => $locale,
			'normalizedPhrase' => $normalized,
		]);
		if ($existing instanceof ContentHealthGlossaryTerm) {
			return $this->json(['error' => 'Glossary term already exists for this locale.'], Response::HTTP_CONFLICT);
		}

		$term = new ContentHealthGlossaryTerm($siteId, $payload['phrase'], $locale);
		$this->hydrateGlossaryTerm($term, $payload);

		$this->entityManager->persist($term);
		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(['error' => 'Glossary term already exists for this locale.'], Response::HTTP_CONFLICT);
		}
		$this->linter->invalidateSiteCache($siteId);

		$this->audit->record(
			summary: sprintf('Added glossary term "%s" (%s).', $term->getPhrase(), $term->getRuleType()),
			action: 'health_glossary_update',
			objectType: 'content_health_glossary_term',
			objectId: $term->getId(),
			siteId: $siteId,
		);

		return $this->privateJson(['item' => $term->toArray()], Response::HTTP_CREATED);
	}

	#[Route('/glossary/{id}', name: 'api_admin_ch_glossary_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
	public function updateGlossaryTerm(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$term = $this->entityManager->getRepository(ContentHealthGlossaryTerm::class)->find($id);
		if (!$term instanceof ContentHealthGlossaryTerm || $term->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Glossary term not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		if (is_string($payload['phrase'] ?? null) && '' !== trim($payload['phrase'])) {
			$term->setPhrase($payload['phrase']);
		}
		if (array_key_exists('locale', $payload)) {
			$term->setLocale(is_string($payload['locale']) ? $payload['locale'] : '');
		}
		$this->hydrateGlossaryTerm($term, $payload);

		$conflict = $this->entityManager->getRepository(ContentHealthGlossaryTerm::class)->findOneBy([
			'siteId' => $siteId,
			'locale' => $term->getLocale(),
			'normalizedPhrase' => $term->getNormalizedPhrase(),
		]);
		if ($conflict instanceof ContentHealthGlossaryTerm && $conflict->getId() !== $term->getId()) {
			return $this->privateJson(['error' => 'Glossary term already exists for this locale.'], Response::HTTP_CONFLICT);
		}

		try {
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(['error' => 'Glossary term already exists for this locale.'], Response::HTTP_CONFLICT);
		}
		$this->linter->invalidateSiteCache($siteId);

		$this->audit->record(
			summary: sprintf('Updated glossary term "%s".', $term->getPhrase()),
			action: 'health_glossary_update',
			objectType: 'content_health_glossary_term',
			objectId: $term->getId(),
			siteId: $siteId,
		);

		return $this->privateJson(['item' => $term->toArray()]);
	}

	#[Route('/glossary/{id}', name: 'api_admin_ch_glossary_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function deleteGlossaryTerm(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$term = $this->entityManager->getRepository(ContentHealthGlossaryTerm::class)->find($id);
		if (!$term instanceof ContentHealthGlossaryTerm || $term->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Glossary term not found.'], Response::HTTP_NOT_FOUND);
		}

		$phrase = $term->getPhrase();
		$this->entityManager->remove($term);
		$this->entityManager->flush();
		$this->linter->invalidateSiteCache($siteId);

		$this->audit->record(
			summary: sprintf('Deleted glossary term "%s".', $phrase),
			action: 'health_glossary_update',
			objectType: 'content_health_glossary_term',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/regulatory-rules', name: 'api_admin_ch_reg_rules_list', methods: ['GET'])]
	public function listRegulatoryRules(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$rules = $this->entityManager->getRepository(ContentHealthRegulatoryRule::class)->findBy(
			['siteId' => $siteId],
			['priority' => 'ASC', 'id' => 'ASC'],
		);

		return $this->json([
			'items' => array_map(static fn (ContentHealthRegulatoryRule $r): array => $r->toArray(), $rules),
		]);
	}

	#[Route('/regulatory-rules', name: 'api_admin_ch_reg_rules_create', methods: ['POST'])]
	public function createRegulatoryRule(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload) || !is_string($payload['name'] ?? null) || '' === trim($payload['name'])) {
			return $this->json(['error' => 'A non-empty rule name is required.'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$kind = is_string($payload['ruleKind'] ?? null) ? $payload['ruleKind'] : ContentHealthRegulatoryRule::KIND_PROHIBITED_CLAIM;
		$rule = new ContentHealthRegulatoryRule($siteId, $payload['name'], $kind);
		$this->hydrateRegulatoryRule($rule, $payload);

		if (ContentHealthRegulatoryRule::KIND_REQUIRED_DISCLAIMER === $rule->getRuleKind() && null === $rule->getRequiredDisclaimerText()) {
			return $this->json(['error' => 'requiredDisclaimerText is required for required_disclaimer rules.'], Response::HTTP_BAD_REQUEST);
		}

		$this->entityManager->persist($rule);
		$this->entityManager->flush();
		$this->linter->invalidateSiteCache($siteId);

		$this->audit->record(
			summary: sprintf('Created regulatory rule "%s" (%s).', $rule->getName(), $rule->getRuleKind()),
			action: 'health_reg_rule_update',
			objectType: 'content_health_regulatory_rule',
			objectId: $rule->getId(),
			siteId: $siteId,
		);

		return $this->json(['item' => $rule->toArray()], Response::HTTP_CREATED);
	}

	#[Route('/regulatory-rules/{id}', name: 'api_admin_ch_reg_rules_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
	public function updateRegulatoryRule(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$rule = $this->entityManager->getRepository(ContentHealthRegulatoryRule::class)->find($id);
		if (!$rule instanceof ContentHealthRegulatoryRule || $rule->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Regulatory rule not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		if (is_string($payload['name'] ?? null) && '' !== trim($payload['name'])) {
			$rule->setName($payload['name']);
		}
		if (is_string($payload['ruleKind'] ?? null)) {
			$rule->setRuleKind($payload['ruleKind']);
		}
		$this->hydrateRegulatoryRule($rule, $payload);

		if (ContentHealthRegulatoryRule::KIND_REQUIRED_DISCLAIMER === $rule->getRuleKind() && null === $rule->getRequiredDisclaimerText()) {
			return $this->privateJson(['error' => 'requiredDisclaimerText is required for required_disclaimer rules.'], Response::HTTP_BAD_REQUEST);
		}

		$this->entityManager->flush();
		$this->linter->invalidateSiteCache($siteId);

		$this->audit->record(
			summary: sprintf('Updated regulatory rule "%s".', $rule->getName()),
			action: 'health_reg_rule_update',
			objectType: 'content_health_regulatory_rule',
			objectId: $rule->getId(),
			siteId: $siteId,
		);

		return $this->privateJson(['item' => $rule->toArray()]);
	}

	#[Route('/regulatory-rules/{id}', name: 'api_admin_ch_reg_rules_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function deleteRegulatoryRule(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::ADMIN_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$rule = $this->entityManager->getRepository(ContentHealthRegulatoryRule::class)->find($id);
		if (!$rule instanceof ContentHealthRegulatoryRule || $rule->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Regulatory rule not found.'], Response::HTTP_NOT_FOUND);
		}

		$name = $rule->getName();
		$this->entityManager->remove($rule);
		$this->entityManager->flush();
		$this->linter->invalidateSiteCache($siteId);

		$this->audit->record(
			summary: sprintf('Deleted regulatory rule "%s".', $name),
			action: 'health_reg_rule_update',
			objectType: 'content_health_regulatory_rule',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/compliance-overrides', name: 'api_admin_ch_overrides_list', methods: ['GET'])]
	public function listOverrides(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$overrides = $this->entityManager->getRepository(ContentHealthComplianceOverride::class)->findBy(
			['siteId' => $siteId],
			['createdAt' => 'DESC'],
			50,
		);

		return $this->json([
			'items' => array_map(static fn (ContentHealthComplianceOverride $o): array => $o->toArray(), $overrides),
		]);
	}

	#[Route('/compliance-overrides', name: 'api_admin_ch_overrides_create', methods: ['POST'])]
	public function createOverride(Request $request): JsonResponse
	{
		[$site, $error, $actor] = $this->resolveAuthorizedSiteWithActor($request, self::OVERRIDE_ROLES);
		if (null !== $error || null === $site || null === $site->getId() || !$actor instanceof User) {
			return $error ?? $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$objectId = is_numeric($payload['objectId'] ?? null) ? (int) $payload['objectId'] : 0;
		$contentLocale = ContentHealthStyleGuide::normalizeLocale(is_string($payload['contentLocale'] ?? null) ? $payload['contentLocale'] : '');
		$reason = is_string($payload['reason'] ?? null) ? trim($payload['reason']) : '';
		$overriddenCodes = is_array($payload['overriddenCodes'] ?? null) ?
			array_values(array_unique(array_filter(array_map('trim', array_filter($payload['overriddenCodes'], 'is_string')), static fn (string $c): bool => '' !== $c))) :
			[];

		if ($objectId <= 0 || [] === $overriddenCodes) {
			return $this->privateJson(['error' => 'objectId and at least one overriddenCode are required.'], Response::HTTP_BAD_REQUEST);
		}
		if (count($overriddenCodes) > self::MAX_OVERRIDDEN_CODES) {
			return $this->privateJson(['error' => sprintf('Cannot override more than %d codes at once.', self::MAX_OVERRIDDEN_CODES)], Response::HTTP_BAD_REQUEST);
		}
		if (mb_strlen($reason, 'UTF-8') < 10) {
			return $this->privateJson(['error' => 'Override reason must be at least 10 characters.'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$siteSettings = $this->settings->forSite($site);
		if (!$siteSettings['brand_lint_allow_pii_override']) {
			foreach ($overriddenCodes as $code) {
				if (str_starts_with(strtolower($code), 'pii_')) {
					return $this->privateJson(['error' => 'PII findings cannot be overridden under this site policy.'], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
			}
		}

		$object = $this->entityManager->find(DbObject::class, $objectId);
		if (!$object instanceof DbObject || (int) $object->getSiteId() !== $siteId) {
			return $this->privateJson(['error' => 'Target object not found in this site.'], Response::HTTP_NOT_FOUND);
		}

		// Derive authoritative objectType from the loaded entity (never trust client-supplied type).
		$objectType = strtolower((new \ReflectionClass($object))->getShortName());
		if ([] === $this->linter->extractSegments($object, '' !== $contentLocale ? $contentLocale : null, draft: true)) {
			return $this->privateJson(['error' => 'Target object does not support brand compliance linting.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		// Compute authoritative server-side contentHash from the draft object.
		$report = $this->linter->lintObject($object, $site, '' !== $contentLocale ? $contentLocale : null, draft: true);
		$ttlHours = $siteSettings['brand_lint_override_ttl_hours'];
		$expiresAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d hours', $ttlHours));

		$override = new ContentHealthComplianceOverride(
			siteId: $siteId,
			objectType: $objectType,
			objectId: $objectId,
			contentLocale: $contentLocale,
			contentHash: $report->contentHash,
			overriddenCodes: $overriddenCodes,
			reason: $reason,
			grantedByUserId: (int) ($actor->getId() ?? 0),
			expiresAt: $expiresAt,
		);

		$this->entityManager->persist($override);
		$this->entityManager->flush();

		$this->audit->record(
			summary: sprintf('Granted compliance override for %s #%d (%d code(s), expires %s).', $objectType, $objectId, count($override->getOverriddenCodes()), $expiresAt->format('Y-m-d H:i\Z')),
			action: 'health_brand_override',
			objectType: $objectType,
			objectId: $objectId,
			siteId: $siteId,
			details: [
				'overrideId' => $override->getId(),
				'contentHash' => $report->contentHash,
				'codes' => $override->getOverriddenCodes(),
				'reason' => $override->getReason(),
			],
		);

		return $this->privateJson(['item' => $override->toArray()], Response::HTTP_CREATED);
	}

	#[Route('/brand-lint/preview', name: 'api_admin_ch_brand_lint_preview', methods: ['POST'])]
	public function previewBrandLint(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request, self::EDITOR_ROLES);
		if (null !== $error || null === $site || null === $site->getId()) {
			return $error ?? $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$locale = is_string($payload['locale'] ?? null) && '' !== trim($payload['locale']) ? trim($payload['locale']) : null;

		if (is_numeric($payload['objectId'] ?? null) && (int) $payload['objectId'] > 0) {
			$object = $this->entityManager->find(DbObject::class, (int) $payload['objectId']);
			if (!$object instanceof DbObject || (int) $object->getSiteId() !== $siteId) {
				return $this->json(['error' => 'Object not found in this site.'], Response::HTTP_NOT_FOUND);
			}
			$report = $this->linter->lintObject($object, $site, $locale, draft: true);

			return $this->json($report->toArray());
		}

		$rawText = is_string($payload['text'] ?? null) ? $payload['text'] : '';
		if (strlen($rawText) > self::MAX_PREVIEW_TEXT_BYTES) {
			return $this->privateJson(['error' => sprintf('Preview text exceeds %d bytes limit.', self::MAX_PREVIEW_TEXT_BYTES)], Response::HTTP_BAD_REQUEST);
		}
		$tree = ['main' => [['id' => 'preview', 'type' => 'text', 'content' => ['content' => $rawText], 'children' => []]]];
		$report = $this->linter->lintTree($tree, $site, null, 'page', $locale);

		return $this->privateJson($report->toArray());
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function hydrateGlossaryTerm(ContentHealthGlossaryTerm $term, array $payload): void
	{
		if (array_key_exists('preferredReplacement', $payload)) {
			$term->setPreferredReplacement(is_string($payload['preferredReplacement']) ? $payload['preferredReplacement'] : null);
		}
		if (is_string($payload['ruleType'] ?? null)) {
			$term->setRuleType($payload['ruleType']);
		}
		if (is_string($payload['severity'] ?? null)) {
			$term->setSeverity($payload['severity']);
		}
		if (is_string($payload['category'] ?? null)) {
			$term->setCategory($payload['category']);
		}
		if (is_string($payload['rationale'] ?? null)) {
			$term->setRationale($payload['rationale']);
		}
		if (isset($payload['caseSensitive'])) {
			$term->setCaseSensitive((bool) $payload['caseSensitive']);
		}
		if (isset($payload['wholeWord'])) {
			$term->setWholeWord((bool) $payload['wholeWord']);
		}
		if (isset($payload['enabled'])) {
			$term->setEnabled((bool) $payload['enabled']);
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function hydrateRegulatoryRule(ContentHealthRegulatoryRule $rule, array $payload): void
	{
		if (array_key_exists('locale', $payload)) {
			$rule->setLocale(is_string($payload['locale']) ? $payload['locale'] : '');
		}
		if (is_string($payload['severity'] ?? null)) {
			$rule->setSeverity($payload['severity']);
		}
		if (is_string($payload['contentType'] ?? null)) {
			$rule->setContentType($payload['contentType']);
		}
		if (array_key_exists('pathPrefix', $payload)) {
			$rule->setPathPrefix(is_string($payload['pathPrefix']) ? $payload['pathPrefix'] : null);
		}
		if (is_array($payload['triggerPhrases'] ?? null)) {
			$rule->setTriggerPhrases($payload['triggerPhrases']);
		}
		if (array_key_exists('requiredDisclaimerText', $payload)) {
			$rule->setRequiredDisclaimerText(is_string($payload['requiredDisclaimerText']) ? $payload['requiredDisclaimerText'] : null);
		}
		if (is_array($payload['disclaimerMatchPhrases'] ?? null)) {
			$rule->setDisclaimerMatchPhrases($payload['disclaimerMatchPhrases']);
		}
		if (is_string($payload['rationale'] ?? null)) {
			$rule->setRationale($payload['rationale']);
		}
		if (isset($payload['priority']) && is_numeric($payload['priority'])) {
			$rule->setPriority((int) $payload['priority']);
		}
		if (isset($payload['enabled'])) {
			$rule->setEnabled((bool) $payload['enabled']);
		}
	}

	/**
	 * @param list<string> $allowedRoles
	 *
	 * @return array{0: ?Site, 1: ?JsonResponse}
	 */
	private function resolveAuthorizedSite(Request $request, array $allowedRoles): array
	{
		[$site, $error] = $this->resolveAuthorizedSiteWithActor($request, $allowedRoles);

		return [$site, $error];
	}

	private function privateJson(mixed $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	/**
	 * @param list<string> $allowedRoles
	 *
	 * @return array{0: ?Site, 1: ?JsonResponse, 2: ?User}
	 */
	private function resolveAuthorizedSiteWithActor(Request $request, array $allowedRoles): array
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return [null, $this->privateJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED), null];
		}
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return [null, $this->privateJson(['error' => 'Multi-factor authentication is required.'], Response::HTTP_FORBIDDEN), null];
		}

		$site = null;
		$siteIdParam = $request->query->get('siteId');
		if (null !== $siteIdParam && '' !== $siteIdParam) {
			$validated = filter_var($siteIdParam, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (false === $validated) {
				return [null, $this->json(['error' => 'Invalid siteId.'], Response::HTTP_BAD_REQUEST), null];
			}
			$found = $this->sites->find($validated, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if ($found instanceof Site) {
				$site = $found;
			}
		} elseif (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$site = SiteRegistry::getCurrent();
		}

		if (!$site instanceof Site) {
			return [null, $this->json(['error' => 'Site not found.'], Response::HTTP_NOT_FOUND), null];
		}

		if (!$this->siteAccessPolicy->canManageSite($user, $site, $allowedRoles)) {
			return [null, $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN), null];
		}

		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return [null, $this->json(['error' => 'Content Health plugin is not active for this site.'], Response::HTTP_NOT_FOUND), null];
		}

		return [$site, null, $user];
	}
}
