<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Config;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\Codec\AbstractDbObjectConfigCodec;
use iikiti\CMS\Transfer\Config\ConfigScope;

/**
 * Release Bundle codec (`isGitOpsEligible() === false`). Releases promoted
 * across environments always land as drafts so target-side workflow still applies.
 */
final class ContentReleaseConfigCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'content_release';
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
		return ContentRelease::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		assert($object instanceof ContentRelease);

		return $object->getReleaseSlug() ?? ($object->getUuid() ?? '');
	}

	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		assert($item instanceof ContentRelease);

		return [
			'description' => $item->getDescription(),
			'name' => $item->getName(),
			'properties' => $sanitizedProperties,
			'releaseSlug' => $item->getReleaseSlug(),
			'status' => 'draft', // Always promote as draft; never auto-publish.
			'tags' => $item->getTags(),
		];
	}

	protected function hydrateObject(DbObject $object, array $payload, ApplyContext $context): void
	{
		assert($object instanceof ContentRelease);
		if (isset($payload['releaseSlug']) && is_string($payload['releaseSlug'])) {
			$object->setReleaseSlug($payload['releaseSlug']);
		}
		if (isset($payload['name']) && is_string($payload['name'])) {
			$object->setName($payload['name']);
		}
		if (isset($payload['description']) && is_string($payload['description'])) {
			$object->setDescription($payload['description']);
		}
		if (isset($payload['tags']) && is_array($payload['tags'])) {
			$object->setTags(array_values(array_filter($payload['tags'], 'is_string')));
		}
		$object->setReleaseStatus('draft');
	}
}
