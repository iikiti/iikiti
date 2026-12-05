<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Authentication\MfaPreferenceResolver;
use iikiti\CMS\Authentication\Token\AuthenticationToken;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\MfaWebauthn\MfaWebauthnBundle;
use iikiti\Extension\MfaWebauthn\Repository\WebauthnCredentialRepository;
use iikiti\Extension\MfaWebauthn\Service\WebauthnService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[AsController]
final readonly class WebauthnAuthController
{
	public function __construct(
		private Security $security,
		private WebauthnService $webauthn,
		private WebauthnCredentialRepository $credentials,
		private EntityManagerInterface $entityManager,
		private SudoModeGuard $sudoMode,
		private MfaPreferenceResolver $mfaPreferences,
		private CsrfTokenManagerInterface $csrfTokens,
		private ?PluginActivationChecker $activationChecker = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('/api/auth/webauthn/login/options', name: 'api_auth_webauthn_login_options', methods: ['POST'], firewall: 'main')]
	public function loginOptions(Request $request): JsonResponse
	{
		$this->assertPluginActive();
		$payload = $this->decodeJson($request);
		$this->assertCsrf($request, $payload, 'webauthn_login');

		return new JsonResponse(
			$this->webauthn->createAssertionOptions(null, $request, true),
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}

	#[Route('/api/auth/webauthn/login/verify', name: 'api_auth_webauthn_login_verify', methods: ['POST'], firewall: 'main')]
	public function loginVerifyFallback(): Response
	{
		$this->assertPluginActive();
		throw new UnauthorizedHttpException('WebAuthn', 'The WebAuthn passkey authenticator did not run.');
	}

	#[Route('/api/auth/webauthn/mfa/options', name: 'api_auth_webauthn_mfa_options', methods: ['POST'], firewall: 'main')]
	public function mfaOptions(Request $request): JsonResponse
	{
		$this->assertPluginActive();
		$token = $this->security->getToken();
		$user = $token instanceof AuthenticationToken && !$token->isAuthenticated() ? $token->getUser() : null;
		if (!$user instanceof User) {
			return new JsonResponse(['error' => 'No pending MFA challenge.'], Response::HTTP_UNAUTHORIZED);
		}
		$this->assertCsrf($request, $this->decodeJson($request), 'webauthn_mfa');

		return new JsonResponse(
			$this->webauthn->createAssertionOptions($user, $request, false),
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}

	#[Route('/api/auth/webauthn/credentials', name: 'api_auth_webauthn_credentials_list', methods: ['GET'], firewall: 'main')]
	public function listCredentials(): JsonResponse
	{
		$this->assertPluginActive();
		$user = $this->requireAuthenticatedUser();
		$userId = $user->getId();
		if (null === $userId) {
			return new JsonResponse(['credentials' => []]);
		}

		return new JsonResponse([
			'credentials' => array_map(
				static fn ($cred): array => $cred->toSummaryArray(),
				$this->credentials->findActiveByUserId((int) $userId),
			),
			'csrfToken' => $this->csrfTokens->getToken('webauthn_manage')->getValue(),
		], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
	}

	#[Route('/api/auth/webauthn/register/options', name: 'api_auth_webauthn_register_options', methods: ['POST'], firewall: 'main')]
	public function registerOptions(Request $request): JsonResponse
	{
		$this->assertPluginActive();
		$user = $this->requireAuthenticatedUser();
		$this->assertCsrf($request, $this->decodeJson($request), 'webauthn_manage');
		$this->sudoMode->requireRecentAuthentication();

		return new JsonResponse(
			$this->webauthn->createRegistrationOptions($user, $request),
			Response::HTTP_OK,
			['Cache-Control' => 'private, no-store'],
		);
	}

	#[Route('/api/auth/webauthn/register/verify', name: 'api_auth_webauthn_register_verify', methods: ['POST'], firewall: 'main')]
	public function registerVerify(Request $request): JsonResponse
	{
		$this->assertPluginActive();
		$user = $this->requireAuthenticatedUser();
		$payload = $this->decodeJson($request);
		$this->assertCsrf($request, $payload, 'webauthn_manage');
		$this->sudoMode->requireRecentAuthentication();

		$attestation = $payload['attestation'] ?? null;
		if (\is_array($attestation)) {
			$attestation = json_encode($attestation, JSON_THROW_ON_ERROR);
		}
		if (!\is_string($attestation) || '' === trim($attestation)) {
			return new JsonResponse(['error' => 'Missing WebAuthn attestation payload.'], Response::HTTP_BAD_REQUEST);
		}

		$label = \is_string($payload['label'] ?? null) ? $payload['label'] : 'Passkey';

		try {
			$credential = $this->webauthn->verifyRegistration($user, $attestation, $label, $request);
		} catch (\Throwable $exception) {
			return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		return new JsonResponse(
			['credential' => $credential->toSummaryArray()],
			Response::HTTP_CREATED,
			['Cache-Control' => 'private, no-store'],
		);
	}

	#[Route('/api/auth/webauthn/credentials/{id<\d+>}', name: 'api_auth_webauthn_credential_rename', methods: ['PATCH'], firewall: 'main')]
	public function renameCredential(int $id, Request $request): JsonResponse
	{
		$this->assertPluginActive();
		$user = $this->requireAuthenticatedUser();
		$payload = $this->decodeJson($request);
		$this->assertCsrf($request, $payload, 'webauthn_manage');

		$credential = $this->credentials->find($id);
		if (null === $credential || $credential->isRevoked() || $credential->getUserId() !== (int) $user->getId()) {
			return new JsonResponse(['error' => 'Passkey not found.'], Response::HTTP_NOT_FOUND);
		}

		$label = $payload['label'] ?? null;
		if (!\is_string($label) || '' === trim($label)) {
			return new JsonResponse(['error' => 'Label is required.'], Response::HTTP_BAD_REQUEST);
		}

		$credential->setLabel($label);
		$this->entityManager->flush();
		$this->auditRecorder?->record(
			'Renamed WebAuthn passkey',
			'webauthn_credential_renamed',
			'webauthn_credential',
			$credential->getId(),
			details: [
				'user_id' => $user->getId(),
				'label' => $credential->getLabel(),
			],
		);

		return new JsonResponse(['credential' => $credential->toSummaryArray()]);
	}

	#[Route('/api/auth/webauthn/credentials/{id<\d+>}', name: 'api_auth_webauthn_credential_delete', methods: ['DELETE'], firewall: 'main')]
	public function deleteCredential(int $id, Request $request): JsonResponse
	{
		$this->assertPluginActive();
		$user = $this->requireAuthenticatedUser();
		$this->assertCsrf($request, $this->decodeJson($request), 'webauthn_manage');
		$this->sudoMode->requireRecentAuthentication();

		$userId = (int) $user->getId();
		$credential = $this->credentials->find($id);
		if (null === $credential || $credential->isRevoked() || $credential->getUserId() !== $userId) {
			return new JsonResponse(['error' => 'Passkey not found.'], Response::HTTP_NOT_FOUND);
		}

		if ($this->credentials->countActiveByUserId($userId) <= 1) {
			$mfaConfig = $this->mfaPreferences->resolve($user);
			if ($mfaConfig->isEnabled() && $mfaConfig->hasMethod('webauthn')) {
				return new JsonResponse(
					['error' => 'Cannot remove your last passkey while WebAuthn is an enabled MFA method.'],
					Response::HTTP_CONFLICT,
				);
			}
		}

		$credential->revoke();
		$this->entityManager->flush();
		$this->auditRecorder?->record(
			'Revoked WebAuthn passkey',
			'webauthn_credential_revoked',
			'webauthn_credential',
			$credential->getId(),
			details: [
				'user_id' => $userId,
				'revoked_by' => 'self',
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

	/**
	 * @param array<string, mixed> $payload
	 */
	private function assertCsrf(Request $request, array $payload, string $tokenId): void
	{
		$csrf = $payload['_csrf_token'] ?? $request->headers->get('X-CSRF-Token');
		if (!\is_string($csrf) || !$this->csrfTokens->isTokenValid(new CsrfToken($tokenId, $csrf))) {
			throw new AccessDeniedHttpException('Invalid CSRF token.');
		}
	}

	private function requireAuthenticatedUser(): User
	{
		$token = $this->security->getToken();
		if ($token instanceof AuthenticationToken && !$token->isAuthenticated()) {
			throw new UnauthorizedHttpException('Session', 'Complete MFA before managing passkeys.');
		}
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			throw new UnauthorizedHttpException('Session', 'Authentication required.');
		}

		return $user;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodeJson(Request $request): array
	{
		$content = $request->getContent();
		if ('' === trim($content)) {
			return [];
		}
		try {
			$decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

			return \is_array($decoded) ? $decoded : [];
		} catch (\JsonException) {
			return [];
		}
	}
}
