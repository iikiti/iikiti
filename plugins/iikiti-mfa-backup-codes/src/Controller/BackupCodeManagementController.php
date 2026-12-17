<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaBackupCodes\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Authentication\MfaUserConfiguration;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\MfaBackupCodes\Service\BackupCodeGenerator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Self-service MFA Backup Codes status and regeneration endpoints.
 */
#[AsController]
#[Route('/api/auth/mfa/backup-codes', firewall: 'main')]
final class BackupCodeManagementController
{
	private const PLUGIN_SLUG = 'iikiti-mfa-backup-codes';
	private const CSRF_ID = 'mfa_manage';

	public function __construct(
		private readonly Security $security,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly SudoModeGuard $sudoModeGuard,
		private readonly CsrfTokenManagerInterface $csrfTokens,
		private readonly PluginActivationChecker $activationChecker,
		private readonly BackupCodeGenerator $generator,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.mfa_manage')]
		private readonly RateLimiterFactory $mfaManageLimiter,
	) {
	}

	#[Route('/status', name: 'api_auth_mfa_backup_codes_status', methods: ['GET'], firewall: 'main')]
	public function status(): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'Backup codes MFA is not enabled.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->requireAuthenticatedUser();
		if (null === $user) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		$prefs = $user->getMultifactorPreferences() ?? [];
		$hashes = is_array($prefs[MfaUserConfiguration::KEY_BACKUP_CODES] ?? null) ? $prefs[MfaUserConfiguration::KEY_BACKUP_CODES] : [];

		return $this->jsonResponse([
			'remainingCount' => count($hashes),
			'csrfToken' => $this->csrfTokens->getToken(self::CSRF_ID)->getValue(),
		]);
	}

	#[Route('/regenerate', name: 'api_auth_mfa_backup_codes_regenerate', methods: ['POST'], firewall: 'main')]
	public function regenerate(Request $request): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'Backup codes MFA is not enabled.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->requireAuthenticatedUser();
		if (null === $user) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		$limiterKey = 'mfa_backup_codes_'.($user->getId() ?? ($request->getClientIp() ?? 'unknown'));
		if (!$this->mfaManageLimiter->create($limiterKey)->consume(1)->isAccepted()) {
			return $this->jsonResponse(['error' => 'Too many MFA requests. Please try again shortly.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$token = $request->headers->get('X-CSRF-Token');
		if (!is_string($token) || '' === $token) {
			$payload = json_decode($request->getContent(), true);
			$token = is_array($payload) && is_string($payload['_csrf_token'] ?? null) ? $payload['_csrf_token'] : '';
		}
		if ('' === $token || !$this->csrfTokens->isTokenValid(new CsrfToken(self::CSRF_ID, $token))) {
			return $this->jsonResponse(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
		}

		$this->sudoModeGuard->requireRecentAuthentication();

		$prefs = $user->getMultifactorPreferences() ?? [];
		if (($prefs[MfaUserConfiguration::KEY_ENABLED] ?? false) !== true) {
			return $this->jsonResponse(['error' => 'Enable a primary MFA method before generating backup codes.'], Response::HTTP_CONFLICT);
		}

		$generated = $this->generator->generate();
		$methods = is_array($prefs[MfaUserConfiguration::KEY_METHODS] ?? null) ? $prefs[MfaUserConfiguration::KEY_METHODS] : [];
		if (!in_array(MfaUserConfiguration::METHOD_BACKUP_CODE, $methods, true)) {
			$methods[] = MfaUserConfiguration::METHOD_BACKUP_CODE;
			$prefs[MfaUserConfiguration::KEY_METHODS] = array_values($methods);
		}
		$prefs[MfaUserConfiguration::KEY_BACKUP_CODES] = $generated['hashes'];

		$user->setMultifactorPreferences($prefs);
		$this->entityManager->flush();

		$this->auditRecorder->record('User regenerated MFA backup codes', 'mfa_backup_codes_generated', 'user', $user->getId());

		return $this->jsonResponse([
			'codes' => $generated['codes'],
			'remainingCount' => count($generated['codes']),
		]);
	}

	private function requireAuthenticatedUser(): ?User
	{
		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return null;
		}

		return $user;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function jsonResponse(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, [
			'Cache-Control' => 'private, no-store',
			'X-Content-Type-Options' => 'nosniff',
		]);
	}
}
