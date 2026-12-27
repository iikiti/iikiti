<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Config;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\Codec\AbstractDbObjectConfigCodec;
use iikiti\CMS\Transfer\Config\ConfigScope;

/**
 * Opt-in content sync codec for CustomContentEntry (`isGitOpsEligible() === false`).
 */
final class CustomContentEntrySyncCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'custom_content_entry';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::SITE;
	}

	public function isGitOpsEligible(): bool
	{
		return false;
	}

	protected function getEntityClass(): string
	{
		return CustomContentEntry::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		assert($object instanceof CustomContentEntry);
		$slug = $object->getSlug();

		return is_string($slug) && '' !== trim($slug) ? trim($slug) : ($object->getUuid() ?? '');
	}

	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		assert($item instanceof CustomContentEntry);

		return [
			'contentTypeSlug' => $item->getContentTypeSlug(),
			'isPublished' => $item->isPublished(),
			'path' => $item->getPath(),
			'properties' => $sanitizedProperties,
			'slug' => $item->getSlug(),
			'title' => $item->getTitle(),
		];
	}

	protected function hydrateObject(DbObject $object, array $payload, ApplyContext $context): void
	{
		assert($object instanceof CustomContentEntry);
		if (isset($payload['contentTypeSlug']) && is_string($payload['contentTypeSlug'])) {
			$object->setContentTypeSlug($payload['contentTypeSlug']);
		}
		if (isset($payload['slug']) && is_string($payload['slug'])) {
			$object->setSlug($payload['slug']);
		}
		if (array_key_exists('path', $payload)) {
			$object->setPath(is_string($payload['path']) ? $payload['path'] : null);
		}
		if (isset($payload['title']) && is_string($payload['title'])) {
			$object->setTitle($payload['title']);
		}
		$object->setIsPublished($context->publishOnSync && (bool) ($payload['isPublished'] ?? false));
	}
}
