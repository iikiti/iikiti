<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security\Impersonation;

use iikiti\CMS\Security\Impersonation\ImpersonationContext;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
use iikiti\CMS\Security\Impersonation\ImpersonationReadOnlySubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ImpersonationReadOnlySubscriberTest extends TestCase
{
	public function testAllowsGetAndHeadDuringImpersonation(): void
	{
		$subscriber = new ImpersonationReadOnlySubscriber();
		foreach (['GET', 'HEAD'] as $method) {
			$request = Request::create('/api/admin/users', $method);
			$request->attributes->set(ImpersonationManager::REQUEST_ATTRIBUTE, $this->makeContext());
			$event = $this->makeEvent($request);
			$subscriber->onKernelRequest($event);
			self::assertNull($event->getResponse());
		}
	}

	public function testBlocksApiMutationsWith403Json(): void
	{
		$subscriber = new ImpersonationReadOnlySubscriber();
		foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
			$request = Request::create('/api/admin/roles/1', $method);
			$request->attributes->set(ImpersonationManager::REQUEST_ATTRIBUTE, $this->makeContext());
			$request->attributes->set('_route', 'api_admin_role_update');
			$event = $this->makeEvent($request);
			$subscriber->onKernelRequest($event);

			$response = $event->getResponse();
			self::assertNotNull($response);
			self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
			$data = json_decode((string) $response->getContent(), true);
			self::assertSame('impersonation_read_only', $data['code']);
		}
	}

	public function testAllowsAllowlistedExitAndTokenRoutes(): void
	{
		$subscriber = new ImpersonationReadOnlySubscriber();
		foreach (['api_admin_impersonation_exit', 'admin_impersonation_exit', 'api_auth_session_token', 'html_logout'] as $route) {
			$request = Request::create('/api/admin/security/impersonation/exit', 'POST');
			$request->attributes->set(ImpersonationManager::REQUEST_ATTRIBUTE, $this->makeContext());
			$request->attributes->set('_route', $route);
			$event = $this->makeEvent($request);
			$subscriber->onKernelRequest($event);
			self::assertNull($event->getResponse());
		}
	}

	public function testBlocksWebPostWithAccessDeniedException(): void
	{
		$subscriber = new ImpersonationReadOnlySubscriber();
		$request = Request::create('/admin/impersonation/activate', 'POST');
		$request->attributes->set(ImpersonationManager::REQUEST_ATTRIBUTE, $this->makeContext());
		$request->attributes->set('_route', 'admin_impersonation_activate');

		$this->expectException(AccessDeniedHttpException::class);
		$subscriber->onKernelRequest($this->makeEvent($request));
	}

	private function makeContext(): ImpersonationContext
	{
		return new ImpersonationContext(
			sessionId: 42,
			actorUserId: 1,
			actorUsername: 'superadmin',
			targetUserId: 2,
			targetUsername: 'editor',
			expiresAt: new \DateTimeImmutable('+15 minutes'),
			reason: 'Testing',
		);
	}

	private function makeEvent(Request $request): RequestEvent
	{
		$kernel = $this->createStub(HttpKernelInterface::class);

		return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
	}
}
