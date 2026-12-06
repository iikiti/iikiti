<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use iikiti\CMS\Event\Subscriber\PartitionedSessionCookieSubscriber;
use iikiti\CMS\Security\Firewall\Challenge\FirewallChallengeCookie;
use iikiti\CMS\Security\Firewall\Challenge\FirewallChallengeToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class PartitionedCookieTest extends TestCase
{
	public function testFirewallChallengeCookieSetsPartitionedOnlyOnHttps(): void
	{
		$cookieFactory = new FirewallChallengeCookie(new FirewallChallengeToken('test-secret-key-at-least-32-bytes-long'));

		$httpsCookie = $cookieFactory->issue(Request::create('https://example.com/'));
		self::assertTrue($httpsCookie->isSecure());
		self::assertTrue($httpsCookie->isPartitioned());

		$httpCookie = $cookieFactory->issue(Request::create('http://localhost/'));
		self::assertFalse($httpCookie->isSecure());
		self::assertFalse($httpCookie->isPartitioned());
	}

	public function testPartitionedSessionCookieSubscriberGatesOnHttpsAndConfig(): void
	{
		$original = ini_get('session.cookie_partitioned');
		$kernel = self::createStub(HttpKernelInterface::class);

		try {
			$enabled = new PartitionedSessionCookieSubscriber(true);
			$enabled->onKernelRequest(new RequestEvent($kernel, Request::create('https://example.com/'), HttpKernelInterface::MAIN_REQUEST));
			self::assertSame('1', ini_get('session.cookie_partitioned'));

			$enabled->onKernelRequest(new RequestEvent($kernel, Request::create('http://localhost/'), HttpKernelInterface::MAIN_REQUEST));
			self::assertSame('0', ini_get('session.cookie_partitioned'));

			$disabled = new PartitionedSessionCookieSubscriber(false);
			$disabled->onKernelRequest(new RequestEvent($kernel, Request::create('https://example.com/'), HttpKernelInterface::MAIN_REQUEST));
			self::assertSame('0', ini_get('session.cookie_partitioned'));
		} finally {
			if (false !== $original) {
				@ini_set('session.cookie_partitioned', $original);
			}
		}
	}
}
