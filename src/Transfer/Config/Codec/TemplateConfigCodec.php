<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config\Codec;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Transfer\Config\ConfigScope;

final class TemplateConfigCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'template';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::SITE;
	}

	protected function getEntityClass(): string
	{
		return Template::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		$name = $object->getProperties()->get('name')?->getValue();

		return is_string($name) && '' !== trim($name) ? trim($name) : ($object->getUuid() ?? '');
	}
}
