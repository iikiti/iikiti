<?php

declare(strict_types=1);

namespace iikiti\CMS\Cache\Edge\Attribute;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Registers a CdnPurgerInterface implementation under a unique provider key.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AsCdnPurger extends AutoconfigureTag
{
	public function __construct(string $name)
	{
		parent::__construct('iikiti.cdn_purger', ['name' => $name]);
	}
}
