<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaTotp\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Authentication\MfaPreferenceResolver;
use iikiti\CMS\Authentication\MfaUserConfiguration;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\MfaTotp\Strategy\TotpTokenStrategy;
use OTPHP\TOTP;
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
 * Self-service TOTP (Authenticator App) MFA enrollment and management endpoints.
 */
#[AsController]
#[Route('/api/auth/mfa/totp', firewall: 'main')]
final class TotpManagementController
{
	private const PLUGIN_SLUG = 'iikiti-mfa-totp';
	private const CSRF_ID = 'mfa_manage';
	private const SESSION_KEY = '_iikiti_totp_pending';
	private const PENDING_TTL_SECONDS = 600;
	private const MAX_CONFIRM_ATTEMPTS = 5;

	public function __construct(
		private readonly Security $security,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly SudoModeGuard $sudoModeGuard,
		private readonly CsrfTokenManagerInterface $csrfTokens,
		private readonly PluginActivationChecker $activationChecker,
		private readonly TotpTokenStrategy $totpStrategy,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.mfa_manage')]
		private readonly RateLimiterFactory $mfaManageLimiter,
		private readonly ?MfaPreferenceResolver $preferenceResolver = null,
	) {
	}

	#[Route('/status', name: 'api_auth_mfa_totp_status', methods: ['GET'], firewall: 'main')]
	public function status(): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'TOTP MFA is not enabled.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->requireAuthenticatedUser();
		if (null === $user) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		$prefs = $user->getMultifactorPreferences() ?? [];
		$methods = is_array($prefs[MfaUserConfiguration::KEY_METHODS] ?? null) ? $prefs[MfaUserConfiguration::KEY_METHODS] : [];
		$secret = $prefs[MfaUserConfiguration::KEY_TOTP_SECRET] ?? null;
		$enrolled = in_array(MfaUserConfiguration::METHOD_TOTP, $methods, true) && is_string($secret) && '' !== $secret;

		return $this->jsonResponse([
			'enrolled' => $enrolled,
			'csrfToken' => $this->csrfTokens->getToken(self::CSRF_ID)->getValue(),
		]);
	}

	#[Route('/enroll/start', name: 'api_auth_mfa_totp_enroll_start', methods: ['POST'], firewall: 'main')]
	public function enrollStart(Request $request): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'TOTP MFA is not enabled.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->requireAuthenticatedUser();
		if (null === $user) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		if (null !== ($error = $this->guardMutation($request, $user))) {
			return $error;
		}

		$otp = $this->totpStrategy->generateGetOtp();
		$secret = $otp->getSecret();
		$rawLabel = $user->getEmails()[0] ?? $user->getUsername() ?? 'account';
		$label = '' !== $rawLabel ? $rawLabel : 'account';
		$host = $request->getHost();
		$issuer = '' !== $host ? $host : 'iikiti';
		if ($otp instanceof TOTP) {
			$otp->setLabel($label);
			$otp->setIssuer($issuer);
		}

		if (!$request->hasSession()) {
			return $this->jsonResponse(['error' => 'Active browser session required for TOTP enrollment.'], Response::HTTP_BAD_REQUEST);
		}

		$request->getSession()->set(self::SESSION_KEY, [
			'secret' => $secret,
			'user_id' => $user->getId(),
			'attempts' => 0,
			'expires_at' => time() + self::PENDING_TTL_SECONDS,
		]);

		return $this->jsonResponse([
			'secret' => $secret,
			'provisioningUri' => $otp->getProvisioningUri(),
			'issuer' => $issuer,
			'label' => $label,
		]);
	}

	#[Route('/enroll/confirm', name: 'api_auth_mfa_totp_enroll_confirm', methods: ['POST'], firewall: 'main')]
	public function enrollConfirm(Request $request): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'TOTP MFA is not enabled.'], Response::HTTP_NOT_FOUND);
		}

		$user = $this->requireAuthenticatedUser();
		if (null === $user) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		if (null !== ($error = $this->guardMutation($request, $user))) {
			return $error;
		}

		if (!$request->hasSession()) {
			return $this->jsonResponse(['error' => 'Active browser session required for TOTP enrollment.'], Response::HTTP_BAD_REQUEST);
		}

		$session = $request->getSession();
		$pending = $session->get(self::SESSION_KEY);
		if (
			!is_array($pending) ||
			!is_string($pending['secret'] ?? null) ||
			'' === $pending['secret'] ||
			!is_int($pending['expires_at'] ?? null) ||
			$pending['expires_at'] < time() ||
			($pending['user_id'] ?? null) !== $user->getId()
		) {
			$session->remove(self::SESSION_KEY);

			return $this->jsonResponse(['error' => 'Pending TOTP enrollment has expired. Please start again.'], Response::HTTP_BAD_REQUEST);
		}

		$payload = json_decode($request->getContent(), true);
		$code = is_array($payload) && is_string($payload['code'] ?? null) ? trim($payload['code']) : '';
		if ('' === $code) {
			return $this->jsonResponse(['error' => 'A 6-digit verification code is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$challenge = $this->totpStrategy->generateChallenge($pending['secret']);
		$errors = $this->totpStrategy->validateChallenge($challenge, $code);
		if ([] !== $errors) {
			$attempts = (is_int($pending['attempts'] ?? null) ? $pending['attempts'] : 0) + 1;
			if ($attempts >= self::MAX_CONFIRM_ATTEMPTS) {
				$session->remove(self::SESSION_KEY);

				return $this->jsonResponse(['error' => 'Too many invalid attempts. Please start TOTP enrollment again.'], Response::HTTP_TOO_MANY_REQUESTS);
			}
			$pending['attempts'] = $attempts;
			$session->set(self::SESSION_KEY, $pending);

			return $this->jsonResponse(['error' => 'Invalid verification code.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$prefs = $user->getMultifactorPreferences() ?? [];
		$methods = is_array($prefs[MfaUserConfiguration::KEY_METHODS] ?? null) ? $prefs[MfaUserConfiguration::KEY_METHODS] : [];
		if (!in_array(MfaUserConfiguration::METHOD_TOTP, $methods, true)) {
			$methods[] = MfaUserConfiguration::METHOD_TOTP;
		}
		$prefs[MfaUserConfiguration::KEY_ENABLED] = true;
		$prefs[MfaUserConfiguration::KEY_METHODS] = array_values($methods);
		$prefs[MfaUserConfiguration::KEY_TOTP_SECRET] = $pending['secret'];

		$user->setMultifactorPreferences($prefs);
		$session->remove(self::SESSION_KEY);
		$this->entityManager->flush();

		$this->auditRecorder->record('User enrolled TOTP MFA', 'mfa_totp_enrolled', 'user', $user->getId());

		return $this->jsonResponse(['enrolled' => true]);
	}

	#[Route('', name: 'api_auth_mfa_totp_disable', methods: ['DELETE'], firewall: 'main')]
	public function disable(Request $request): JsonResponse
	{
		if (!$this->activationChecker->isActive(self::PLUGIN_SLUG)) {
			return $this->jsonResponse(['error' => 'TOTP MFA is not enabled.'], Response::HTTP_NOT_FOUND);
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
			static fn (mixed $m): bool => MfaUserConfiguration::METHOD_TOTP !== $m,
		));
		unset($prefs[MfaUserConfiguration::KEY_TOTP_SECRET]);
		$prefs[MfaUserConfiguration::KEY_METHODS] = $methods;
		$primaryMethods = array_filter($methods, static fn (mixed $m): bool => MfaUserConfiguration::METHOD_BACKUP_CODE !== $m);
		if (null !== $this->preferenceResolver) {
			$resolved = $this->preferenceResolver->resolve($user);
			if ($resolved->isRequiredByPolicy() && ([] === $primaryMethods || in_array(MfaUserConfiguration::METHOD_TOTP, $resolved->getPolicyMethods(), true))) {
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

		$this->auditRecorder->record('User disabled TOTP MFA', 'mfa_totp_disabled', 'user', $user->getId());

		return $this->jsonResponse(['enrolled' => false]);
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
		$limiterKey = 'mfa_totp_'.($user->getId() ?? ($request->getClientIp() ?? 'unknown'));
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
