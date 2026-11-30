<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Provides typed container service lookup for KernelTestCase / WebTestCase subclasses.
 */
trait ContainerServiceTrait
{
	/**
	 * @template T of object
	 *
	 * @param class-string<T> $id
	 *
	 * @return T
	 */
	protected static function getService(string $id): object
	{
		$service = static::getContainer()->get($id);
		Assert::assertInstanceOf($id, $service);

		return $service;
	}
}
