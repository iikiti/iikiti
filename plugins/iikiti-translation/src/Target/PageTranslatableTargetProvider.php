<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Target;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Value\LocalizedValue;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\CMS\Web\BlockEditor\Workflow\LocaleAwareSaveWorkflowInterface;
use iikiti\Extension\Translation\Contract\TranslatableTargetProviderInterface;
use iikiti\Extension\Translation\Dto\ApplyTranslationResult;
use iikiti\Extension\Translation\Dto\TranslatableUnit;

/**
 * Extracts and applies translatable `LocalizedValue` properties and per-locale
 * block trees on `Page`. Enforces strict draft-only writes when `$publish === false`,
 * stages draft property translations under `localized_properties_draft`, sanitizes
 * all richtext fields via `RichTextSanitizer`, and only allows text fields declared
 * by `BlockTypeRegistry`.
 */
final readonly class PageTranslatableTargetProvider implements TranslatableTargetProviderInterface
{
	public const DRAFT_PROPERTIES_KEY = 'localized_properties_draft';
	private const ALLOWED_FIELD_TYPES = ['text', 'textarea', 'richtext'];
	private const FALLBACK_TEXT_KEYS = ['text', 'content', 'caption', 'alt'];
	private const TRANSLATABLE_PROPERTIES = [
		'title',
		'description',
		'meta_title',
		'meta_description',
		'og_title',
		'og_description',
	];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private BlockTypeRegistry $blockTypes,
		private BlockTreeSanitizer $treeSanitizer,
		private RichTextSanitizer $richTextSanitizer,
		private DatabaseTableNameResolver $tableResolver,
		private ?LocaleAwareSaveWorkflowInterface $saveWorkflow = null,
	) {
	}

	#[\Override]
	public function getObjectType(): string
	{
		return 'page';
	}

	#[\Override]
	public function loadObject(int $siteId, int $objectId): ?DbObject
	{
		$repo = $this->entityManager->getRepository(Page::class);
		$page = $repo->find($objectId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$page instanceof Page || (int) $page->getSiteId() !== $siteId) {
			return null;
		}

		return $page;
	}

	#[\Override]
	public function listSiteObjectIds(int $siteId, int $limit = 100, int $offset = 0): array
	{
		$objectsTable = $this->tableResolver->resolve('objects');
		$rows = $this->entityManager->getConnection()->fetchFirstColumn(
			sprintf('SELECT id FROM %s WHERE site_id = :siteId AND type = :type ORDER BY id ASC LIMIT :limit OFFSET :offset', $objectsTable),
			['siteId' => $siteId, 'type' => 'page', 'limit' => max(1, min(500, $limit)), 'offset' => max(0, $offset)],
			['siteId' => ParameterType::INTEGER, 'type' => ParameterType::STRING, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
		);

		return array_map(static fn (mixed $id): int => (int) $id, $rows);
	}

	#[\Override]
	public function extractUnits(DbObject $object, string $sourceLocale, string $targetLocale, bool $preferDraft = false): array
	{
		$units = [];
		$draftPropsMap = $this->readDraftPropertiesMap($object, $targetLocale);

		foreach (self::TRANSLATABLE_PROPERTIES as $propName) {
			$raw = $object->getProperties()->get($propName)?->getValue();
			if (LocalizedValue::isLocalizedArray($raw)) {
				$translations = is_array($raw['translations'] ?? null) ? $raw['translations'] : [];
				$sourceText = is_string($translations[$sourceLocale] ?? null) ? $translations[$sourceLocale] : null;
				if (null === $sourceText || '' === trim($sourceText)) {
					continue;
				}
				$liveTarget = is_string($translations[$targetLocale] ?? null) ? $translations[$targetLocale] : null;
				$targetText = $preferDraft && array_key_exists($propName, $draftPropsMap) ?
					$draftPropsMap[$propName] :
					$liveTarget;
				$units[] = new TranslatableUnit(
					unitId: 'prop:'.$propName,
					label: ucfirst(str_replace('_', ' ', $propName)),
					sourceText: $sourceText,
					targetText: $targetText,
					isHtml: false,
					field: $propName,
					kind: 'property',
				);
			} elseif (is_string($raw) && '' !== trim($raw)) {
				$targetText = $preferDraft && array_key_exists($propName, $draftPropsMap) ?
					$draftPropsMap[$propName] :
					null;
				$units[] = new TranslatableUnit(
					unitId: 'prop:'.$propName,
					label: ucfirst(str_replace('_', ' ', $propName)),
					sourceText: $raw,
					targetText: $targetText,
					isHtml: false,
					field: $propName,
					kind: 'property',
				);
			}
		}

		$sourceTree = $this->readSourceTree($object, $preferDraft);
		$targetTree = $this->readTargetTree($object, $targetLocale, $preferDraft);

		foreach ($sourceTree as $region => $nodes) {
			if (!is_array($nodes)) {
				continue;
			}
			$targetRegionNodes = is_array($targetTree[$region] ?? null) ? $targetTree[$region] : [];
			$targetIndex = $this->indexNodesById($targetRegionNodes);
			$this->extractFromNodes($nodes, $targetIndex, 'blocks.'.$region, $units);
		}

		return $units;
	}

	#[\Override]
	public function applyTranslations(
		DbObject $object,
		string $targetLocale,
		array $translatedUnits,
		User $actor,
		bool $publish = false,
		?string $ifMatchVersion = null,
	): ApplyTranslationResult {
		if (!$object instanceof Page) {
			return new ApplyTranslationResult(false, 0, error: 'Target object is not a Page.');
		}

		$applied = 0;
		$warnings = [];
		$propUpdates = [];
		$blockUpdates = [];

		foreach ($translatedUnits as $unitId => $text) {
			if (str_starts_with($unitId, 'prop:')) {
				$propName = substr($unitId, 5);
				if (!in_array($propName, self::TRANSLATABLE_PROPERTIES, true)) {
					$warnings[] = sprintf('Skipped unsupported property unit "%s".', $unitId);
					continue;
				}
				// Plain text only for Page metadata properties.
				$propUpdates[$propName] = strip_tags($text);
				continue;
			}
			if (str_starts_with($unitId, 'block:')) {
				$blockUpdates[$unitId] = $text;
			}
		}

		// Apply block tree first so a workflow failure never leaves dirty property edits.
		$version = null;
		if ([] !== $blockUpdates) {
			$sourceTree = $this->readSourceTree($object, preferDraft: false);
			$targetDraft = $this->readTargetTree($object, $targetLocale, preferDraft: true);
			$mergedTree = $this->mergeTrees($sourceTree, $targetDraft);

			foreach ($mergedTree as $region => $nodes) {
				if (!is_array($nodes)) {
					continue;
				}
				$mergedTree[$region] = $this->applyToNodes($nodes, 'blocks.'.$region, $blockUpdates, $applied);
			}

			$sanitized = $this->treeSanitizer->sanitizeTree($mergedTree);

			if (null !== $this->saveWorkflow && null !== $object->getId()) {
				$res = $this->saveWorkflow->saveForLocale(
					'object',
					(int) $object->getId(),
					$sanitized,
					$ifMatchVersion,
					$actor,
					$targetLocale,
				);
				if (true !== $res['ok']) {
					return new ApplyTranslationResult(
						ok: false,
						appliedUnits: 0,
						version: $res['version'] ?? null,
						warnings: $warnings,
						error: is_string($res['error'] ?? null) ? $res['error'] : 'Failed to save localized block tree.',
					);
				}
				$version = $res['version'];

				if ($publish) {
					$pubRes = $this->saveWorkflow->publishForLocale('object', (int) $object->getId(), $actor, $targetLocale);
					if (true !== $pubRes['ok']) {
						$warnings[] = 'Draft saved, but publishing the target locale failed.';
						$publish = false;
					} else {
						$version = $pubRes['version'] ?? $version;
					}
				}
			} else {
				$draftMap = $object->getProperties()->get('dynamic_blocks_draft_locales')?->getValue();
				$draftMap = is_array($draftMap) ? $draftMap : [];
				$draftMap[$targetLocale] = $sanitized;
				$object->setProperty('dynamic_blocks_draft_locales', $draftMap);

				if ($publish) {
					$liveMap = $object->getProperties()->get('dynamic_blocks_locales')?->getValue();
					$liveMap = is_array($liveMap) ? $liveMap : [];
					$liveMap[$targetLocale] = $sanitized;
					$object->setProperty('dynamic_blocks_locales', $liveMap);
				}

				$currentVersion = $object->getProperties()->get('dynamic_version')?->getValue();
				$version = (is_numeric($currentVersion) ? (int) $currentVersion : 0) + 1;
				$object->setProperty('dynamic_version', $version);
			}
		}

		if ([] !== $propUpdates) {
			if ($publish) {
				foreach ($propUpdates as $propName => $cleanText) {
					$existing = $object->getProperties()->get($propName)?->getValue();
					$translations = [];
					if (LocalizedValue::isLocalizedArray($existing) && is_array($existing['translations'] ?? null)) {
						foreach ($existing['translations'] as $loc => $val) {
							if (is_string($loc) && is_string($val)) {
								$translations[$loc] = $val;
							}
						}
					} elseif (is_string($existing) && '' !== trim($existing)) {
						$defaultLocale = $object->getDefaultLocale()?->getTag() ?? 'und';
						$translations[$defaultLocale] = $existing;
					}
					$translations[$targetLocale] = $cleanText;
					$object->setProperty($propName, LocalizedValue::fromTranslations($translations));
					++$applied;
				}
				// Clear staged draft overrides for promoted keys.
				$allDrafts = $this->readAllDraftProperties($object);
				if (isset($allDrafts[$targetLocale])) {
					foreach (array_keys($propUpdates) as $propName) {
						unset($allDrafts[$targetLocale][$propName]);
					}
					if ([] === $allDrafts[$targetLocale]) {
						unset($allDrafts[$targetLocale]);
					}
					$object->setProperty(self::DRAFT_PROPERTIES_KEY, $allDrafts);
				}
			} else {
				// Draft-only: never mutate live LocalizedValue properties.
				$allDrafts = $this->readAllDraftProperties($object);
				$localeDraft = is_array($allDrafts[$targetLocale] ?? null) ? $allDrafts[$targetLocale] : [];
				foreach ($propUpdates as $propName => $cleanText) {
					$localeDraft[$propName] = $cleanText;
					++$applied;
				}
				$allDrafts[$targetLocale] = $localeDraft;
				$object->setProperty(self::DRAFT_PROPERTIES_KEY, $allDrafts);
			}
		}

		$this->entityManager->persist($object);
		$this->entityManager->flush();

		return new ApplyTranslationResult(
			ok: true,
			appliedUnits: $applied,
			version: $version,
			published: $publish,
			warnings: $warnings,
		);
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private function readAllDraftProperties(DbObject $object): array
	{
		$raw = $object->getProperties()->get(self::DRAFT_PROPERTIES_KEY)?->getValue();
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $loc => $map) {
			if (!is_string($loc) || !is_array($map)) {
				continue;
			}
			foreach ($map as $k => $v) {
				if (is_string($k) && is_string($v)) {
					$out[$loc][$k] = $v;
				}
			}
		}

		return $out;
	}

	/**
	 * @return array<string, string>
	 */
	private function readDraftPropertiesMap(DbObject $object, string $targetLocale): array
	{
		return $this->readAllDraftProperties($object)[$targetLocale] ?? [];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function readSourceTree(DbObject $object, bool $preferDraft): array
	{
		$primaryKey = $preferDraft ? 'dynamic_blocks_draft' : 'dynamic_blocks';
		$fallbackKey = $preferDraft ? 'dynamic_blocks' : 'dynamic_blocks_draft';
		$primary = $object->getProperties()->get($primaryKey)?->getValue();
		if (is_array($primary) && [] !== $primary) {
			return $primary;
		}
		$fallback = $object->getProperties()->get($fallbackKey)?->getValue();

		return is_array($fallback) ? $fallback : [];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function readTargetTree(DbObject $object, string $targetLocale, bool $preferDraft): array
	{
		$keys = $preferDraft ?
			['dynamic_blocks_draft_locales', 'dynamic_blocks_locales'] :
			['dynamic_blocks_locales', 'dynamic_blocks_draft_locales'];

		foreach ($keys as $key) {
			$map = $object->getProperties()->get($key)?->getValue();
			if (is_array($map) && is_array($map[$targetLocale] ?? null)) {
				return $map[$targetLocale];
			}
		}

		return [];
	}

	/**
	 * Merges `$sourceTree` structure with existing translated content from `$targetDraft`
	 * so newly added source blocks/regions are never dropped when applying translations.
	 *
	 * @param array<string, mixed> $sourceTree
	 * @param array<string, mixed> $targetDraft
	 *
	 * @return array<string, mixed>
	 */
	private function mergeTrees(array $sourceTree, array $targetDraft): array
	{
		if ([] === $targetDraft) {
			return $sourceTree;
		}
		if ([] === $sourceTree) {
			return $targetDraft;
		}

		$merged = $sourceTree;
		foreach ($sourceTree as $region => $sourceNodes) {
			if (!is_array($sourceNodes)) {
				continue;
			}
			$targetRegion = is_array($targetDraft[$region] ?? null) ? $targetDraft[$region] : [];
			$targetIndex = $this->indexNodesById($targetRegion);
			$merged[$region] = $this->overlayTargetNodes($sourceNodes, $targetIndex);
		}

		return $merged;
	}

	/**
	 * @param array<mixed>                        $sourceNodes
	 * @param array<string, array<string, mixed>> $targetIndex
	 *
	 * @return array<mixed>
	 */
	private function overlayTargetNodes(array $sourceNodes, array $targetIndex): array
	{
		foreach ($sourceNodes as $i => $node) {
			if (!is_array($node)) {
				continue;
			}
			$blockId = is_string($node['id'] ?? null) ? $node['id'] : '';
			$type = is_string($node['type'] ?? null) ? $node['type'] : '';
			$existing = '' !== $blockId ? ($targetIndex[$blockId] ?? null) : null;

			if (null !== $existing && is_array($node['content'] ?? null) && is_array($existing['content'] ?? null)) {
				$textFields = $this->textFieldsForType($type);
				foreach (array_keys($textFields) as $fieldKey) {
					if (isset($existing['content'][$fieldKey]) && is_string($existing['content'][$fieldKey])) {
						$node['content'][$fieldKey] = $existing['content'][$fieldKey];
					}
				}
			}

			if (is_array($node['children'] ?? null)) {
				$node['children'] = $this->overlayTargetNodes($node['children'], $targetIndex);
			}
			$sourceNodes[$i] = $node;
		}

		return $sourceNodes;
	}

	/**
	 * @param array<mixed> $nodes
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function indexNodesById(array $nodes): array
	{
		$index = [];
		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}
			$id = $node['id'] ?? null;
			if (is_string($id) && '' !== $id) {
				$index[$id] = $node;
			}
			if (is_array($node['children'] ?? null)) {
				$index += $this->indexNodesById($node['children']);
			}
		}

		return $index;
	}

	/**
	 * @param array<mixed>                        $nodes
	 * @param array<string, array<string, mixed>> $targetIndex
	 * @param list<TranslatableUnit>              $units
	 */
	private function extractFromNodes(array $nodes, array $targetIndex, string $prefix, array &$units): void
	{
		foreach ($nodes as $i => $node) {
			if (!is_array($node)) {
				continue;
			}
			$blockId = is_string($node['id'] ?? null) && '' !== $node['id'] ? $node['id'] : (string) $i;
			$type = is_string($node['type'] ?? null) ? $node['type'] : '';
			$targetNode = $targetIndex[$blockId] ?? null;

			if (is_array($node['content'] ?? null)) {
				$textFields = $this->textFieldsForType($type);
				foreach ($node['content'] as $fieldKey => $value) {
					if (!is_string($fieldKey) || !isset($textFields[$fieldKey]) || !is_string($value) || '' === trim($value)) {
						continue;
					}
					$targetVal = is_array($targetNode['content'] ?? null) && is_string($targetNode['content'][$fieldKey] ?? null) ?
						$targetNode['content'][$fieldKey] :
						null;
					$units[] = new TranslatableUnit(
						unitId: sprintf('block:%s.%s.%s', $prefix, $blockId, $fieldKey),
						label: sprintf('%s (%s)', ucfirst('' !== $type ? $type : 'block'), $fieldKey),
						sourceText: $value,
						targetText: $targetVal,
						isHtml: 'richtext' === $textFields[$fieldKey],
						blockId: $blockId,
						field: $fieldKey,
						kind: 'block',
					);
				}
			}

			if (is_array($node['children'] ?? null)) {
				$this->extractFromNodes($node['children'], $targetIndex, $prefix.'.'.$blockId, $units);
			}
		}
	}

	/**
	 * @param array<mixed>          $nodes
	 * @param array<string, string> $updates
	 *
	 * @return array<mixed>
	 */
	private function applyToNodes(array $nodes, string $prefix, array $updates, int &$applied): array
	{
		foreach ($nodes as $i => $node) {
			if (!is_array($node)) {
				continue;
			}
			$blockId = is_string($node['id'] ?? null) && '' !== $node['id'] ? $node['id'] : (string) $i;
			$type = is_string($node['type'] ?? null) ? $node['type'] : '';

			if (is_array($node['content'] ?? null)) {
				// Only allow updates to declared translatable text fields (never url/href/src/etc.).
				$allowedFields = $this->textFieldsForType($type);
				foreach ($allowedFields as $fieldKey => $fieldType) {
					$unitId = sprintf('block:%s.%s.%s', $prefix, $blockId, $fieldKey);
					if (!isset($updates[$unitId])) {
						continue;
					}
					$raw = $updates[$unitId];
					$node['content'][$fieldKey] = 'richtext' === $fieldType ?
						$this->richTextSanitizer->sanitize($raw) :
						strip_tags($raw);
					++$applied;
				}
			}
			if (is_array($node['children'] ?? null)) {
				$node['children'] = $this->applyToNodes($node['children'], $prefix.'.'.$blockId, $updates, $applied);
			}
			$nodes[$i] = $node;
		}

		return $nodes;
	}

	/**
	 * @return array<string, string> fieldKey => fieldType
	 */
	private function textFieldsForType(string $type): array
	{
		$fields = [];
		$def = '' !== $type ? $this->blockTypes->get($type) : null;
		if (null !== $def) {
			foreach ($def->contentFields as $spec) {
				$key = is_string($spec['key'] ?? null) ? $spec['key'] : '';
				$ft = is_string($spec['type'] ?? null) ? $spec['type'] : '';
				if ('' !== $key && in_array($ft, self::ALLOWED_FIELD_TYPES, true)) {
					$fields[$key] = $ft;
				}
			}
		}

		if ([] === $fields) {
			foreach (self::FALLBACK_TEXT_KEYS as $key) {
				$fields[$key] = 'text' === $key || 'content' === $key ? 'richtext' : 'text';
			}
		}

		return $fields;
	}
}
