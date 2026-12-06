<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCatalog\Entity;

use iikiti\CMS\Plugin\DbObjectSubtypeProviderInterface;

final readonly class ProductDbObjectSubtypeProvider implements DbObjectSubtypeProviderInterface
{
	#[\Override]
	public function getDbObjectSubtypes(): array
	{
		return [
			'product' => Product::class,
		];
	}
}
