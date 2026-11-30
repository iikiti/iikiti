<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use iikiti\CMS\Security\TargetPathStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class TargetPathStorageTest extends TestCase
{
	public function testStoresAndPullsInternalPath(): void
	{
		$storage = $this->createStorage();
		$storage->store('/admin?tab=users');

		self::assertSame('/admin?tab=users', $storage->pull());
		self::assertNull($storage->pull());
	}

	#[DataProvider('unsafePaths')]
	public function testRejectsUnsafePaths(string $path): void
	{
		$storage = $this->createStorage();
		$storage->store($path);

		self::assertNull($storage->pull());
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function unsafePaths(): array
	{
		return [
			'protocol-relative' => ['//evil.example.com'],
			'backslash' => ['/\evil.example.com'],
			'absolute' => ['https://evil.example.com'],
			'relative' => ['admin'],
			'empty' => [''],
		];
	}

	private function createStorage(): TargetPathStorage
	{
		$session = new Session(new MockArraySessionStorage());
		$requestStack = self::createStub(RequestStack::class);
		$requestStack->method('getSession')->willReturn($session);

		return new TargetPathStorage($requestStack);
	}
}
