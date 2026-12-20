<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable\Provider;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Service\LocaleResolver;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\DynamicVariable\ContextAwareDynamicVariableProviderInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableContext;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableDefinition;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolutionResult;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Provides schema-bound, access-guarded `{{entry.*}}` dynamic variables for
 * both the current `CustomContentEntry` (`entry.title`, `entry.field.<key>`)
 * and cross-object lookups (`entry.<contentTypeSlug>.<entrySlug>.<fieldKey>`).
 */
final class CustomContentEntryDynamicVariableProvider implements ContextAwareDynamicVariableProviderInterface, ResetInterface
{
	/** @var array<string, array<string, true>> */
	private array $schemasBySiteAndType = [];

	public function __construct(
		private readonly CustomContentEntryRepository $entries,
		private readonly ContentTypeDefinitionRepository $contentTypes,
		private readonly ContentObjectAccessGuard $accessGuard,
		private readonly LocaleResolver $localeResolver,
		private readonly ?CacheTag $cacheTag = null,
	) {
	}

	public function reset(): void
	{
		$this->schemasBySiteAndType = [];
	}

	public function getNamespace(): string
	{
		return 'entry';
	}

	public function definitionsForSite(?Site $site): array
	{
		return [
			new DynamicVariableDefinition('entry', 'title', 'Entry Title', 'Content Entry', 'Title of the current custom content entry', ['plain']),
			new DynamicVariableDefinition('entry', 'slug', 'Entry Slug', 'Content Entry', 'Slug of the current custom content entry', ['plain']),
			new DynamicVariableDefinition('entry', 'path', 'Entry Path', 'Content Entry', 'Public path of the current custom content entry', ['plain']),
			new DynamicVariableDefinition('entry', 'published_at', 'Entry Published Date', 'Content Entry', 'Published date (YYYY-MM-DD) of the current entry', ['plain']),
		];
	}

	public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult
	{
		return $this->resolveBatchWithContext($requests, new DynamicVariableContext(site: $site));
	}

	public function resolveBatchWithContext(array $requests, DynamicVariableContext $context): DynamicVariableResolutionResult
	{
		if ([] === $requests) {
			return new DynamicVariableResolutionResult();
		}

		$site = $context->site;
		$siteId = null !== $site && null !== $site->getId() ? (int) $site->getId() : 0;
		$currentEntry = $context->item instanceof CustomContentEntry ?
			$context->item :
			($context->object instanceof CustomContentEntry ? $context->object : null);

		// Classify requests: current entry vs cross-object lookups.
		$crossTypeSlugs = [];
		$parsedRequests = [];
		foreach ($requests as $req) {
			$key = $req['key'];
			if (in_array($key, ['title', 'slug', 'path', 'published_at'], true)) {
				$parsedRequests[] = ['req' => $req, 'kind' => 'current_meta', 'field' => $key];
				continue;
			}
			if (str_starts_with($key, 'field.')) {
				$fieldKey = substr($key, 6);
				if ('' !== $fieldKey) {
					$parsedRequests[] = ['req' => $req, 'kind' => 'current_field', 'field' => $fieldKey];
				}
				continue;
			}
			$parts = explode('.', $key, 3);
			if (3 === count($parts) && '' !== $parts[0] && '' !== $parts[1] && '' !== $parts[2]) {
				[$typeSlug, $entrySlug, $fieldKey] = $parts;
				$crossTypeSlugs[$typeSlug][] = strtolower($entrySlug);
				$parsedRequests[] = [
					'req' => $req,
					'kind' => 'cross',
					'typeSlug' => $typeSlug,
					'entrySlug' => $entrySlug,
					'field' => $fieldKey,
				];
			}
		}

		// Fail closed on missing/global siteId for cross-object lookups.
		$entriesByTypeAndSlug = [];
		if ($siteId > 0 && [] !== $crossTypeSlugs) {
			foreach ($crossTypeSlugs as $typeSlug => $requestedSlugs) {
				$loaded = $this->entries->findByContentTypeAndSlugs($typeSlug, $requestedSlugs, $siteId);
				foreach ($loaded as $candidate) {
					$slug = $candidate->getSlug();
					if (is_string($slug) && '' !== $slug) {
						$entriesByTypeAndSlug[$typeSlug][strtolower($slug)] = $candidate;
					}
				}
			}
		}

		$ensureSchema = function (string $typeSlug) use ($siteId): array {
			$cacheKey = $siteId.':'.$typeSlug;
			if (array_key_exists($cacheKey, $this->schemasBySiteAndType)) {
				return $this->schemasBySiteAndType[$cacheKey];
			}
			$def = $siteId > 0 ?
				$this->contentTypes->findOneBy(['slug' => $typeSlug, 'site' => $siteId]) :
				null;
			// Fallback to global ContentTypeDefinition (site_id = 0).
			if (!$def instanceof ContentTypeDefinition) {
				$def = $this->contentTypes->findOneBy(['slug' => $typeSlug, 'site' => 0]);
			}
			$allowed = [];
			if ($def instanceof ContentTypeDefinition) {
				foreach ($def->getFieldSchema() as $fieldDef) {
					$name = $fieldDef['key'] ?? $fieldDef['name'] ?? null;
					if (!is_string($name)) {
						continue;
					}
					$trimmed = trim($name);
					if ('' === $trimmed || str_starts_with($trimmed, '_')) {
						continue;
					}
					if (true === ($fieldDef['sensitive'] ?? false) || true === ($fieldDef['private'] ?? false)) {
						continue;
					}
					$allowed[$trimmed] = true;
				}
			}
			$this->schemasBySiteAndType[$cacheKey] = $allowed;

			return $allowed;
		};

		$localeTag = null;
		if (null !== $context->locale && '' !== trim($context->locale)) {
			try {
				$localeTag = LocaleTag::tryFromString(str_replace('_', '-', trim($context->locale)));
			} catch (\InvalidArgumentException) {
				$localeTag = null;
			}
		}
		$siteLocaleTag = $site?->getDefaultLocale();

		$values = [];
		$cacheTags = [];
		$cacheable = true;
		$uncacheableReason = null;

		foreach ($parsedRequests as $item) {
			$req = $item['req'];
			$kind = $item['kind'];

			if ('current_meta' === $kind || 'current_field' === $kind) {
				$entry = $currentEntry;
			} else {
				if ($siteId < 1 || !isset($item['typeSlug'], $item['entrySlug'])) {
					continue;
				}
				$entry = $entriesByTypeAndSlug[$item['typeSlug']][strtolower($item['entrySlug'])] ?? null;
			}

			if (!$entry instanceof CustomContentEntry) {
				continue;
			}

			// Authorization & publish-window gate.
			$isPubliclyLive = $this->accessGuard->isPubliclyLive($entry, $context->now);
			if ($context->deliveryMode) {
				if (!$isPubliclyLive) {
					continue;
				}
			} else {
				if (!$this->accessGuard->canView($context->user, $entry, $site, $context->now)) {
					continue;
				}
				if (!$isPubliclyLive) {
					$cacheable = false;
					$uncacheableReason = 'dynamic_var_restricted_entry';
				}
			}

			$field = $item['field'];
			if ('current_meta' === $kind) {
				$val = match ($field) {
					'title' => $entry->getTitle(),
					'slug' => $entry->getSlug() ?? '',
					'path' => $entry->getPath() ?? '',
					'published_at' => $entry->getPublishAt()?->format('Y-m-d') ?? '',
					default => null,
				};
			} else {
				$val = match ($field) {
					'title' => $entry->getTitle(),
					'slug' => $entry->getSlug() ?? '',
					'path' => $entry->getPath() ?? '',
					'published_at' => $entry->getPublishAt()?->format('Y-m-d') ?? '',
					default => $this->readSchemaField($entry, $field, $ensureSchema($entry->getContentTypeSlug()), $localeTag, $siteLocaleTag),
				};
			}

			if (null !== $val) {
				$values[$req['token']] = $val;
				$entryId = null !== $entry->getId() ? (int) $entry->getId() : 0;
				if ($entryId > 0) {
					$tag = null !== $this->cacheTag ?
						$this->cacheTag->object($entryId) :
						'obj_'.$entryId;
					$cacheTags[$tag] = true;
				}
			}
		}

		return new DynamicVariableResolutionResult(
			values: $values,
			htmlTokens: [],
			cacheTags: array_keys($cacheTags),
			cacheable: $cacheable,
			uncacheableReason: $uncacheableReason,
		);
	}

	/**
	 * @param array<string, true> $allowedFields
	 */
	private function readSchemaField(
		CustomContentEntry $entry,
		string $fieldKey,
		array $allowedFields,
		?LocaleTag $localeTag,
		?LocaleTag $siteLocaleTag,
	): ?string {
		if (!isset($allowedFields[$fieldKey])) {
			return null;
		}
		$prop = null;
		foreach ($entry->getProperties() as $candidate) {
			if ($candidate->getName() === $fieldKey) {
				$prop = $candidate;
				break;
			}
		}
		if (null === $prop || $prop->isSecret()) {
			return null;
		}
		$resolved = $prop->getValueForLocale(
			$this->localeResolver,
			userPreference: $localeTag,
			objectLocale: null,
			siteLocale: $siteLocaleTag,
		);
		if (is_scalar($resolved)) {
			return (string) $resolved;
		}

		return null;
	}
}
