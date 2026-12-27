<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationDeepL\Connector;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Translation\TranslationJobProviderInterface;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\TranslationJob;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\Translation\Contract\TranslationConnectorInterface;
use iikiti\Extension\Translation\Service\TranslatableTargetRegistry;
use iikiti\Extension\Translation\Service\TranslationConnectorBindingService;
use iikiti\Extension\Translation\Service\TranslationDriftService;
use iikiti\Extension\TranslationDeepL\Client\DeepLClient;
use Symfony\Component\HttpFoundation\Request;

final readonly class DeepLTranslationConnector implements TranslationConnectorInterface, TranslationJobProviderInterface
{
	public const PLUGIN_SLUG = 'iikiti-translation-deepl';
	public const KEY = 'deepl';

	public function __construct(
		private DeepLClient $client,
		private PluginActivationChecker $activationChecker,
		private TranslationConnectorBindingService $bindings,
		private TranslatableTargetRegistry $targetRegistry,
		private TranslationDriftService $driftService,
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
		return 'DeepL API v2';
	}

	#[\Override]
	public function supportsAsyncWebhook(): bool
	{
		return false;
	}

	#[\Override]
	public function supportsGlossarySync(): bool
	{
		return true;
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
			throw new \LogicException('DeepL translation is disabled on intranet sites or without site context.');
		}
		if (!$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			throw new \LogicException('DeepL translation plugin is not active for this site.');
		}

		$siteId = (int) ($site->getId() ?? 0);
		$binding = $this->bindings->getBinding($siteId, self::KEY);
		if (null === $binding || true !== ($binding['enabled'] ?? false)) {
			throw new \LogicException('DeepL connector binding is not configured or enabled for this site.');
		}

		$apiKey = $this->resolveApiKey($site, $binding);
		if (null === $apiKey || '' === $apiKey) {
			throw new \LogicException('No DeepL API key secret is configured for this binding.');
		}

		$objectType = $job->getSourceObjectType() ?? '';
		$objectId = $job->getSourceObjectId() ?? 0;
		$targetLocale = $job->getTargetLocale() ?? '';
		$sourceLocale = $job->getSourceLocale() ?? ($site->getDefaultLocale()?->getTag() ?? 'en');

		$provider = $this->targetRegistry->get($objectType);
		$object = null !== $provider && $objectId > 0 ? $provider->loadObject($siteId, $objectId) : null;
		if (null === $provider || null === $object || '' === $targetLocale) {
			throw new \RuntimeException('Source object or target locale could not be resolved.');
		}

		$units = $provider->extractUnits($object, $sourceLocale, $targetLocale, preferDraft: false);
		$texts = array_map(static fn ($u): string => $u->sourceText, $units);
		$config = is_array($binding['config'] ?? null) ? $binding['config'] : [];
		$endpoint = is_string($config['endpoint'] ?? null) && '' !== $config['endpoint'] ?
			$config['endpoint'] :
			'https://api-free.deepl.com';
		$formality = is_string($config['formality'] ?? null) && '' !== $config['formality'] ? $config['formality'] : null;

		$translatedTexts = $this->client->translateTexts($apiKey, $texts, $sourceLocale, $targetLocale, $endpoint, preserveHtml: true, formality: $formality);
		$map = [];
		foreach ($units as $idx => $unit) {
			$t = $translatedTexts[$idx] ?? '';
			if ('' !== trim($t)) {
				$map[$unit->unitId] = $t;
			}
		}

		$actorId = $job->getRequestedById();
		$actor = null !== $actorId && $actorId > 0 ? $this->entityManager->find(User::class, $actorId) : null;
		if (!$actor instanceof User) {
			$actor = new User();
		}

		// Strictly draft-only write (never live).
		$result = $provider->applyTranslations($object, $targetLocale, $map, $actor, publish: false);
		if (!$result->ok) {
			throw new \RuntimeException($result->error ?? 'Failed to apply DeepL draft translations.');
		}

		$this->driftService->refreshObjectLocale(
			$site,
			$objectType,
			$object,
			$sourceLocale,
			$targetLocale,
			aiGenerated: true,
			markSyncedToCurrentSource: true,
			isPublished: false,
			lastJobId: (int) ($job->getId() ?? 0),
		);

		$job->setStatus(TranslationJob::STATUS_COMPLETED);
		$job->setCompletedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Completed DeepL translation job #%d (%d units).', (int) ($job->getId() ?? 0), $result->appliedUnits),
			action: 'translation_deepl_sync',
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
			return ['ok' => false, 'message' => 'DeepL translation plugin is not active for this site.'];
		}
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return ['ok' => false, 'message' => 'DeepL connector is disabled on intranet sites.'];
		}
		$apiKey = $this->resolveApiKey($site, $binding);
		if (null === $apiKey || '' === $apiKey) {
			return ['ok' => false, 'message' => 'No DeepL API key secret is configured for this binding.'];
		}
		$config = is_array($binding['config'] ?? null) ? $binding['config'] : [];
		$endpoint = is_string($config['endpoint'] ?? null) && '' !== $config['endpoint'] ?
			$config['endpoint'] :
			'https://api-free.deepl.com';

		return $this->client->testUsage($apiKey, $endpoint);
	}

	#[\Override]
	public function pushJob(Site $site, TranslationJob $job, array $bundle, array $binding): array
	{
		if (!$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return ['ok' => false, 'externalRef' => null, 'state' => 'failed', 'error' => 'DeepL plugin is not active for this site.'];
		}
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return ['ok' => false, 'externalRef' => null, 'state' => 'failed', 'error' => 'DeepL connector is disabled on intranet sites.'];
		}
		$apiKey = $this->resolveApiKey($site, $binding);
		if (null === $apiKey || '' === $apiKey) {
			return ['ok' => false, 'externalRef' => null, 'state' => 'failed', 'error' => 'Missing DeepL API key.'];
		}

		try {
			$this->dispatch($job);

			return [
				'ok' => true,
				'externalRef' => 'deepl:job:'.(int) ($job->getId() ?? 0),
				'state' => 'imported',
				'error' => null,
			];
		} catch (\Throwable $e) {
			return ['ok' => false, 'externalRef' => null, 'state' => 'failed', 'error' => $e->getMessage()];
		}
	}

	#[\Override]
	public function pollSync(Site $site, array $syncRow, array $binding): array
	{
		return ['ready' => false, 'format' => 'json', 'content' => null, 'error' => null];
	}

	#[\Override]
	public function verifyAndParseWebhook(Request $request, Site $site, array $binding): ?array
	{
		return null;
	}

	/**
	 * Reads the DeepL API key strictly from `config['apiKeySecretRef']` (never conflating `webhookSecretRef`).
	 *
	 * @param array<string, mixed> $binding
	 */
	private function resolveApiKey(Site $site, array $binding): ?string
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

		$config = is_array($binding['config'] ?? null) ? $binding['config'] : [];
		$secretRef = $config['apiKeySecretRef'] ?? null;
		if (!is_string($secretRef) || '' === $secretRef) {
			return null;
		}

		try {
			$val = $this->secretsApi->get($account, $secretRef);

			return is_string($val) ? $val : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getBindingForSite(int $siteId): ?array
	{
		return $this->bindings->getBinding($siteId, self::KEY);
	}
}
