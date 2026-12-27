<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Target;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Value\LocalizedValue;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\Extension\Translation\Contract\TranslatableTargetProviderInterface;
use iikiti\Extension\Translation\Dto\ApplyTranslationResult;
use iikiti\Extension\Translation\Dto\TranslatableUnit;

/**
 * Extracts and applies `LocalizedValue` properties on `CustomContentEntry` objects.
 * Strictly allowlists existing `LocalizedValue` properties (never creates arbitrary
 * properties), enforces draft-only staging under `localized_properties_draft` when
 * `$publish === false`, and sanitizes HTML values via `RichTextSanitizer`.
 */
final readonly class CustomContentEntryTranslatableTargetProvider implements TranslatableTargetProviderInterface
{
	public const DRAFT_PROPERTIES_KEY = 'localized_properties_draft';
	private const SKIP_PROPERTIES = [
		'locale_settings',
		'localized_properties_draft',
		'content_type',
		'content_type_id',
		'dynamic_blocks',
		'dynamic_blocks_draft',
		'dynamic_blocks_locales',
		'dynamic_blocks_draft_locales',
		'dynamic_version',
		'draft_version',
		'content_epoch',
	];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private RichTextSanitizer $richTextSanitizer,
		private DatabaseTableNameResolver $tableResolver,
	) {
	}

	#[\Override]
	public function getObjectType(): string
	{
		return 'customcontententry';
	}

	#[\Override]
	public function loadObject(int $siteId, int $objectId): ?DbObject
	{
		$repo = $this->entityManager->getRepository(CustomContentEntry::class);
		$entry = $repo->find($objectId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId) {
			return null;
		}

		return $entry;
	}

	#[\Override]
	public function listSiteObjectIds(int $siteId, int $limit = 100, int $offset = 0): array
	{
		$objectsTable = $this->tableResolver->resolve('objects');
		$rows = $this->entityManager->getConnection()->fetchFirstColumn(
			sprintf('SELECT id FROM %s WHERE site_id = :siteId AND type = :type ORDER BY id ASC LIMIT :limit OFFSET :offset', $objectsTable),
			['siteId' => $siteId, 'type' => 'customcontententry', 'limit' => max(1, min(500, $limit)), 'offset' => max(0, $offset)],
			['siteId' => ParameterType::INTEGER, 'type' => ParameterType::STRING, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
		);

		return array_map(static fn (mixed $id): int => (int) $id, $rows);
	}

	#[\Override]
	public function extractUnits(DbObject $object, string $sourceLocale, string $targetLocale, bool $preferDraft = false): array
	{
		$units = [];
		$draftPropsMap = $this->readAllDraftProperties($object)[$targetLocale] ?? [];

		foreach ($object->getProperties() as $name => $property) {
			if (in_array($name, self::SKIP_PROPERTIES, true)) {
				continue;
			}
			$raw = $property->getValue();
			if (!LocalizedValue::isLocalizedArray($raw)) {
				continue;
			}
			$translations = is_array($raw['translations'] ?? null) ? $raw['translations'] : [];
			$sourceText = is_string($translations[$sourceLocale] ?? null) ? $translations[$sourceLocale] : null;
			if (null === $sourceText || '' === trim($sourceText)) {
				continue;
			}
			$liveTarget = is_string($translations[$targetLocale] ?? null) ? $translations[$targetLocale] : null;
			$targetText = $preferDraft && array_key_exists($name, $draftPropsMap) ?
				$draftPropsMap[$name] :
				$liveTarget;
			$units[] = new TranslatableUnit(
				unitId: 'prop:'.$name,
				label: ucfirst(str_replace('_', ' ', $name)),
				sourceText: $sourceText,
				targetText: $targetText,
				isHtml: str_contains($sourceText, '<'),
				field: $name,
				kind: 'property',
			);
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
		if (!$object instanceof CustomContentEntry) {
			return new ApplyTranslationResult(false, 0, error: 'Target object is not a CustomContentEntry.');
		}

		$applied = 0;
		$warnings = [];
		$allDrafts = $this->readAllDraftProperties($object);
		$localeDraft = $allDrafts[$targetLocale] ?? [];

		foreach ($translatedUnits as $unitId => $text) {
			if (!str_starts_with($unitId, 'prop:')) {
				$warnings[] = sprintf('Skipped unsupported unit "%s".', $unitId);
				continue;
			}
			$propName = substr($unitId, 5);
			if (in_array($propName, self::SKIP_PROPERTIES, true)) {
				$warnings[] = sprintf('Skipped protected property "%s".', $propName);
				continue;
			}

			// Allowlist strictly to properties that already hold a LocalizedValue.
			$existing = $object->getProperties()->get($propName)?->getValue();
			if (!LocalizedValue::isLocalizedArray($existing)) {
				$warnings[] = sprintf('Skipped non-localized or unknown property "%s".', $propName);
				continue;
			}

			$hasHtml = str_contains($text, '<');
			$cleanText = $hasHtml ? $this->richTextSanitizer->sanitize($text) : $text;

			if ($publish) {
				$translations = [];
				if (is_array($existing['translations'] ?? null)) {
					foreach ($existing['translations'] as $loc => $val) {
						if (is_string($loc) && is_string($val)) {
							$translations[$loc] = $val;
						}
					}
				}
				$translations[$targetLocale] = $cleanText;
				$object->setProperty($propName, LocalizedValue::fromTranslations($translations));
				unset($localeDraft[$propName]);
			} else {
				// Draft-only: never mutate live LocalizedValue properties.
				$localeDraft[$propName] = $cleanText;
			}
			++$applied;
		}

		if ([] === $localeDraft) {
			unset($allDrafts[$targetLocale]);
		} else {
			$allDrafts[$targetLocale] = $localeDraft;
		}
		$object->setProperty(self::DRAFT_PROPERTIES_KEY, $allDrafts);

		$this->entityManager->persist($object);
		$this->entityManager->flush();

		return new ApplyTranslationResult(
			ok: true,
			appliedUnits: $applied,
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
}
