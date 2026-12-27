<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationCrowdin\Connector;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Translation\TranslationJobProviderInterface;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\TranslationJob;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\Translation\Contract\TranslationConnectorInterface;
use iikiti\Extension\Translation\Service\TranslatableTargetRegistry;
use iikiti\Extension\Translation\Service\TranslationConnectorBindingService;
use iikiti\Extension\Translation\Service\TranslationDriftService;
use iikiti\Extension\TranslationCrowdin\Client\CrowdinClient;
use Symfony\Component\HttpFoundation\Request;

final readonly class CrowdinTranslationConnector implements TranslationConnectorInterface, TranslationJobProviderInterface
{
	public const PLUGIN_SLUG = 'iikiti-translation-crowdin';
	public const KEY = 'crowdin';

	public function __construct(
		private CrowdinClient $client,
		private PluginActivationChecker $activationChecker,
		private TranslationConnectorBindingService $bindings,
		private TranslatableTargetRegistry $targetRegistry,
		private SecretsApi $secretsApi,
		private EntityManagerInterface $entityManager,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Crowdin TMS API v2';
	}

	#[\Override]
	public function supportsAsyncWebhook(): bool
	{
		return true;
	}

	#[\Override]
	public function supportsGlossarySync(): bool
	{
		return false;
	}

	#[\Override]
	public function supports(?string $sourceLocale, string $targetLocale): bool
	{
		return '' !== trim($targetLocale);
	}

	#[\Override]
	public function dispatch(TranslationJob $job): void
	{
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			throw new \LogicException('Crowdin translation is disabled on intranet sites or without site context.');
		}
		if (!$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			throw new \LogicException('Crowdin translation plugin is not active for this site.');
		}

		$siteId = (int) ($site->getId() ?? 0);
		$objectType = $job->getSourceObjectType() ?? '';
		$objectId = $job->getSourceObjectId() ?? 0;
		$sourceLocale = $job->getSourceLocale() ?? ($site->getDefaultLocale()?->getTag() ?? 'en');
		$targetLocale = $job->getTargetLocale() ?? '';
		$provider = $this->targetRegistry->get($objectType);
		$object = null !== $provider && $objectId > 0 ? $provider->loadObject($siteId, $objectId) : null;
		$sourceHash = null !== $provider && null !== $object ?
			TranslationDriftService::computeSourceHash($provider->extractUnits($object, $sourceLocale, $targetLocale, preferDraft: false)) :
			'';

		$externalRef = 'crowdin:job:'.(int) ($job->getId() ?? 0);
		$this->bindings->recordExternalSync(
			$siteId,
			self::KEY,
			(int) ($job->getId() ?? 0),
			$objectType,
			$objectId,
			$sourceLocale,
			$targetLocale,
			$externalRef,
			$sourceHash,
			'pushed',
		);

		$this->auditRecorder?->record(
			summary: sprintf('Recorded Crowdin sync "%s" for translation job #%d.', $externalRef, (int) ($job->getId() ?? 0)),
			action: 'translation_crowdin_sync',
			objectType: 'translationjob',
			objectId: (int) ($job->getId() ?? 0),
			siteId: $siteId,
			actorType: 'system',
		);
	}

	#[\Override]
	public function testConnection(Site $site, array $binding): array
	{
		if (!$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return ['ok' => false, 'message' => 'Crowdin translation plugin is not active for this site.'];
		}
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return ['ok' => false, 'message' => 'Crowdin connector is disabled on intranet sites.'];
		}
		$config = is_array($binding['config'] ?? null) ? $binding['config'] : [];
		$projectId = is_numeric($config['projectId'] ?? null) ? (int) $config['projectId'] : 0;
		$tokenRef = is_string($config['tokenSecretRef'] ?? null) ? $config['tokenSecretRef'] : '';
		$endpoint = is_string($config['endpoint'] ?? null) && '' !== $config['endpoint'] ?
			$config['endpoint'] :
			'https://api.crowdin.com';

		if ($projectId <= 0 || '' === $tokenRef) {
			return ['ok' => false, 'message' => 'Crowdin projectId and tokenSecretRef are required.'];
		}

		$token = $this->resolveSecret($site, $binding, $tokenRef);
		if (null === $token || '' === $token) {
			return ['ok' => false, 'message' => 'Could not resolve Crowdin API token secret.'];
		}

		return $this->client->testConnection($token, $projectId, $endpoint);
	}

	#[\Override]
	public function pushJob(Site $site, TranslationJob $job, array $bundle, array $binding): array
	{
		if (!$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return ['ok' => false, 'externalRef' => null, 'state' => 'failed', 'error' => 'Crowdin plugin is not active for this site.'];
		}
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return ['ok' => false, 'externalRef' => null, 'state' => 'failed', 'error' => 'Crowdin connector is disabled on intranet sites.'];
		}

		try {
			$this->dispatch($job);

			return [
				'ok' => true,
				'externalRef' => 'crowdin:job:'.(int) ($job->getId() ?? 0),
				'state' => 'pushed',
				'error' => null,
			];
		} catch (\Throwable $e) {
			return ['ok' => false, 'externalRef' => null, 'state' => 'failed', 'error' => $e->getMessage()];
		}
	}

	#[\Override]
	public function pollSync(Site $site, array $syncRow, array $binding): array
	{
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return ['ready' => false, 'format' => 'xliff21', 'content' => null, 'error' => 'Crowdin connector is disabled on intranet sites.'];
		}

		return ['ready' => false, 'format' => 'xliff21', 'content' => null, 'error' => null];
	}

	#[\Override]
	public function verifyAndParseWebhook(Request $request, Site $site, array $binding): ?array
	{
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return null;
		}
		$secretRef = $binding['webhookSecretRef'] ?? null;
		if (!is_string($secretRef) || '' === $secretRef) {
			return null;
		}
		$secret = $this->resolveSecret($site, $binding, $secretRef);
		if (null === $secret || '' === $secret) {
			return null;
		}

		$rawBody = $request->getContent();
		$sig = $request->headers->get('X-Crowdin-Signature', '');
		$tsHeader = $request->headers->get('X-Crowdin-Timestamp');
		$ts = is_string($tsHeader) && ctype_digit($tsHeader) ? (int) $tsHeader : null;

		if (!CrowdinClient::verifyWebhookSignature($rawBody, $sig, $secret, $ts)) {
			return null;
		}

		$payload = json_decode($rawBody, true);
		if (!is_array($payload)) {
			return null;
		}
		$event = is_string($payload['event'] ?? null) ? $payload['event'] : '';
		$fileId = is_scalar($payload['file']['id'] ?? null) ? (string) $payload['file']['id'] : null;

		return ['event' => $event, 'externalRef' => $fileId];
	}

	/**
	 * @param array<string, mixed> $binding
	 */
	private function resolveSecret(Site $site, array $binding, string $secretRef): ?string
	{
		$accountId = is_numeric($binding['connectedAccountId'] ?? null) ? (int) $binding['connectedAccountId'] : 0;
		if ($accountId <= 0) {
			return null;
		}
		$account = $this->entityManager->find(ConnectedAccount::class, $accountId);
		if (!$account instanceof ConnectedAccount) {
			return null;
		}
		$accountSiteId = (int) $account->getSiteId();
		if (0 !== $accountSiteId && $accountSiteId !== (int) $site->getId()) {
			return null;
		}

		try {
			$val = $this->secretsApi->get($account, $secretRef);

			return is_string($val) ? $val : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
