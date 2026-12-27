<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config\Codec;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Shell;
use iikiti\CMS\Transfer\Config\ConfigScope;

final class ShellConfigCodec extends AbstractDbObjectConfigCodec
{
	public function getType(): string
	{
		return 'shell';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::SITE;
	}

	protected function getEntityClass(): string
	{
		return Shell::class;
	}

	protected function extractDisplayKey(DbObject $object): string
	{
		assert($object instanceof Shell);
		$name = $object->getName();

		return '' !== trim($name) ? trim($name) : ($object->getUuid() ?? '');
	}
}
