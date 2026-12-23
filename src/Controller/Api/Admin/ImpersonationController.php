<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\Impersonation\ImpersonationContext;
use iikiti\CMS\Security\Impersonation\ImpersonationManager;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[Route('/api/admin/security/impersonation')]
final readonly class ImpersonationController
{
	public function __construct(
		private ImpersonationManager $impersonationManager,
		private UserRepository $userRepository,
		private SudoModeGuard $sudoModeGuard,
		private Security $security,
	) {
	}

	#[Route('/status', name: 'api_admin_impersonation_status', methods: ['GET'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function status(Request $request): JsonResponse
	{
		$context = $request->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE);
		if ($context instanceof ImpersonationContext) {
			return new JsonResponse($context->toArray(), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
		}

		return new JsonResponse(['active' => false], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
	}

	#[Route('/start', name: 'api_admin_impersonation_start', methods: ['POST'])]
	#[IsGranted('ROLE_SUPER_ADMIN')]
	public function start(Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();

		$actor = $this->security->getUser();
		if (!$actor instanceof User) {
			throw new AccessDeniedHttpException('Authenticated user required.');
		}

		$existing = $request->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE);
		$existingContext = $existing instanceof ImpersonationContext ? $existing : null;

		$decoded = json_decode($request->getContent(), true);
		if (!\is_array($decoded)) {
			throw new BadRequestHttpException('Invalid JSON request body.');
		}

		$targetUserId = (int) ($decoded['targetUserId'] ?? 0);
		if ($targetUserId <= 0) {
			throw new BadRequestHttpException('A valid targetUserId is required.');
		}
		$target = $this->userRepository->find($targetUserId);
		if (!$target instanceof User) {
			throw new NotFoundHttpException(sprintf('User #%d not found.', $targetUserId));
		}

		$reason = (string) ($decoded['reason'] ?? '');
		$ttlSeconds = (int) ($decoded['ttlSeconds'] ?? ImpersonationManager::DEFAULT_TTL_SECONDS);
		$siteId = max(0, (int) ($decoded['siteId'] ?? 0));

		try {
			$result = $this->impersonationManager->start(
				actor: $actor,
				target: $target,
				reason: $reason,
				ttlSeconds: $ttlSeconds,
				siteId: $siteId,
				ipAddress: $request->getClientIp(),
				userAgent: $request->headers->get('User-Agent'),
				existingImpersonation: $existingContext,
			);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		} catch (\DomainException $e) {
			if (409 === $e->getCode()) {
				throw new ConflictHttpException($e->getMessage(), $e);
			}
			throw new AccessDeniedHttpException($e->getMessage(), $e);
		}

		return new JsonResponse(
			[
				'impersonation' => $result['context']->toArray(),
				'apiToken' => $result['apiToken'],
				'activationToken' => $result['activationToken'],
			],
			Response::HTTP_CREATED,
			['Cache-Control' => 'private, no-store'],
		);
	}

	#[Route('/exit', name: 'api_admin_impersonation_exit', methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_FULLY')]
	public function exit(Request $request): JsonResponse
	{
		$context = $request->attributes->get(ImpersonationManager::REQUEST_ATTRIBUTE);
		if (!$context instanceof ImpersonationContext) {
			return new JsonResponse(['ended' => false, 'message' => 'No active impersonation session.'], Response::HTTP_OK);
		}

		$ended = $this->impersonationManager->endSession($context->sessionId, 'manual_exit');

		return new JsonResponse(
			['ended' => $ended, 'sessionId' => $context->sessionId],
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}

	#[Route('/sessions', name: 'api_admin_impersonation_sessions', methods: ['GET'])]
	#[IsGranted('ROLE_SUPER_ADMIN')]
	public function sessions(Request $request): JsonResponse
	{
		$actor = $this->security->getUser();
		if (!$actor instanceof User) {
			throw new AccessDeniedHttpException('Authenticated user required.');
		}
		try {
			$this->impersonationManager->assertGlobalSuperAdmin($actor);
		} catch (\DomainException $e) {
			throw new AccessDeniedHttpException($e->getMessage(), $e);
		}

		$limit = max(1, min(200, (int) $request->query->get('limit', '50')));

		return new JsonResponse(
			['items' => $this->impersonationManager->listSessions($limit)],
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}

	#[Route('/sessions/{id}/revoke', name: 'api_admin_impersonation_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
	#[IsGranted('ROLE_SUPER_ADMIN')]
	public function revoke(int $id): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();

		$actor = $this->security->getUser();
		if (!$actor instanceof User) {
			throw new AccessDeniedHttpException('Authenticated user required.');
		}
		try {
			$this->impersonationManager->assertGlobalSuperAdmin($actor);
		} catch (\DomainException $e) {
			throw new AccessDeniedHttpException($e->getMessage(), $e);
		}

		$revoked = $this->impersonationManager->endSession($id, 'revoked', $actor);
		if (!$revoked) {
			throw new NotFoundHttpException(sprintf('Active impersonation session #%d not found.', $id));
		}

		return new JsonResponse(
			['revoked' => true, 'sessionId' => $id],
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}
}
