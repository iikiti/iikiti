<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security\Impersonation;

use iikiti\CMS\Security\Impersonation\ImpersonationContext;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
use iikiti\CMS\Security\Impersonation\ImpersonationResponseSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class ImpersonationResponseSubscriberTest extends TestCase
{
	public function testRegistersBannerBeforeAndHeadersAfterSecurityHeadersSubscriber(): void
	{
		$events = ImpersonationResponseSubscriber::getSubscribedEvents();
		self::assertSame([
			['onKernelResponseBanner', -5],
			['onKernelResponseHeaders', -15],
		], $events[KernelEvents::RESPONSE]);
	}

	public function testInjectsCspSafeBannerWithoutInlineStylesAndEscapesBackreferencesAndXss(): void
	{
		$csrf = $this->createStub(CsrfTokenManagerInterface::class);
		$csrf->method('getToken')->willReturn(new CsrfToken('impersonation_exit', 'tok_123'));
		$subscriber = new ImpersonationResponseSubscriber($csrf);

		$context = new ImpersonationContext(
			sessionId: 9,
			actorUserId: 1,
			actorUsername: 'superadmin',
			targetUserId: 2,
			targetUsername: '<script>x</script>$0$1',
			expiresAt: new \DateTimeImmutable('2026-12-23T12:00:00Z'),
			reason: 'Testing',
		);

		$request = Request::create('/intranet', 'GET');
		$request->attributes->set(ImpersonationManager::REQUEST_ATTRIBUTE, $context);
		$response = new Response('<html><body data-test="ok"><p>Hi</p></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
		$event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);

		$subscriber->onKernelResponseBanner($event);
		$subscriber->onKernelResponseHeaders($event);

		$html = (string) $response->getContent();
		self::assertStringContainsString('<style>#iikiti-impersonation-banner{', $html);
		self::assertStringNotContainsString('style="', $html);
		self::assertStringContainsString('role="region"', $html);
		self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;$0$1', $html);
		self::assertStringNotContainsString('<script>x</script>', $html);
		self::assertStringContainsString('value="tok_123"', $html);
		self::assertSame(1, substr_count($html, '<body data-test="ok">'));

		self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
		self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
		self::assertSame('no-store', $response->headers->get('CDN-Cache-Control'));
		self::assertSame('no-cache', $response->headers->get('Pragma'));
	}
}
