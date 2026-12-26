<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Indexing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchFieldSourceType;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Service\SearchService;
use iikiti\CMS\Search\Strategy\PostgreSQL\PostgreSQLSearchSqlHelper;

/**
 * Extracts normalized, non-secret, publication-safe conceptual text for CMS
 * objects (pages with published block trees, digital assets with metadata,
 * tags, `extracted_text`, and opt-in `ai_visual_caption`).
 */
final class SearchDocumentExtractor
{
	/** @var list<string> */
	private const DRAFT_PROPERTIES = ['dynamic_blocks_draft', 'blocks_draft', 'settings_draft'];

	/** @var list<string> */
	private const SENSITIVE_USER_PROPERTIES = ['password', 'password_hash', 'mfa_secret', 'totp_secret', 'backup_codes'];

	/** @var list<string> */
	private const BLOCK_TEXT_KEYS = ['text', 'content', 'heading', 'title', 'subtitle', 'label', 'alt', 'caption', 'description', 'summary'];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly PostgreSQLSearchSqlHelper $sqlHelper = new PostgreSQLSearchSqlHelper(),
	) {
	}

	public function extract(
		SearchIndex $index,
		string $objectType,
		int|string $objectId,
		bool $allowPrivateAssets = false,
	): string {
		$normalizedType = strtolower(trim($objectType));
		if ('' === $normalizedType || in_array($normalizedType, SearchService::SENSITIVE_DENIED_TYPES, true)) {
			return '';
		}

		if (SearchIndexType::Frontend === $index->getType()) {
			$allowedPublicTypes = $this->resolvePublicAllowedTypes($index);
			if (!in_array($normalizedType, $allowedPublicTypes, true)) {
				return '';
			}
		}

		$connection = $this->entityManager->getConnection();
		$prefix = $this->sqlHelper->resolveSchemaPrefix($this->tableNames->getSchema());

		$objectRow = $connection->fetchAssociative(
			sprintf('SELECT * FROM %sobject_lookup WHERE id = :id', $prefix),
			['id' => $objectId],
		);
		if (!is_array($objectRow)) {
			return '';
		}

		$isAsset = in_array($normalizedType, ['uploadeddigitalasset', 'externaldigitalasset'], true);
		if ($isAsset && $this->isRowEffectivelyPrivate($objectRow)) {
			if (SearchIndexType::Frontend === $index->getType() || !$allowPrivateAssets) {
				return '';
			}
		}

		$propRows = $connection->fetchAllAssociative(
			sprintf('SELECT name, value FROM %sobject_properties WHERE object_id = :id AND secret = FALSE', $prefix),
			['id' => $objectId],
		);

		$properties = [];
		foreach ($propRows as $propRow) {
			$name = (string) ($propRow['name'] ?? '');
			if ('' === $name) {
				continue;
			}
			if (SearchIndexType::Admin !== $index->getType() && in_array($name, self::DRAFT_PROPERTIES, true)) {
				continue;
			}
			if ('user' === $normalizedType && in_array($name, self::SENSITIVE_USER_PROPERTIES, true)) {
				continue;
			}
			$properties[$name] = $this->decodePropertyValue($propRow['value'] ?? null);
		}

		$parts = [];
		$isAsset = in_array($normalizedType, ['uploadeddigitalasset', 'externaldigitalasset'], true);

		if ($isAsset) {
			$this->collectAssetText($parts, $objectRow, $properties, $prefix, $objectId);
		} elseif ('product' === $normalizedType) {
			$this->collectProductText($parts, $objectRow, $properties, $prefix, $objectId);
		} elseif ('event' === $normalizedType) {
			$this->collectEventText($parts, $objectRow, $properties, $prefix, $objectId);
		} else {
			$this->collectConfiguredFields($parts, $index, $objectRow, $properties, $normalizedType);
			if ('page' === $normalizedType && isset($properties['dynamic_blocks'])) {
				$this->collectBlockTreeText($parts, $properties['dynamic_blocks']);
			}
		}

		$joined = implode("\n\n", array_values(array_filter(
			array_map(fn (string $part): string => $this->stripAndNormalize($part), $parts),
			static fn (string $part): bool => '' !== $part,
		)));

		return $joined;
	}

	/**
	 * @param list<string>        $parts
	 * @param array<string,mixed> $objectRow
	 * @param array<string,mixed> $properties
	 */
	private function collectConfiguredFields(
		array &$parts,
		SearchIndex $index,
		array $objectRow,
		array $properties,
		string $normalizedType,
	): void {
		$seen = [];
		foreach ($index->getFields() as $field) {
			$source = $field->getSource();
			if (SearchFieldSourceType::Column === $field->getSourceType() || SearchFieldSourceType::Alias === $field->getSourceType()) {
				if (in_array($source, ['id', 'type', 'created_date', 'updated_at', 'site_id', 'creator_id'], true)) {
					continue;
				}
				if ('user' === $normalizedType && in_array($source, self::SENSITIVE_USER_PROPERTIES, true)) {
					continue;
				}
				$val = $objectRow[$source] ?? null;
				$this->appendReadableValue($parts, $val, $seen);
			} elseif (SearchFieldSourceType::Property === $field->getSourceType()) {
				if (isset($properties[$source])) {
					$this->appendReadableValue($parts, $properties[$source], $seen);
				}
			}
		}
	}

	/**
	 * @param list<string>        $parts
	 * @param array<string,mixed> $objectRow
	 * @param array<string,mixed> $properties
	 */
	private function collectAssetText(
		array &$parts,
		array $objectRow,
		array $properties,
		string $prefix,
		int|string $objectId,
	): void {
		$seen = [];
		foreach (['asset_title', 'asset_original_name', 'asset_mime_type', 'asset_license_notes'] as $col) {
			if (isset($objectRow[$col]) && is_string($objectRow[$col])) {
				$this->appendReadableValue($parts, $objectRow[$col], $seen);
			}
		}

		$folderId = $objectRow['asset_folder_id'] ?? null;
		if (null !== $folderId && is_numeric($folderId)) {
			try {
				$folderName = $this->entityManager->getConnection()->fetchOne(
					sprintf('SELECT folder_name FROM %sobject_lookup WHERE id = :fid', $prefix),
					['fid' => $folderId],
				);
				if (is_string($folderName) && '' !== trim($folderName)) {
					$this->appendReadableValue($parts, $folderName, $seen);
				}
			} catch (\Throwable) {
			}
		}

		foreach (['default_alt', 'default_caption', 'description', 'tags', 'ai_visual_caption', 'extracted_text'] as $propKey) {
			if (isset($properties[$propKey])) {
				$this->appendReadableValue($parts, $properties[$propKey], $seen);
			}
		}

		// Include relational DigitalAssetTag names if the 'tags' property hasn't been synced yet.
		if (!isset($properties['tags'])) {
			try {
				$tagNames = $this->entityManager->getConnection()->fetchFirstColumn(
					sprintf(
						'SELECT t.tag_name FROM %sdigital_asset_tags dat '.
						'INNER JOIN %sobject_lookup t ON t.id = dat.tag_id '.
						'WHERE dat.asset_id = :id AND t.tag_name IS NOT NULL',
						$prefix,
						$prefix,
					),
					['id' => $objectId],
				);
				foreach ($tagNames as $tagName) {
					if (is_string($tagName)) {
						$this->appendReadableValue($parts, $tagName, $seen);
					}
				}
			} catch (\Throwable) {
			}
		}
	}

	/**
	 * Extracts conceptual text for ecommerce products (title, descriptions,
	 * taxonomy terms). Never embeds prices, stock counts, or internal IDs.
	 *
	 * @param list<string>        $parts
	 * @param array<string,mixed> $objectRow
	 * @param array<string,mixed> $properties
	 */
	private function collectProductText(
		array &$parts,
		array $objectRow,
		array $properties,
		string $prefix,
		int|string $objectId,
	): void {
		$seen = [];
		foreach (['title', 'short_description', 'description', 'meta_description', 'tags'] as $propKey) {
			if (isset($properties[$propKey])) {
				$this->appendReadableValue($parts, $properties[$propKey], $seen);
			}
		}
		if (isset($objectRow['ecom_slug']) && is_string($objectRow['ecom_slug'])) {
			$this->appendReadableValue($parts, str_replace(['-', '_'], ' ', $objectRow['ecom_slug']), $seen);
		}
		$this->collectTaxonomyTermNames($parts, $prefix, $objectId, $seen);
	}

	/**
	 * Extracts conceptual text for events (title, summary, description, venue,
	 * start date, taxonomy terms).
	 *
	 * @param list<string>        $parts
	 * @param array<string,mixed> $objectRow
	 * @param array<string,mixed> $properties
	 */
	private function collectEventText(
		array &$parts,
		array $objectRow,
		array $properties,
		string $prefix,
		int|string $objectId,
	): void {
		$seen = [];
		foreach (['title', 'summary', 'description', 'meta_description'] as $propKey) {
			if (isset($properties[$propKey])) {
				$this->appendReadableValue($parts, $properties[$propKey], $seen);
			}
		}
		if (isset($objectRow['evt_venue_name']) && is_string($objectRow['evt_venue_name'])) {
			$this->appendReadableValue($parts, $objectRow['evt_venue_name'], $seen);
		}
		if (isset($objectRow['evt_start_at']) && is_string($objectRow['evt_start_at'])) {
			$this->appendReadableValue($parts, substr($objectRow['evt_start_at'], 0, 10), $seen);
		}
		$this->collectTaxonomyTermNames($parts, $prefix, $objectId, $seen);
	}

	/**
	 * @param list<string>       $parts
	 * @param array<string,bool> $seen
	 */
	private function collectTaxonomyTermNames(array &$parts, string $prefix, int|string $objectId, array &$seen): void
	{
		try {
			$rows = $this->entityManager->getConnection()->fetchFirstColumn(
				sprintf(
					'SELECT p.value '.
					'FROM %sobject_taxonomy_terms ot '.
					"INNER JOIN %sobject_properties p ON p.object_id = ot.term_id AND p.name IN ('name', 'title') AND p.secret = FALSE ".
					'WHERE ot.object_id = :id',
					$prefix,
					$prefix,
				),
				['id' => $objectId],
			);
			foreach ($rows as $rawValue) {
				$decoded = $this->decodePropertyValue($rawValue);
				$this->appendReadableValue($parts, $decoded, $seen);
			}
		} catch (\Throwable) {
		}
	}

	/**
	 * @param list<string> $parts
	 */
	private function collectBlockTreeText(array &$parts, mixed $node): void
	{
		if (is_string($node)) {
			$parts[] = $node;

			return;
		}
		if (!is_array($node)) {
			return;
		}

		foreach ($node as $key => $value) {
			if (is_string($key) && in_array(strtolower($key), self::BLOCK_TEXT_KEYS, true)) {
				if (is_string($value)) {
					$parts[] = $value;
				} elseif (is_array($value)) {
					$seen = [];
					$this->appendReadableValue($parts, $value, $seen);
				}
			} elseif (in_array($key, ['blocks', 'children', 'items', 'attributes', 'props'], true) || is_int($key)) {
				$this->collectBlockTreeText($parts, $value);
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private function resolvePublicAllowedTypes(SearchIndex $index): array
	{
		$configured = $index->getOption('public_types');
		if (!is_array($configured)) {
			return SearchService::DEFAULT_PUBLIC_ALLOWED_TYPES;
		}

		$allowed = [];
		foreach ($configured as $type) {
			if (!is_string($type)) {
				continue;
			}
			$normalized = strtolower(trim($type));
			if ('' !== $normalized && !in_array($normalized, SearchService::SENSITIVE_DENIED_TYPES, true)) {
				$allowed[] = $normalized;
			}
		}

		return array_values(array_unique($allowed));
	}

	/**
	 * @param array<string,mixed> $objectRow
	 */
	private function isRowEffectivelyPrivate(array $objectRow): bool
	{
		$visibility = strtolower(trim((string) ($objectRow['asset_visibility'] ?? 'private')));
		if ('public' !== $visibility) {
			return true;
		}

		$expiresAt = $objectRow['asset_expires_at'] ?? null;
		$expiryAction = strtolower(trim((string) ($objectRow['asset_expiry_action'] ?? '')));
		if (AbstractDigitalAsset::EXPIRY_ACTION_MAKE_PRIVATE === $expiryAction && is_string($expiresAt) && '' !== trim($expiresAt)) {
			try {
				if (new \DateTimeImmutable($expiresAt) <= new \DateTimeImmutable()) {
					return true;
				}
			} catch (\Throwable) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string>       $parts
	 * @param array<string,bool> $seen
	 */
	private function appendReadableValue(array &$parts, mixed $value, array &$seen): void
	{
		if (is_string($value) || is_numeric($value)) {
			$str = trim((string) $value);
			if ('' !== $str && !isset($seen[$str])) {
				$seen[$str] = true;
				$parts[] = $str;
			}

			return;
		}

		if (!is_array($value)) {
			return;
		}

		// Handle LocalizedValue JSON shapes (`translations` / `segments`) and plain arrays (e.g., tags).
		if (isset($value['translations']) && is_array($value['translations'])) {
			foreach ($value['translations'] as $translated) {
				$this->appendReadableValue($parts, $translated, $seen);
			}

			return;
		}
		if (isset($value['segments']) && is_array($value['segments'])) {
			$combined = [];
			foreach ($value['segments'] as $segment) {
				if (is_array($segment) && is_string($segment['text'] ?? null)) {
					$combined[] = $segment['text'];
				}
			}
			if ([] !== $combined) {
				$this->appendReadableValue($parts, implode(' ', $combined), $seen);
			}

			return;
		}

		foreach ($value as $item) {
			$this->appendReadableValue($parts, $item, $seen);
		}
	}

	private function decodePropertyValue(mixed $raw): mixed
	{
		if (!is_string($raw)) {
			return $raw;
		}

		try {
			return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return $raw;
		}
	}

	private function stripAndNormalize(string $raw): string
	{
		$withoutScripts = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $raw) ?? $raw;
		$plain = html_entity_decode(strip_tags($withoutScripts), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
	}
}
