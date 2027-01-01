<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaEmail\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Authentication\MfaPreferenceResolver;
use iikiti\CMS\Authentication\MfaUserConfiguration;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SudoModeGuard;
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
 * Self-service Email MFA enable/disable endpoints.
 */
#[AsController]
#[Route('/api/auth/mfa/email', firewall: 'main')]
final class EmailMfaManagementController
{
	private const PLUGIN_SLUG = 'iikiti-mfa-email';
	private const CSRF_ID = 'mfa_manage';

	public function __construct(
		private readonly Security $security,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly SudoModeGuard $sudoModeGuard,
		private readonly CsrfTokenManagerInterface $csrfTokens,
		private readonly PluginActivationChecker $activationChecker,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.mfa_manage')]
		private readonly RateLimiterFactory $mfaManageLimiter,
		private readonly ?MfaPreferenceResolver $preferenceResolver = null,
	) {
	}

	#[Route('/status', name: 'api_auth_mfa_email_status', methods: ['GET'], firewall: 'main')]
	public function status(): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'Email MFA is not enabled.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->requireAuthenticatedUser();
		if (null === $user) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		$prefs = $user->getMultifactorPreferences() ?? [];
		$methods = is_array($prefs[MfaUserConfiguration::KEY_METHODS] ?? null) ? $prefs[MfaUserConfiguration::KEY_METHODS] : [];
		$email = $user->getEmails()[0] ?? null;

		return $this->jsonResponse([
			'enabled' => in_array(MfaUserConfiguration::METHOD_EMAIL, $methods, true),
			'hasEmail' => is_string($email) && '' !== trim($email),
			'maskedEmail' => is_string($email) ? $this->maskEmail($email) : null,
			'csrfToken' => $this->csrfTokens->getToken(self::CSRF_ID)->getValue(),
		]);
	}

	#[Route('/enable', name: 'api_auth_mfa_email_enable', methods: ['POST'], firewall: 'main')]
	public function enable(Request $request): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'Email MFA is not enabled.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->requireAuthenticatedUser();
		if (null === $user) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		if (null !== ($error = $this->guardMutation($request, $user))) {
			return $error;
		}

		$email = $user->getEmails()[0] ?? null;
		if (!is_string($email) || '' === trim($email) || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return $this->jsonResponse(['error' => 'A valid account email is required to enable Email MFA.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$prefs = $user->getMultifactorPreferences() ?? [];
		$methods = is_array($prefs[MfaUserConfiguration::KEY_METHODS] ?? null) ? $prefs[MfaUserConfiguration::KEY_METHODS] : [];
		if (!in_array(MfaUserConfiguration::METHOD_EMAIL, $methods, true)) {
			$methods[] = MfaUserConfiguration::METHOD_EMAIL;
		}
		$prefs[MfaUserConfiguration::KEY_ENABLED] = true;
		$prefs[MfaUserConfiguration::KEY_METHODS] = array_values($methods);

		$user->setMultifactorPreferences($prefs);
		$this->entityManager->flush();

		$this->auditRecorder->record('User enabled Email MFA', 'mfa_email_enabled', 'user', $user->getId());

		return $this->jsonResponse(['enabled' => true]);
	}

	#[Route('/disable', name: 'api_auth_mfa_email_disable', methods: ['POST'], firewall: 'main')]
	public function disable(Request $request): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'Email MFA is not enabled.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->requireAuthenticatedUser();
		if (null === $user) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		if (null !== ($error = $this->guardMutation($request, $user))) {
			return $error;
		}

		$prefs = $user->getMultifactorPreferences() ?? [];
		$methods = is_array($prefs[MfaUserConfiguration::KEY_METHODS] ?? null) ? $prefs[MfaUserConfiguration::KEY_METHODS] : [];
		$methods = array_values(array_filter(
			$methods,
			static fn (mixed $m): bool => MfaUserConfiguration::METHOD_EMAIL !== $m,
		));
		$prefs[MfaUserConfiguration::KEY_METHODS] = $methods;
		$primaryMethods = array_filter($methods, static fn (mixed $m): bool => MfaUserConfiguration::METHOD_BACKUP_CODE !== $m);
		if (null !== $this->preferenceResolver) {
			$resolved = $this->preferenceResolver->resolve($user);
			if ($resolved->isRequiredByPolicy() && ([] === $primaryMethods || in_array(MfaUserConfiguration::METHOD_EMAIL, $resolved->getPolicyMethods(), true))) {
				return $this->jsonResponse(['error' => 'Multi-factor authentication is required by policy and cannot be disabled.'], Response::HTTP_CONFLICT);
			}
		}
		if ([] === $primaryMethods) {
			$prefs[MfaUserConfiguration::KEY_ENABLED] = false;
			$prefs[MfaUserConfiguration::KEY_METHODS] = [];
			unset($prefs[MfaUserConfiguration::KEY_BACKUP_CODES]);
		}

		$user->setMultifactorPreferences($prefs);
		$this->entityManager->flush();

		$this->auditRecorder->record('User disabled Email MFA', 'mfa_email_disabled', 'user', $user->getId());

		return $this->jsonResponse(['enabled' => false]);
	}

	private function requireAuthenticatedUser(): ?User
	{
		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return null;
		}

		return $user;
	}

	private function guardMutation(Request $request, User $user): ?JsonResponse
	{
		$limiterKey = 'mfa_email_'.($user->getId() ?? ($request->getClientIp() ?? 'unknown'));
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

		return null;
	}

	private function maskEmail(string $email): string
	{
		$parts = explode('@', $email, 2);
		if (2 !== count($parts)) {
			return '***';
		}
		$local = $parts[0];
		$prefix = strlen($local) > 2 ? substr($local, 0, 2) : substr($local, 0, 1);

		return $prefix.'***@'.$parts[1];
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
