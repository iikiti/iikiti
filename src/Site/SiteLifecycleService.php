<?php

declare(strict_types=1);

namespace iikiti\CMS\Site;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\ControlPlane\Entity\SiteDatabaseConfig;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Maintenance\Mode\MaintenanceMode;
use iikiti\CMS\Maintenance\Mode\MaintenancePolicy;
use iikiti\CMS\Maintenance\Mode\MaintenanceStateStore;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Runtime\MultiSiteControlPlaneGuard;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Url\UriHelper;

/**
 * Orchestrates end-to-end Site lifecycle operations: creation (with domain,
 * basePath, database settings, bootstrap, and go-live), updates, status
 * transitions (`live` / `disabled` / `maintenance`), and deletion.
 */
final class SiteLifecycleService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SiteRepository $siteRepository,
		private readonly MultiSiteControlPlaneGuard $multiSiteGuard,
		private readonly SiteDatabaseBootstrapper $databaseBootstrapper,
		private readonly MaintenanceStateStore $maintenanceStateStore,
		private readonly DatabaseCacheManager $cacheManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function create(array $input, User $actor): array
	{
		$this->multiSiteGuard->assertCanCreateSite();

		$name = trim((string) ($input['name'] ?? ''));
		$rawDomain = strtolower(trim((string) ($input['domain'] ?? '')));
		if ('' === $name || mb_strlen($name) > 255) {
			throw new \InvalidArgumentException('Site name must be between 1 and 255 characters.');
		}
		if (!UriHelper::isValidHost($rawDomain)) {
			throw new \InvalidArgumentException('Site domain must be a valid hostname.');
		}
		$domain = UriHelper::extractNormalizedHost('https://'.$rawDomain, stripIpv6Brackets: false, stripTrailingDot: true);
		if (null === $domain || '' === $domain) {
			throw new \InvalidArgumentException('Site domain must be a valid hostname.');
		}
		$basePath = Site::normalizeBasePath(isset($input['basePath']) && is_string($input['basePath']) ? $input['basePath'] : null);

		$this->assertDomainBasePathAvailable($domain, $basePath);

		$actorId = $actor->getId() ?? throw new \LogicException('Actor user has no ID.');
		$deploymentMode = is_string($input['deploymentMode'] ?? null) ? $input['deploymentMode'] : Site::DEPLOYMENT_MODE_LOCAL;
		$enable = (bool) ($input['enable'] ?? true);

		$site = new Site();
		$site->setProperties(new ArrayCollection());
		$site->setSiteId(0);
		$site->setCreatorId($actorId);
		$site->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$site->setDeploymentMode($deploymentMode);
		$site->setProperty('name', $name);
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $domain);
		$site->setBasePath($basePath);
		$site->setSiteStatus(SiteStatus::Provisioning);

		if (isset($input['customSettings']) && is_array($input['customSettings'])) {
			foreach ($input['customSettings'] as $key => $value) {
				if (is_string($key) && '' !== $key && !in_array($key, [Site::DOMAIN_PROPERTY_KEY, Site::BASE_PATH_PROPERTY_KEY, Site::STATUS_PROPERTY_KEY], true)) {
					$site->setProperty($key, $value);
				}
			}
		}

		$this->entityManager->persist($site);
		$this->entityManager->flush();

		$siteId = (int) ($site->getId() ?? throw new \LogicException('New site did not receive an ID.'));
		$dbConfig = null;
		if (isset($input['databaseConfig']) && is_array($input['databaseConfig'])) {
			$dbConfig = $this->upsertDatabaseConfig($siteId, $input['databaseConfig']);
			if ((bool) ($input['bootstrapDatabase'] ?? false)) {
				$test = $this->databaseBootstrapper->testConnection($dbConfig);
				if (!$test['ok']) {
					$dbConfig->markFailed($test['error'] ?? 'Connection failed');
					$this->entityManager->flush();
					throw new \RuntimeException(sprintf('Database connection failed: %s', $test['error'] ?? 'unknown error'));
				}
				$dbConfig->markVerified();
				$this->databaseBootstrapper->bootstrapSiteSchema($siteId, $dbConfig);
				$this->entityManager->flush();
			}
		}

		$targetStatus = $enable ? SiteStatus::Live : SiteStatus::Disabled;
		$site->setSiteStatus($targetStatus);
		$this->entityManager->flush();
		$this->cacheManager->bumpGeneration(Site::class);

		$this->auditRecorder->record(
			sprintf('Created site "%s" (%s%s)', $name, $domain, $basePath),
			'site_created',
			'site',
			$siteId,
			details: [
				'domain' => $domain,
				'basePath' => $basePath,
				'status' => $targetStatus->value,
				'deploymentMode' => $site->getDeploymentMode(),
				'hasDatabaseConfig' => null !== $dbConfig,
			],
			siteId: $siteId,
		);

		$this->dispatchTrigger('core.site.created', $siteId, [
			'siteId' => $siteId,
			'name' => $name,
			'domain' => $domain,
			'basePath' => $basePath,
			'status' => $targetStatus->value,
		]);

		return $this->serializeSite($site, $dbConfig);
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function update(Site $site, array $input, User $actor): array
	{
		$siteId = (int) $site->getId();
		$domain = (string) ($site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue() ?? '');
		$basePath = $site->getBasePath();
		$domainChanged = false;

		if (array_key_exists('name', $input) && is_string($input['name'])) {
			$name = trim($input['name']);
			if ('' === $name || mb_strlen($name) > 255) {
				throw new \InvalidArgumentException('Site name must be between 1 and 255 characters.');
			}
			$site->setProperty('name', $name);
		}
		if (array_key_exists('domain', $input) && is_string($input['domain'])) {
			$rawDomain = strtolower(trim($input['domain']));
			if (!UriHelper::isValidHost($rawDomain)) {
				throw new \InvalidArgumentException('Site domain must be a valid hostname.');
			}
			$normalized = UriHelper::extractNormalizedHost('https://'.$rawDomain, stripIpv6Brackets: false, stripTrailingDot: true);
			if (null === $normalized || '' === $normalized) {
				throw new \InvalidArgumentException('Site domain must be a valid hostname.');
			}
			if ($normalized !== $domain) {
				$domain = $normalized;
				$domainChanged = true;
			}
		}
		if (array_key_exists('basePath', $input)) {
			$newBasePath = Site::normalizeBasePath(is_string($input['basePath']) ? $input['basePath'] : null);
			if ($newBasePath !== $basePath) {
				$basePath = $newBasePath;
				$domainChanged = true;
			}
		}
		if ($domainChanged) {
			$this->assertDomainBasePathAvailable($domain, $basePath, $siteId);
			$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $domain);
			$site->setBasePath($basePath);
		}
		if (isset($input['deploymentMode']) && is_string($input['deploymentMode'])) {
			$site->setDeploymentMode($input['deploymentMode']);
		}
		if (isset($input['customSettings']) && is_array($input['customSettings'])) {
			foreach ($input['customSettings'] as $key => $value) {
				if (is_string($key) && '' !== $key && !in_array($key, [Site::DOMAIN_PROPERTY_KEY, Site::BASE_PATH_PROPERTY_KEY, Site::STATUS_PROPERTY_KEY], true)) {
					$site->setProperty($key, $value);
				}
			}
		}

		$dbConfig = $this->findDatabaseConfig($siteId);
		if (isset($input['databaseConfig']) && is_array($input['databaseConfig'])) {
			$dbConfig = $this->upsertDatabaseConfig($siteId, $input['databaseConfig']);
		}

		$this->entityManager->flush();
		$this->cacheManager->bumpGeneration(Site::class);

		$this->auditRecorder->record(
			sprintf('Updated site #%d (%s%s)', $siteId, $domain, $basePath),
			'site_updated',
			'site',
			$siteId,
			siteId: $siteId,
		);

		return $this->serializeSite($site, $dbConfig);
	}

	/**
	 * @param array<string, mixed>|null $maintenance
	 *
	 * @return array<string, mixed>
	 */
	public function setStatus(Site $site, SiteStatus $status, User $actor, ?array $maintenance = null): array
	{
		$siteId = (int) $site->getId();
		$previous = $site->getSiteStatus();
		$site->setSiteStatus($status);

		if (SiteStatus::Maintenance === $status) {
			$policy = new MaintenancePolicy(
				mode: MaintenanceMode::Maintenance,
				message: is_string($maintenance['message'] ?? null) ? $maintenance['message'] : 'This site is temporarily undergoing maintenance.',
				retryAfterSeconds: isset($maintenance['retryAfterSeconds']) && is_numeric($maintenance['retryAfterSeconds']) ? max(60, (int) $maintenance['retryAfterSeconds']) : 300,
			);
			$this->maintenanceStateStore->saveSitePolicy($site, $policy);
		} elseif (SiteStatus::Live === $status || SiteStatus::Disabled === $status) {
			$this->maintenanceStateStore->saveSitePolicy($site, new MaintenancePolicy(mode: MaintenanceMode::Normal));
		}

		$this->entityManager->flush();
		$this->cacheManager->bumpGeneration(Site::class);

		$this->auditRecorder->record(
			sprintf('Changed site #%d status from %s to %s', $siteId, $previous->value, $status->value),
			'site_status_changed',
			'site',
			$siteId,
			details: ['previous' => $previous->value, 'status' => $status->value],
			siteId: $siteId,
		);

		$this->dispatchTrigger('core.site.status_changed', $siteId, [
			'siteId' => $siteId,
			'previousStatus' => $previous->value,
			'status' => $status->value,
		]);

		return $this->serializeSite($site, $this->findDatabaseConfig($siteId));
	}

	/** @return array{ok: bool, serverVersion: ?string, error: ?string} */
	public function testDatabase(Site $site): array
	{
		$siteId = (int) $site->getId();
		$dbConfig = $this->findDatabaseConfig($siteId);
		if (null === $dbConfig) {
			throw new \InvalidArgumentException('No database configuration is attached to this site.');
		}

		$result = $this->databaseBootstrapper->testConnection($dbConfig);
		if ($result['ok']) {
			$dbConfig->markVerified();
		} else {
			$dbConfig->markFailed($result['error'] ?? 'Connection failed');
		}
		$this->entityManager->flush();

		return $result;
	}

	/** @return array<string, mixed> */
	public function provision(Site $site): array
	{
		$siteId = (int) $site->getId();
		$dbConfig = $this->findDatabaseConfig($siteId);
		if (null !== $dbConfig) {
			$this->databaseBootstrapper->bootstrapSiteSchema($siteId, $dbConfig);
			$dbConfig->markVerified();
		}

		$this->auditRecorder->record(
			sprintf('Provisioned site #%d', $siteId),
			'site_provisioned',
			'site',
			$siteId,
			details: ['bootstrappedDatabase' => null !== $dbConfig],
			siteId: $siteId,
		);

		$this->dispatchTrigger('core.site.provisioned', $siteId, [
			'siteId' => $siteId,
			'bootstrappedDatabase' => null !== $dbConfig,
		]);

		$this->entityManager->flush();

		return $this->serializeSite($site, $dbConfig);
	}

	public function delete(Site $site, User $actor, bool $dropSiteTables = false, bool $forceLastSite = false): void
	{
		$allSites = $this->siteRepository->findAllWithProperties();
		if (count($allSites) <= 1 && !$forceLastSite) {
			throw new \DomainException('Cannot delete the last remaining site without forceLastSite=true.');
		}

		$siteId = (int) $site->getId();
		$domain = (string) ($site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue() ?? '');
		$dbConfig = $this->findDatabaseConfig($siteId);

		$site->setSiteStatus(SiteStatus::Deleting);
		$this->entityManager->flush();

		if ($dropSiteTables && null !== $dbConfig) {
			$this->databaseBootstrapper->teardownSiteSchema($siteId, $dbConfig);
		}
		if (null !== $dbConfig) {
			$this->entityManager->remove($dbConfig);
		}

		$this->entityManager->remove($site);
		$this->entityManager->flush();
		$this->cacheManager->bumpGeneration(Site::class);

		$this->auditRecorder->record(
			sprintf('Deleted site #%d (%s)', $siteId, $domain),
			'site_deleted',
			'site',
			$siteId,
			details: ['domain' => $domain, 'droppedSiteTables' => $dropSiteTables],
		);

		$this->dispatchTrigger('core.site.deleted', 0, [
			'siteId' => $siteId,
			'domain' => $domain,
		]);
	}

	/** @return array<string, mixed> */
	public function serializeSite(Site $site, ?SiteDatabaseConfig $dbConfig = null): array
	{
		$siteId = (int) $site->getId();

		return [
			'id' => $siteId,
			'uuid' => $site->getUuid(),
			'name' => $site->getProperties()->get('name')?->getValue(),
			'domain' => $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue(),
			'basePath' => $site->getBasePath(),
			'status' => $site->getSiteStatus()->value,
			'deploymentMode' => $site->getDeploymentMode(),
			'tablePrefix' => sprintf('site_%d_', $siteId),
			'databaseConfig' => $dbConfig?->toPublicArray(),
		];
	}

	public function findDatabaseConfig(int $siteId): ?SiteDatabaseConfig
	{
		$repo = $this->entityManager->getRepository(SiteDatabaseConfig::class);
		$config = $repo->findOneBy(['siteId' => $siteId]);

		return $config instanceof SiteDatabaseConfig ? $config : null;
	}

	/** @param array<string, mixed> $data */
	private function upsertDatabaseConfig(int $siteId, array $data): SiteDatabaseConfig
	{
		$host = trim((string) ($data['host'] ?? ''));
		$port = isset($data['port']) && is_numeric($data['port']) ? (int) $data['port'] : 5432;
		$databaseName = trim((string) ($data['databaseName'] ?? ''));
		$username = trim((string) ($data['username'] ?? ''));
		$schemaName = trim((string) ($data['schemaName'] ?? 'public'));
		$sslMode = trim((string) ($data['sslMode'] ?? 'prefer'));

		if ('' === $host || '' === $databaseName || '' === $username) {
			throw new \InvalidArgumentException('Database host, databaseName, and username are required.');
		}
		if ($port < 1 || $port > 65535) {
			throw new \InvalidArgumentException('Database port must be between 1 and 65535.');
		}
		$this->databaseBootstrapper->assertHostAllowed($host);

		$config = $this->findDatabaseConfig($siteId);
		if (null === $config) {
			$config = new SiteDatabaseConfig($siteId, $host, $port, $databaseName, $username, $schemaName, $sslMode);
			$this->entityManager->persist($config);
		} else {
			$config->
				setHost($host)->
				setPort($port)->
				setDatabaseName($databaseName)->
				setUsername($username)->
				setSchemaName($schemaName)->
				setSslMode($sslMode);
		}

		if (array_key_exists('password', $data) && is_string($data['password']) && '' !== $data['password']) {
			$wrapped = $this->databaseBootstrapper->encryptPassword($siteId, $data['password']);
			$config->setEncryptedPassword($wrapped['keyId'], $wrapped['encrypted']);
		}

		$this->entityManager->flush();

		return $config;
	}

	private function assertDomainBasePathAvailable(string $domain, string $basePath, ?int $excludeSiteId = null): void
	{
		foreach ($this->siteRepository->findByDomain($domain) as $existing) {
			if (null !== $excludeSiteId && (int) $existing->getId() === $excludeSiteId) {
				continue;
			}
			if ($existing->getBasePath() === $basePath) {
				throw new \DomainException(sprintf('A site for "%s%s" already exists.', $domain, $basePath), 409);
			}
		}
	}

	/** @param array<string, mixed> $payload */
	private function dispatchTrigger(string $triggerKey, int $siteId, array $payload): void
	{
		if (null === $this->pipelineDispatcher) {
			return;
		}
		try {
			$this->pipelineDispatcher->dispatch($siteId, $triggerKey, ['record' => $payload]);
		} catch (\Throwable) {
			// Pipeline dispatch must never roll back a completed site lifecycle mutation.
		}
	}
}
