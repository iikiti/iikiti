<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Query\Table\TableRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

final class DatabaseTableNameResolver implements ResetInterface
{
	private const TABLES = [
		'batch_jobs', 'batch_items', 'batch_item_dependencies', 'batch_item_dependency_refs', 'batch_events',
		'batch_schedules', 'batch_schedule_runs', 'maintenance_runner_state', 'site_transfer_identity', 'site_transfer_object_map',
		'site_transfer_credentials', 'object_identity', 'object_lookup', 'objects', 'object_properties', 'object_property_locale_index', 'object_locale_index_collation', 'digital_asset_site_grants', 'content_revisions', 'content_revision_heads', 'reusable_block_usages', 'entity_references', 'page_route_paths', 'taxonomy_slug_registry', 'taxonomy_term_slug_registry', 'object_taxonomy_terms', 'content_type_slug_registry', 'custom_content_route_paths', 'navigation_menu_slug_registry', 'navigation_menu_location_registry',
	];

	private ?string $assetGrantSchema = null;
	private bool $assetGrantSchemaResolved = false;
	private ?string $fallbackRegex = null;

	public function __construct(
		private readonly Connection $connection,
		#[Autowire('%env(DB_SCHEMA)%')]
		private readonly string $schema = '',
		private readonly ?TableRegistry $tableRegistry = null,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->assetGrantSchema = null;
		$this->assetGrantSchemaResolved = false;
	}

	public function resolve(string $table): string
	{
		$qualifiedTable = $this->connection->quoteSingleIdentifier($table);
		$schema = 'digital_asset_site_grants' === $table ? ($this->getAssetGrantSchema() ?? $this->schema) : $this->schema;
		if ('' === $schema) {
			return $qualifiedTable;
		}

		return $this->connection->quoteSingleIdentifier($schema).'.'.$qualifiedTable;
	}

	public function resolveSiteTable(string $baseTable, int $siteId): string
	{
		return $this->resolve(SiteTableRegistry::formatSiteTableName($baseTable, $siteId));
	}

	public function getSchema(): string
	{
		return $this->schema;
	}

	public function hasAssetGrantTable(): bool
	{
		return null !== $this->getAssetGrantSchema();
	}

	public function qualifySql(string $sql): string
	{
		if ('' === $this->schema) {
			return $sql;
		}
		$regex = $this->tableRegistry?->getAutoQualifyRegex() ?? $this->getFallbackRegex();

		return preg_replace_callback(
			$regex,
			fn (array $matches): string => $this->resolve(strtolower($matches[1])),
			$sql,
		) ?? $sql;
	}

	private function getFallbackRegex(): string
	{
		if (null !== $this->fallbackRegex) {
			return $this->fallbackRegex;
		}

		$tables = self::TABLES;
		usort($tables, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
		$alternation = implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), $tables));

		return $this->fallbackRegex = '/(?<![A-Za-z0-9_.:"\'])('.$alternation.')(?=\s|\(|,|\)|;|$)/i';
	}

	private function getAssetGrantSchema(): ?string
	{
		if ($this->assetGrantSchemaResolved) {
			return $this->assetGrantSchema;
		}
		$this->assetGrantSchemaResolved = true;
		if ('' === $this->schema) {
			$this->assetGrantSchema = $this->tableExists('digital_asset_site_grants') ? '' : null;

			return $this->assetGrantSchema;
		}
		if ($this->tableExists($this->schema.'.digital_asset_site_grants')) {
			$this->assetGrantSchema = $this->schema;
		} elseif ($this->tableExists('public.digital_asset_site_grants')) {
			$this->assetGrantSchema = 'public';
		}

		return $this->assetGrantSchema;
	}

	private function tableExists(string $table): bool
	{
		$result = $this->connection->fetchOne('SELECT to_regclass(:table) IS NOT NULL', ['table' => $table]);

		return in_array($result, [true, 1, '1', 't', 'true'], true);
	}
}
