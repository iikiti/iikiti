<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security;

use iikiti\CMS\Security\TargetPathStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class TargetPathStorageTest extends TestCase
{
	public function testAllowsValidInternalPaths(): void
	{
		$storage = $this->createStorage();
		$storage->store('/hr/handbook?section=2');

		self::assertSame('/hr/handbook?section=2', $storage->pull());
		self::assertNull($storage->pull());
	}

	public function testRejectsOpenRedirectsControlCharsAndAuthLoops(): void
	{
		$unsafe = [
			'https://evil.example/phish',
			'//evil.example/phish',
			'/\\evil.example',
			"/valid\r\nSet-Cookie: a=1",
			'/login',
			'/login?local=1',
			'/logout',
			'/api/auth/sso/okta/login',
		];

		foreach ($unsafe as $path) {
			$storage = $this->createStorage();
			$storage->store($path);
			self::assertNull($storage->pull(), sprintf('Expected unsafe path "%s" to be rejected.', $path));
		}
	}

	private function createStorage(): TargetPathStorage
	{
		$session = new Session(new MockArraySessionStorage());
		$request = new Request();
		$request->setSession($session);
		$stack = new RequestStack();
		$stack->push($request);

		return new TargetPathStorage($stack);
	}
}
