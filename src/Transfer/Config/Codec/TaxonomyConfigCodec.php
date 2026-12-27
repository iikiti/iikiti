<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config\Codec;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Taxonomy;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\ConfigScope;

final class TaxonomyConfigCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'taxonomy';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::GLOBAL;
	}

	protected function getEntityClass(): string
	{
		return Taxonomy::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		assert($object instanceof Taxonomy);

		return $object->getSlug() ?? ($object->getUuid() ?? '');
	}

	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		assert($item instanceof Taxonomy);

		return [
			'label' => $item->getLabel(),
			'objectTypes' => $item->getObjectTypes(),
			'properties' => $sanitizedProperties,
			'slug' => $item->getSlug(),
		];
	}

	protected function hydrateObject(DbObject $object, array $payload, ApplyContext $context): void
	{
		assert($object instanceof Taxonomy);
		if (isset($payload['slug']) && is_string($payload['slug'])) {
			$object->setSlug($payload['slug']);
		}
		if (isset($payload['label']) && is_string($payload['label'])) {
			$object->setLabel($payload['label']);
		}
		if (isset($payload['objectTypes']) && is_array($payload['objectTypes'])) {
			$object->setObjectTypes(array_values(array_filter($payload['objectTypes'], 'is_string')));
		}
	}
}
