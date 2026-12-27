<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config\Codec;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\ConfigScope;

final class ReusableBlockConfigCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'reusable_block';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::GLOBAL;
	}

	protected function getEntityClass(): string
	{
		return ReusableBlock::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		assert($object instanceof ReusableBlock);

		return $object->getSlug() ?? ($object->getUuid() ?? '');
	}

	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		assert($item instanceof ReusableBlock);

		return [
			'blocks' => $item->getBlocks(),
			'category' => $item->getCategory(),
			'description' => $item->getDescription(),
			'kind' => $item->getKind(),
			'properties' => $sanitizedProperties,
			'rootType' => $item->getRootType(),
			'settings' => $item->getSettings(),
			'slug' => $item->getSlug(),
			'title' => $item->getTitle(),
		];
	}

	protected function hydrateObject(DbObject $object, array $payload, ApplyContext $context): void
	{
		assert($object instanceof ReusableBlock);
		if (isset($payload['slug']) && is_string($payload['slug'])) {
			$object->setSlug($payload['slug']);
		}
		if (isset($payload['kind']) && is_string($payload['kind'])) {
			$object->setKind($payload['kind']);
		}
		if (array_key_exists('category', $payload)) {
			$object->setCategory(is_string($payload['category']) ? $payload['category'] : null);
		}
		if (array_key_exists('rootType', $payload)) {
			$object->setRootType(is_string($payload['rootType']) ? $payload['rootType'] : null);
		}
		if (isset($payload['title']) && is_string($payload['title'])) {
			$object->setTitle($payload['title']);
		}
		if (array_key_exists('blocks', $payload) && is_array($payload['blocks'])) {
			/** @var array<string, list<array<string, mixed>>> $blocks */
			$blocks = $payload['blocks'];
			$object->setBlocks($blocks);
		}
		if (isset($payload['settings']) && is_array($payload['settings'])) {
			$object->setSettings($payload['settings']);
		}
	}
}
