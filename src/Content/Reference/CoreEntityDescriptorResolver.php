<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Batch-loads descriptors for core CMS entities (`page`, `reusable_block`,
 * `custom_content_entry`, `navigation_menu`, `template`, `shell`, `content_type`,
 * `taxonomy_term`, `digital_asset`, `pipeline`) via DBAL without site or
 * published-only ORM filters so draft targets are never misclassified as missing.
 */
final class CoreEntityDescriptorResolver implements EntityDescriptorResolverInterface
{
	/** @var array<string, list<string>> */
	private const DISCRIMINATORS_BY_TYPE = [
		'page' => ['page'],
		'reusable_block' => ['reusableblock'],
		'custom_content_entry' => ['customcontententry'],
		'navigation_menu' => ['navigationmenu'],
		'template' => ['template'],
		'shell' => ['shell'],
		'content_type' => ['contenttypedefinition'],
		'taxonomy_term' => ['taxonomyterm'],
		'digital_asset' => ['uploadeddigitalasset', 'externaldigitalasset'],
	];

	/** @var list<string> */
	private const GLOBAL_CAPABLE_TYPES = [
		'reusable_block',
		'navigation_menu',
		'template',
		'shell',
		'content_type',
		'digital_asset',
	];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getSupportedTypes(): array
	{
		return [...array_keys(self::DISCRIMINATORS_BY_TYPE), 'pipeline'];
	}

	public function resolveBatch(string $type, array $ids, ?int $siteId = null): array
	{
		$normalized = EntityReferenceTypeAliases::normalize($type);
		if ('pipeline' === $normalized) {
			return $this->resolvePipelines($ids, $siteId);
		}

		$numericIds = [];
		foreach ($ids as $id) {
			if (ctype_digit($id)) {
				$numericIds[] = (int) $id;
			}
		}
		if ([] === $numericIds) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$lookupTable = $this->tableResolver->resolve('object_lookup');
		$propsTable = $this->tableResolver->resolve('object_properties');
		$cpsTable = $this->tableResolver->resolve('content_publishing_states');

		$where = ['ol.id IN (:ids)'];
		$params = ['ids' => array_values(array_unique($numericIds))];
		$paramTypes = ['ids' => ArrayParameterType::INTEGER];

		$discriminators = self::DISCRIMINATORS_BY_TYPE[$normalized] ?? null;
		if (null !== $discriminators) {
			$where[] = 'LOWER(ol.type) IN (:discriminators)';
			$params['discriminators'] = $discriminators;
			$paramTypes['discriminators'] = ArrayParameterType::STRING;
		}
		if (null !== $siteId) {
			if (in_array($normalized, self::GLOBAL_CAPABLE_TYPES, true)) {
				$where[] = 'ol.site_id IN (:siteId, 0)';
			} else {
				$where[] = 'ol.site_id = :siteId';
			}
			$params['siteId'] = $siteId;
			$paramTypes['siteId'] = ParameterType::INTEGER;
		}

		$rows = $conn->fetchAllAssociative(
			'SELECT ol.id, ol.site_id, LOWER(ol.type) AS otype, ol.is_published, ol.publish_state, ol.page_path, ol.cce_content_type_slug, ol.cce_slug, ol.menu_slug, ol.reusable_slug, ol.ct_slug, ol.ct_label, '.
			'cps.is_live, cps.lifecycle_state, '.
			'p_title.value AS prop_title, p_name.value AS prop_name, p_slug.value AS prop_slug '.
			"FROM {$lookupTable} ol ".
			"LEFT JOIN {$cpsTable} cps ON cps.object_id = ol.id ".
			"LEFT JOIN {$propsTable} p_title ON p_title.object_id = ol.id AND p_title.name = 'title' AND p_title.secret = false ".
			"LEFT JOIN {$propsTable} p_name ON p_name.object_id = ol.id AND p_name.name = 'name' AND p_name.secret = false ".
			"LEFT JOIN {$propsTable} p_slug ON p_slug.object_id = ol.id AND p_slug.name = 'slug' AND p_slug.secret = false ".
			'WHERE '.implode(' AND ', $where),
			$params,
			$paramTypes,
		);

		$siteNames = $this->loadSiteNames(array_map(static fn (array $r): int => (int) $r['site_id'], $rows));
		/** @var array<string, EntityRef> $result */
		$result = [];

		foreach ($rows as $row) {
			$id = (string) (int) $row['id'];
			$rowSiteId = (int) $row['site_id'];
			$resolvedType = EntityReferenceTypeAliases::normalize((string) $row['otype']);

			$label = $this->decodeScalar($row['prop_title'] ?? null) ??
				$this->decodeScalar($row['prop_name'] ?? null) ??
				(is_string($row['ct_label'] ?? null) ? $row['ct_label'] : null) ??
				sprintf('%s #%s', ucfirst(str_replace('_', ' ', $resolvedType)), $id);

			$slug = $this->decodeScalar($row['prop_slug'] ?? null) ??
				$this->firstNonEmpty([
					$row['cce_slug'] ?? null,
					$row['menu_slug'] ?? null,
					$row['reusable_slug'] ?? null,
					$row['ct_slug'] ?? null,
				]);

			$path = is_string($row['page_path'] ?? null) && '' !== $row['page_path'] ? $row['page_path'] : null;

			$hasCps = null !== ($row['lifecycle_state'] ?? null);
			if ($hasCps) {
				$status = (string) $row['lifecycle_state'];
				$isLive = (bool) $row['is_live'];
			} elseif (null !== ($row['publish_state'] ?? null) || null !== ($row['is_published'] ?? null)) {
				$status = is_string($row['publish_state'] ?? null) && '' !== $row['publish_state'] ?
					$row['publish_state'] :
					((bool) ($row['is_published'] ?? false) ? 'published' : 'draft');
				$isLive = (bool) ($row['is_published'] ?? false);
			} else {
				$status = 'active';
				$isLive = true;
			}

			$ctSlug = is_string($row['cce_content_type_slug'] ?? null) ? $row['cce_content_type_slug'] : null;
			$adminUrl = $this->buildAdminUrl($resolvedType, $id, $ctSlug);
			$editorUrl = in_array($resolvedType, ['page', 'reusable_block', 'custom_content_entry', 'template', 'shell'], true) ?
				$adminUrl :
				null;

			$result[$id] = new EntityRef(
				type: $resolvedType,
				id: $id,
				siteId: $rowSiteId,
				label: $label,
				slug: $slug,
				path: $path,
				status: $status,
				isLive: $isLive,
				exists: true,
				adminUrl: $adminUrl,
				editorUrl: $editorUrl,
				siteName: $rowSiteId > 0 ? ($siteNames[$rowSiteId] ?? null) : 'Global',
			);
		}

		return $result;
	}

	public function resolveByKey(string $type, string $key, int $siteId): ?EntityRef
	{
		$normalized = EntityReferenceTypeAliases::normalize($type);
		$conn = $this->entityManager->getConnection();

		if ('page' === $normalized) {
			$routes = $this->tableResolver->resolve('page_route_paths');
			$normalizedPath = ltrim(trim($key), '/');
			if ('' === $normalizedPath) {
				return null;
			}
			$pageId = $conn->fetchOne(
				"SELECT page_id FROM {$routes} WHERE site_id = :siteId AND path = :path LIMIT 1",
				['siteId' => $siteId, 'path' => $normalizedPath],
				['siteId' => ParameterType::INTEGER],
			);
			if (false !== $pageId && is_numeric($pageId)) {
				$batch = $this->resolveBatch('page', [(string) (int) $pageId], $siteId);

				return $batch[(string) (int) $pageId] ?? null;
			}

			return null;
		}

		if ('custom_content_entry' === $normalized) {
			$routes = $this->tableResolver->resolve('custom_content_route_paths');
			$normalizedPath = ltrim(trim($key), '/');
			if ('' === $normalizedPath) {
				return null;
			}
			$entryId = $conn->fetchOne(
				"SELECT entry_id FROM {$routes} WHERE site_id = :siteId AND path = :path LIMIT 1",
				['siteId' => $siteId, 'path' => $normalizedPath],
				['siteId' => ParameterType::INTEGER],
			);
			if (false !== $entryId && is_numeric($entryId)) {
				$batch = $this->resolveBatch('custom_content_entry', [(string) (int) $entryId], $siteId);

				return $batch[(string) (int) $entryId] ?? null;
			}

			return null;
		}

		if ('navigation_menu' === $normalized) {
			$lookup = $this->tableResolver->resolve('object_lookup');
			$menuId = $conn->fetchOne(
				"SELECT id FROM {$lookup} WHERE LOWER(type) = 'navigationmenu' AND site_id = :siteId AND (menu_slug = :key OR menu_location = :key) LIMIT 1",
				['siteId' => $siteId, 'key' => $key],
			);
			if (false !== $menuId && is_numeric($menuId)) {
				$batch = $this->resolveBatch('navigation_menu', [(string) (int) $menuId], $siteId);

				return $batch[(string) (int) $menuId] ?? null;
			}

			return null;
		}

		if ('content_type' === $normalized) {
			$slugReg = $this->tableResolver->resolve('content_type_slug_registry');
			$ctId = $conn->fetchOne(
				"SELECT content_type_id FROM {$slugReg} WHERE slug = :slug LIMIT 1",
				['slug' => $key],
			);
			if (false !== $ctId && is_numeric($ctId)) {
				$batch = $this->resolveBatch('content_type', [(string) (int) $ctId], $siteId);

				return $batch[(string) (int) $ctId] ?? null;
			}

			return null;
		}

		return null;
	}

	/**
	 * @param list<string> $ids
	 *
	 * @return array<int|string, EntityRef>
	 */
	private function resolvePipelines(array $ids, ?int $siteId): array
	{
		$numericIds = [];
		foreach ($ids as $id) {
			if (ctype_digit($id)) {
				$numericIds[] = (int) $id;
			}
		}
		if ([] === $numericIds) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('pipelines');
		$where = ['id IN (:ids)'];
		$params = ['ids' => array_values(array_unique($numericIds))];
		$paramTypes = ['ids' => ArrayParameterType::INTEGER];
		if (null !== $siteId) {
			$where[] = 'site_id IN (:siteId, 0)';
			$params['siteId'] = $siteId;
			$paramTypes['siteId'] = ParameterType::INTEGER;
		}
		$rows = $conn->fetchAllAssociative(
			"SELECT id, site_id, slug, name, enabled FROM {$table} WHERE ".implode(' AND ', $where),
			$params,
			$paramTypes,
		);

		$siteNames = $this->loadSiteNames(array_map(static fn (array $r): int => (int) $r['site_id'], $rows));
		/** @var array<string, EntityRef> $result */
		$result = [];
		foreach ($rows as $row) {
			$id = (string) (int) $row['id'];
			$rowSiteId = (int) $row['site_id'];
			$enabled = (bool) $row['enabled'];
			$result[$id] = new EntityRef(
				type: 'pipeline',
				id: $id,
				siteId: $rowSiteId,
				label: (string) $row['name'],
				slug: (string) $row['slug'],
				status: $enabled ? 'active' : 'disabled',
				isLive: $enabled,
				exists: true,
				adminUrl: "#/pipelines?id={$id}",
				siteName: $rowSiteId > 0 ? ($siteNames[$rowSiteId] ?? null) : 'Global',
			);
		}

		return $result;
	}

	/**
	 * @param list<int> $siteIds
	 *
	 * @return array<int, string>
	 */
	private function loadSiteNames(array $siteIds): array
	{
		$unique = array_values(array_unique(array_filter($siteIds, static fn (int $id): bool => $id > 0)));
		if ([] === $unique) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$propsTable = $this->tableResolver->resolve('object_properties');
		$rows = $conn->fetchAllAssociative(
			"SELECT object_id, value FROM {$propsTable} WHERE object_id IN (:ids) AND name = 'name' AND secret = false",
			['ids' => $unique],
			['ids' => ArrayParameterType::INTEGER],
		);

		$names = [];
		foreach ($rows as $row) {
			$val = $this->decodeScalar($row['value'] ?? null);
			if (null !== $val) {
				$names[(int) $row['object_id']] = $val;
			}
		}

		return $names;
	}

	private function buildAdminUrl(string $type, string $id, ?string $ctSlug): ?string
	{
		return match ($type) {
			'page' => "#/content/pages?id={$id}",
			'reusable_block' => "#/content/reusable-blocks?id={$id}",
			'navigation_menu' => "#/content/menus?id={$id}",
			'template' => "#/admin/templates?id={$id}",
			'shell' => "#/admin/layouts?id={$id}",
			'digital_asset' => "#/assets?id={$id}",
			'content_type' => "#/content/content-types?id={$id}",
			'custom_content_entry' => null !== $ctSlug && '' !== $ctSlug ?
				'#/content/entries/'.rawurlencode($ctSlug)."?id={$id}" :
				'#/content/content-types',
			default => null,
		};
	}

	private function decodeScalar(mixed $raw): ?string
	{
		if (!is_string($raw) || '' === trim($raw)) {
			return null;
		}
		$decoded = json_decode($raw, true);
		if (is_string($decoded) && '' !== trim($decoded)) {
			return trim($decoded);
		}
		if (is_array($decoded)) {
			foreach ($decoded as $v) {
				if (is_string($v) && '' !== trim($v)) {
					return trim($v);
				}
			}
		}

		return trim($raw, "\" \t\n\r");
	}

	/**
	 * @param list<mixed> $candidates
	 */
	private function firstNonEmpty(array $candidates): ?string
	{
		foreach ($candidates as $c) {
			if (is_string($c) && '' !== trim($c)) {
				return trim($c);
			}
		}

		return null;
	}
}
