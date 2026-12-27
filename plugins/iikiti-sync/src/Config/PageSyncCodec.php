<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Config;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\Codec\AbstractDbObjectConfigCodec;
use iikiti\CMS\Transfer\Config\ConfigScope;

/**
 * Opt-in content sync codec for Pages (`isGitOpsEligible() === false`).
 * Respects `ApplyContext::$publishOnSync` (default `false` so targets land as draft).
 */
final class PageSyncCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'page';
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
		return Page::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		assert($object instanceof Page);
		$slug = $object->getSlug();

		return is_string($slug) && '' !== trim($slug) ? trim($slug) : ($object->getUuid() ?? '');
	}

	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		assert($item instanceof Page);

		return [
			'isPublished' => $item->isPublished(),
			'pagePath' => $item->getPagePath(),
			'parentId' => $item->getParentId(),
			'position' => $item->getPosition(),
			'properties' => $sanitizedProperties,
			'slug' => $item->getSlug(),
			'title' => $item->getTitle(),
		];
	}

	protected function hydrateObject(DbObject $object, array $payload, ApplyContext $context): void
	{
		assert($object instanceof Page);
		if (isset($payload['slug']) && is_string($payload['slug'])) {
			$object->setProperty('slug', $payload['slug']);
		}
		if (array_key_exists('pagePath', $payload)) {
			$object->setPagePath(is_string($payload['pagePath']) ? $payload['pagePath'] : null);
		}
		if (array_key_exists('parentId', $payload)) {
			$object->setParentId(is_int($payload['parentId']) ? $payload['parentId'] : null);
		}
		if (isset($payload['position']) && is_int($payload['position'])) {
			$object->setPosition($payload['position']);
		}
		$object->setIsPublished($context->publishOnSync && (bool) ($payload['isPublished'] ?? false));
	}
}
