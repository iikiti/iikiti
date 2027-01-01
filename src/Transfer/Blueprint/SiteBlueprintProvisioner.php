<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Blueprint;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Plugin\Exception\PluginActionConflictException;
use iikiti\CMS\Plugin\Exception\PluginDependencyException;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\PluginPrimaryCategoryConflictException;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Runtime\MultiSiteControlPlaneGuard;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Transfer\SiteTransferCatalog;
use iikiti\CMS\Transfer\SiteTransferImporter;
use iikiti\CMS\Url\UriHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

final class SiteBlueprintProvisioner
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly SiteTransferCatalog $catalog,
		private readonly SiteTransferImporter $importer,
		private readonly SiteBlueprintRegistry $registry,
		private readonly PluginManager $pluginManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly DatabaseCacheManager $cacheManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?LockFactory $lockFactory = null,
		private readonly ?LoggerInterface $logger = null,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
		private readonly ?MultiSiteControlPlaneGuard $multiSiteGuard = null,
	) {
	}

	/**
	 * @param list<string>|null $pluginsToActivate Explicit plugin allowlist (null = use recommended defaults; [] = none)
	 */
	public function provision(
		string $blueprintSlug,
		string $siteName,
		string $domain,
		User $actor,
		?array $pluginsToActivate = null,
		bool $activateRecommendedDefaults = true,
		string $actorType = 'user',
		string $scheme = 'https',
	): SiteBlueprintProvisionResult {
		$this->multiSiteGuard?->assertCanCreateSite();

		$trimmedName = trim($siteName);
		$rawDomain = strtolower(trim($domain));
		if ('' === $trimmedName || mb_strlen($trimmedName) > 255) {
			throw new \InvalidArgumentException('Site name must be between 1 and 255 characters.');
		}
		if (!UriHelper::isValidHost($rawDomain)) {
			throw new \InvalidArgumentException('Site domain must be a valid hostname.');
		}
		$normalizedDomain = UriHelper::extractNormalizedHost('https://'.$rawDomain, stripIpv6Brackets: false, stripTrailingDot: true);
		if (null === $normalizedDomain || '' === $normalizedDomain) {
			throw new \InvalidArgumentException('Site domain must be a valid hostname.');
		}

		$actorId = $actor->getId();
		if (null === $actorId || !ctype_digit((string) $actorId) || (int) $actorId <= 0) {
			throw new \InvalidArgumentException('Provisioning actor must be persisted.');
		}

		// Load and pre-validate the blueprint and entire NDJSON bundle before any DB writes.
		$blueprint = $this->registry->get($blueprintSlug);
		$bundle = $this->registry->readBundle($blueprint);
		$header = $bundle['header'];
		$records = $bundle['records'];
		$sourceInstanceId = (string) $header['sourceInstanceId'];
		$sourceSiteId = (string) $header['sourceSiteId'];
		$this->validateBundleRecords($blueprint, $records, $sourceSiteId);

		// Validate requested plugins against blueprint allowlist before acquiring locks or creating the site.
		$requestedPlugins = $this->resolvePluginSelection($blueprint, $pluginsToActivate, $activateRecommendedDefaults);

		$lock = $this->lockFactory?->createLock('site_blueprint_create_'.hash('sha256', $normalizedDomain), 30.0);
		if (null !== $lock && !$lock->acquire(false)) {
			throw new \RuntimeException('A site with this domain is already being created.', 409);
		}

		$destinationSiteId = null;
		try {
			// Direct uncached DBAL check under the per-domain lock to prevent stale cache misses.
			if ($this->domainExistsUncached($normalizedDomain)) {
				throw new \DomainException(sprintf('A site for domain "%s" already exists.', $normalizedDomain), 409);
			}

			$site = new Site();
			$site->setProperties(new ArrayCollection());
			$site->setSiteId(0);
			$site->setCreatorId($actorId);
			$site->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
			$site->setProperty('name', $trimmedName);
			$site->setProperty(Site::DOMAIN_PROPERTY_KEY, $normalizedDomain);
			$this->entityManager->persist($site);
			$this->entityManager->flush();

			$destinationSiteId = (int) ($site->getId() ?? throw new \LogicException('New site did not receive an ID.'));

			$this->seedSiteMap($sourceInstanceId, $sourceSiteId, $destinationSiteId);

			$importedCounts = [];
			$warnings = [];
			$onWarning = static function (string $message, array $details) use (&$warnings): void {
				$warnings[] = ['message' => $message, 'details' => $details];
			};

			foreach ($records as $record) {
				$payload = [
					'record' => $record,
					'sourceInstanceId' => $sourceInstanceId,
					'sourceSiteId' => $sourceSiteId,
					'destinationSiteId' => (string) $destinationSiteId,
				];
				$this->importer->importRecordDirect($payload, $actorId, $onWarning);

				$type = (string) $record['type'];
				if (Site::class === $type) {
					continue;
				}
				$label = str_starts_with($type, 'table:') ?
					substr($type, 6) :
					(false !== ($pos = strrpos($type, '\\')) ? substr($type, $pos + 1) : $type);
				$importedCounts[$label] = ($importedCounts[$label] ?? 0) + 1;
			}
			ksort($importedCounts);

			// Re-fetch/invalidate after importRecordDirect() clears the EntityManager.
			$this->cacheManager->bumpGeneration(Site::class);
			[$activatedPlugins, $skippedPlugins] = $this->activatePlugins($destinationSiteId, $requestedPlugins);

			$this->cacheManager->bumpGeneration(Site::class);

			$this->auditRecorder->record(
				sprintf('Created site "%s" (%s) from blueprint "%s"', $trimmedName, $normalizedDomain, $blueprint->slug),
				'site_created_from_blueprint',
				'site',
				$destinationSiteId,
				details: [
					'blueprint' => $blueprint->slug,
					'domain' => $normalizedDomain,
					'imported_counts' => $importedCounts,
					'activated_plugins' => $activatedPlugins,
					'skipped_plugins' => $skippedPlugins,
				],
				siteId: $destinationSiteId,
				actorType: $actorType,
			);

			$safeScheme = 'prod' === $this->environment ? 'https' : (in_array($scheme, ['http', 'https'], true) ? $scheme : 'https');
			$editorUrl = sprintf('%s://%s/?tour=blueprint:%s', $safeScheme, $normalizedDomain, $blueprint->slug);

			return new SiteBlueprintProvisionResult(
				siteId: $destinationSiteId,
				siteName: $trimmedName,
				domain: $normalizedDomain,
				blueprintSlug: $blueprint->slug,
				importedCounts: $importedCounts,
				activatedPlugins: $activatedPlugins,
				skippedPlugins: $skippedPlugins,
				warnings: $warnings,
				editorUrl: $editorUrl,
				adminTourId: sprintf('blueprint:%s:admin', $blueprint->slug),
			);
		} catch (\Throwable $exception) {
			if (null !== $destinationSiteId) {
				$this->cleanupFailedSite($destinationSiteId, $sourceInstanceId, $sourceSiteId);
			}
			throw $exception;
		} finally {
			$lock?->release();
		}
	}

	/**
	 * @param list<array<string,mixed>> $records
	 */
	private function validateBundleRecords(SiteBlueprint $blueprint, array $records, string $sourceSiteId): void
	{
		$siteRecordCount = 0;
		foreach ($records as $index => $record) {
			$type = $record['type'] ?? null;
			if (!is_string($type) || !$this->catalog->isSupportedType($type)) {
				throw new \InvalidArgumentException(sprintf('Blueprint "%s" record #%d uses unsupported type "%s".', $blueprint->slug, $index, (string) $type));
			}
			if (is_a($type, UploadedDigitalAsset::class, true)) {
				throw new \InvalidArgumentException(sprintf('Blueprint "%s" record #%d contains an UploadedDigitalAsset, which is not supported in direct blueprint imports.', $blueprint->slug, $index));
			}
			if ($this->catalog->isGlobalTableType($type)) {
				throw new \InvalidArgumentException(sprintf('Blueprint "%s" record #%d references global table "%s", which is not allowed in starter blueprints.', $blueprint->slug, $index, $type));
			}
			if (Site::class === $type) {
				++$siteRecordCount;
				$recordSourceId = (string) ($record['sourceId'] ?? '');
				if ($siteRecordCount > 1 || $recordSourceId !== $sourceSiteId) {
					throw new \InvalidArgumentException(sprintf('Blueprint "%s" record #%d contains an invalid or duplicate Site record.', $blueprint->slug, $index));
				}
			}
		}
	}

	private function domainExistsUncached(string $domain): bool
	{
		$found = $this->connection->fetchOne(
			$this->sql(
				'SELECT 1 FROM objects o '.
				'INNER JOIN object_properties p ON p.object_id = o.id '.
				'WHERE o.type = :siteType AND o.site_id = 0 AND p.name = :propName '.
				"AND LOWER(p.value #>> '{}') = :domain ".
				'LIMIT 1',
			),
			[
				'siteType' => 'site',
				'propName' => Site::DOMAIN_PROPERTY_KEY,
				'domain' => strtolower($domain),
			],
		);

		return false !== $found;
	}

	private function seedSiteMap(string $instanceId, string $sourceSiteId, int $destinationSiteId): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		$this->connection->executeStatement(
			$this->sql(
				'INSERT INTO site_transfer_object_map (source_instance_id, source_site_id, source_object_type, source_object_id, destination_site_id, destination_object_id, created_at, updated_at) '.
				'VALUES (:instance, :sourceSite, :type, :sourceId, :destinationSite, :destinationId, :now, :now) '.
				'ON CONFLICT (source_instance_id, source_site_id, source_object_type, source_object_id, destination_site_id) '.
				'DO UPDATE SET destination_object_id = EXCLUDED.destination_object_id, updated_at = EXCLUDED.updated_at',
			),
			[
				'instance' => $instanceId,
				'sourceSite' => $sourceSiteId,
				'type' => Site::class,
				'sourceId' => $sourceSiteId,
				'destinationSite' => (string) $destinationSiteId,
				'destinationId' => (string) $destinationSiteId,
				'now' => $now,
			],
		);
	}

	/**
	 * @param list<string>|null $pluginsToActivate
	 *
	 * @return list<string>
	 */
	private function resolvePluginSelection(SiteBlueprint $blueprint, ?array $pluginsToActivate, bool $activateRecommendedDefaults): array
	{
		if (null !== $pluginsToActivate) {
			$allowed = array_fill_keys($blueprint->recommendedPlugins, true);
			$selected = [];
			foreach ($pluginsToActivate as $rawSlug) {
				$slug = trim($rawSlug);
				if ('' === $slug) {
					continue;
				}
				if (!isset($allowed[$slug])) {
					throw new \InvalidArgumentException(sprintf('Plugin "%s" is not recommended by blueprint "%s" and cannot be activated during blueprint provisioning.', $slug, $blueprint->slug));
				}
				$selected[] = $slug;
			}

			// Preserve blueprint dependency order.
			$selectedMap = array_fill_keys($selected, true);

			return array_values(array_filter(
				$blueprint->recommendedPlugins,
				static fn (string $slug): bool => isset($selectedMap[$slug]),
			));
		}

		return $activateRecommendedDefaults ? $blueprint->recommendedPlugins : [];
	}

	/**
	 * @param list<string> $requestedSlugs
	 *
	 * @return array{0: list<string>, 1: list<array{slug: string, reason: string}>}
	 */
	private function activatePlugins(int $destinationSiteId, array $requestedSlugs): array
	{
		if ([] === $requestedSlugs) {
			return [[], []];
		}

		$installed = $this->pluginManager->getInstalled();
		$activated = [];
		$skipped = [];

		foreach ($requestedSlugs as $slug) {
			if (!isset($installed[$slug])) {
				$skipped[] = ['slug' => $slug, 'reason' => 'not_installed'];
				continue;
			}
			if (PluginManifest::SCOPE_APPLICATION === $installed[$slug]['manifest']->scope) {
				$skipped[] = ['slug' => $slug, 'reason' => 'application_scope_not_allowed'];
				continue;
			}
			try {
				$count = $this->pluginManager->activateForSites($slug, [(string) $destinationSiteId]);
				if ($count > 0) {
					$activated[] = $slug;
				} else {
					$skipped[] = ['slug' => $slug, 'reason' => 'already_active'];
				}
			} catch (PluginActionConflictException|PluginPrimaryCategoryConflictException|PluginDependencyException|PluginException $exception) {
				$skipped[] = ['slug' => $slug, 'reason' => $exception->getMessage()];
			}
		}

		return [$activated, $skipped];
	}

	private function cleanupFailedSite(int $destinationSiteId, string $sourceInstanceId, string $sourceSiteId): void
	{
		$this->entityManager->clear();
		try {
			$objectIds = $this->connection->fetchFirstColumn(
				$this->sql('SELECT id FROM objects WHERE site_id = :siteId'),
				['siteId' => $destinationSiteId],
			);
			$intObjectIds = array_map('intval', $objectIds);

			foreach (['page_route_paths', 'custom_content_route_paths', 'taxonomy_slug_registry', 'taxonomy_term_slug_registry', 'content_type_slug_registry', 'navigation_menu_slug_registry', 'navigation_menu_location_registry'] as $registryTable) {
				$this->connection->executeStatement(
					$this->sql(sprintf('DELETE FROM %s WHERE site_id = :siteId', $registryTable)),
					['siteId' => $destinationSiteId],
				);
			}

			if ([] !== $intObjectIds) {
				$this->connection->executeStatement(
					$this->sql('DELETE FROM object_taxonomy_terms WHERE object_id IN (?)'),
					[$intObjectIds],
					[ArrayParameterType::INTEGER],
				);
				$this->connection->executeStatement(
					$this->sql('DELETE FROM object_properties WHERE object_id IN (?)'),
					[$intObjectIds],
					[ArrayParameterType::INTEGER],
				);
				$this->connection->executeStatement(
					$this->sql('DELETE FROM content_revision_heads WHERE target_id IN (?)'),
					[$intObjectIds],
					[ArrayParameterType::INTEGER],
				);
			}

			$this->connection->executeStatement(
				$this->sql('DELETE FROM content_revision_heads WHERE target_type = :siteHome AND target_id = :targetId'),
				['siteHome' => 'site_home', 'targetId' => $destinationSiteId],
			);

			// Non-autosave content_revisions rows (including kind='import') are immutable in PostgreSQL;
			// only autosave rows may be deleted during rollback.
			$this->connection->executeStatement(
				$this->sql("DELETE FROM content_revisions WHERE kind = 'autosave' AND (site_id = :siteId OR (site_id = 0 AND target_type = :siteHome AND target_id = :targetId))"),
				['siteId' => $destinationSiteId, 'siteHome' => 'site_home', 'targetId' => $destinationSiteId],
			);

			$this->connection->executeStatement(
				$this->sql('DELETE FROM site_transfer_table_row_map WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND destination_site_id = :destSite'),
				['instance' => $sourceInstanceId, 'sourceSite' => $sourceSiteId, 'destSite' => (string) $destinationSiteId],
			);
			$this->connection->executeStatement(
				$this->sql('DELETE FROM site_transfer_object_map WHERE source_instance_id = :instance AND source_site_id = :sourceSite AND destination_site_id = :destSite'),
				['instance' => $sourceInstanceId, 'sourceSite' => $sourceSiteId, 'destSite' => (string) $destinationSiteId],
			);

			$this->connection->executeStatement(
				$this->sql('DELETE FROM object_lookup WHERE site_id = :siteId'),
				['siteId' => $destinationSiteId],
			);
			$this->connection->executeStatement(
				$this->sql('DELETE FROM object_properties WHERE object_id = :siteId'),
				['siteId' => $destinationSiteId],
			);
			$this->connection->executeStatement(
				$this->sql('DELETE FROM object_lookup WHERE id = :siteId AND type = :siteType'),
				['siteId' => $destinationSiteId, 'siteType' => 'site'],
			);

			$this->cacheManager->bumpGeneration(Site::class);
			$this->cacheManager->bumpGeneration(ObjectProperty::class);
		} catch (\Throwable $cleanupException) {
			$this->logger?->error('Failed to clean up partially provisioned blueprint site.', [
				'site_id' => $destinationSiteId,
				'blueprint_instance' => $sourceInstanceId,
				'error' => $cleanupException->getMessage(),
			]);
		}
	}

	private function sql(string $sql): string
	{
		return $this->tableNames->qualifySql($sql);
	}
}
