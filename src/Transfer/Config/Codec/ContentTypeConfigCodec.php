<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config\Codec;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\ConfigScope;

final class ContentTypeConfigCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'content_type';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::GLOBAL;
	}

	protected function getEntityClass(): string
	{
		return ContentTypeDefinition::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		assert($object instanceof ContentTypeDefinition);

		return $object->getSlug();
	}

	protected function extractPayload(DbObject $item, array $sanitizedProperties): array
	{
		assert($item instanceof ContentTypeDefinition);

		return [
			'fieldSchema' => $item->getFieldSchema(),
			'label' => $item->getLabel(),
			'pluralLabel' => $item->getPluralLabel(),
			'properties' => $sanitizedProperties,
			'routePrefix' => $item->getRoutePrefix(),
			'schemaVersion' => $item->getSchemaVersion(),
			'slug' => $item->getSlug(),
		];
	}

	protected function hydrateObject(DbObject $object, array $payload, ApplyContext $context): void
	{
		assert($object instanceof ContentTypeDefinition);
		if (isset($payload['slug']) && is_string($payload['slug'])) {
			$object->setSlug($payload['slug']);
		}
		if (isset($payload['label']) && is_string($payload['label'])) {
			$object->setLabel($payload['label']);
		}
		if (isset($payload['pluralLabel']) && is_string($payload['pluralLabel'])) {
			$object->setPluralLabel($payload['pluralLabel']);
		}
		if (array_key_exists('routePrefix', $payload)) {
			$object->setRoutePrefix(is_string($payload['routePrefix']) ? $payload['routePrefix'] : null);
		}
		if (isset($payload['fieldSchema']) && is_array($payload['fieldSchema'])) {
			/** @var list<array<string, mixed>> $fields */
			$fields = array_values(array_filter($payload['fieldSchema'], 'is_array'));
			$object->setFieldSchema($fields);
		}
		if (isset($payload['schemaVersion']) && is_int($payload['schemaVersion'])) {
			$object->setSchemaVersion($payload['schemaVersion']);
		}
	}
}
