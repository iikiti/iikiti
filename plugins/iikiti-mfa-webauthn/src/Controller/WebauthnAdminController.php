<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\MfaWebauthn\MfaWebauthnBundle;
use iikiti\Extension\MfaWebauthn\Repository\WebauthnCredentialRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
final readonly class WebauthnAdminController
{
	public function __construct(
		private WebauthnCredentialRepository $credentials,
		private UserRepository $users,
		private EntityManagerInterface $entityManager,
		private SiteAccessPolicy $siteAccessPolicy,
		private SudoModeGuard $sudoMode,
		private Security $security,
		private ?PluginActivationChecker $activationChecker = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('/api/admin/webauthn/users/{userId<\d+>}/credentials', name: 'api_admin_webauthn_user_credentials', methods: ['GET'])]
	public function listUserCredentials(int $userId): JsonResponse
	{
		$this->assertPluginActive();
		$this->assertCanManageTargetUser($userId);

		return new JsonResponse([
			'credentials' => array_map(
				static fn ($cred): array => $cred->toSummaryArray(),
				$this->credentials->findActiveByUserId($userId),
			),
		]);
	}

	#[Route('/api/admin/webauthn/credentials/{id<\d+>}', name: 'api_admin_webauthn_credential_revoke', methods: ['DELETE'])]
	public function revokeCredential(int $id): JsonResponse
	{
		$this->assertPluginActive();
		$this->sudoMode->requireRecentAuthentication();

		$credential = $this->credentials->find($id);
		if (null === $credential || $credential->isRevoked()) {
			return new JsonResponse(['error' => 'Passkey not found.'], Response::HTTP_NOT_FOUND);
		}

		$this->assertCanManageTargetUser($credential->getUserId());

		$credential->revoke();
		$this->entityManager->flush();
		$this->auditRecorder?->record(
			'Revoked WebAuthn passkey as administrator',
			'webauthn_credential_revoked',
			'webauthn_credential',
			$credential->getId(),
			details: [
				'user_id' => $credential->getUserId(),
				'revoked_by' => 'admin',
			],
		);

		return new JsonResponse(null, Response::HTTP_NO_CONTENT);
	}

	private function assertPluginActive(): void
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActive(MfaWebauthnBundle::PLUGIN_SLUG)) {
			throw new NotFoundHttpException('WebAuthn plugin is not active.');
		}
	}

	private function assertCanManageTargetUser(int $targetUserId): void
	{
		$actor = $this->security->getUser();
		if (!$actor instanceof User) {
			throw new AccessDeniedHttpException('Authenticated administrator required.');
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return;
		}

		$target = $this->users->find($targetUserId);
		if (!$target instanceof User) {
			throw new NotFoundHttpException('User not found.');
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($target)) {
			throw new AccessDeniedHttpException('Only global administrators may manage passkeys of global administrators.');
		}

		$manageableSiteIds = $this->siteAccessPolicy->getManageableSiteIds($actor, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']);
		foreach ($manageableSiteIds as $siteId) {
			if ($target->registeredToSite($siteId)) {
				return;
			}
		}

		throw new AccessDeniedHttpException('You do not have permission to manage passkeys for this user.');
	}
}
