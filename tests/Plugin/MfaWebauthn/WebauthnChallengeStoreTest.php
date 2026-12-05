<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\MfaWebauthn;

use iikiti\Extension\MfaWebauthn\Service\WebauthnChallengeStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class WebauthnChallengeStoreTest extends TestCase
{
	public function testPersistsUserHandleAndConsumesAtomically(): void
	{
		$session = new Session(new MockArraySessionStorage());
		$request = Request::create('https://intranet.example.com/');
		$request->setSession($session);
		$stack = new RequestStack();
		$stack->push($request);

		$store = new WebauthnChallengeStore($stack);
		$challenge = $store->issue(WebauthnChallengeStore::PURPOSE_REGISTER, 'intranet.example.com', 42, 'handle-abc-123');

		$consumed = $store->consume(WebauthnChallengeStore::PURPOSE_REGISTER, 'intranet.example.com', 42);
		self::assertNotNull($consumed);
		self::assertSame($challenge, $consumed['challenge']);
		self::assertSame('handle-abc-123', $consumed['userHandle']);

		// Second consume must fail (single-use anti-replay).
		self::assertNull($store->consume(WebauthnChallengeStore::PURPOSE_REGISTER, 'intranet.example.com', 42));
	}

	public function testRejectsMismatchedRpIdOrUserId(): void
	{
		$session = new Session(new MockArraySessionStorage());
		$request = Request::create('https://intranet.example.com/');
		$request->setSession($session);
		$stack = new RequestStack();
		$stack->push($request);

		$store = new WebauthnChallengeStore($stack);
		$store->issue(WebauthnChallengeStore::PURPOSE_MFA, 'intranet.example.com', 42);
		self::assertNull($store->consume(WebauthnChallengeStore::PURPOSE_MFA, 'evil.example.com', 42));

		$store->issue(WebauthnChallengeStore::PURPOSE_MFA, 'intranet.example.com', 42);
		self::assertNull($store->consume(WebauthnChallengeStore::PURPOSE_MFA, 'intranet.example.com', 99));
	}
}
