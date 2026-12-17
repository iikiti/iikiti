<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Authentication\MfaUserConfiguration;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Self-service authenticated user profile endpoints.
 */
#[AsController]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/user')]
final class UserProfileController
{
	private const FORBIDDEN_FIELDS = ['roles', 'groups', 'username', 'account_status', 'accountStatus', 'password'];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly Security $security,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.user_profile_write')]
		private readonly RateLimiterFactory $profileWriteLimiter,
		private readonly ?SudoModeGuard $sudoModeGuard = null,
	) {
	}

	#[Route('/me', name: 'api_user_me', methods: ['GET'])]
	public function me(): JsonResponse
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		return $this->jsonResponse($this->serializeUser($user));
	}

	#[Route('/profile', name: 'api_user_profile_update', methods: ['PATCH'])]
	public function updateProfile(Request $request): JsonResponse
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return $this->jsonResponse(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}

		$limiterKey = 'user_profile_'.($user->getId() ?? ($request->getClientIp() ?? 'unknown'));
		if (!$this->profileWriteLimiter->create($limiterKey)->consume(1)->isAccepted()) {
			return $this->jsonResponse(['error' => 'Too many profile updates. Please try again shortly.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->jsonResponse(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
		}

		foreach (self::FORBIDDEN_FIELDS as $forbidden) {
			if (array_key_exists($forbidden, $payload)) {
				return $this->jsonResponse(
					['error' => sprintf('Field "%s" cannot be updated via self-service profile.', $forbidden)],
					Response::HTTP_FORBIDDEN,
				);
			}
		}

		$changedFields = [];

		if (array_key_exists('email', $payload)) {
			if (!is_string($payload['email'])) {
				return $this->jsonResponse(['error' => 'email must be a string.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$email = trim($payload['email']);
			if ('' === $email || strlen($email) > 191 || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
				return $this->jsonResponse(['error' => 'A valid email address is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}

			$emails = $user->getEmails() ?? [];
			$primary = $emails[0] ?? null;
			if ($primary !== $email) {
				$this->sudoModeGuard?->requireRecentAuthentication();
				$rest = array_values(array_filter($emails, static fn (string $existing): bool => $existing !== $email && $existing !== $primary));
				$user->setProperty('emails', [$email, ...$rest]);
				$changedFields[] = 'email';
			}
		}

		if (array_key_exists('locale', $payload)) {
			$locale = $payload['locale'];
			if (null !== $locale && !is_string($locale)) {
				return $this->jsonResponse(['error' => 'locale must be a BCP 47 string or null.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			if (is_string($locale) && '' === trim($locale)) {
				$locale = null;
			}
			try {
				$user->setPreferredLocale($locale);
				$changedFields[] = 'locale';
			} catch (\InvalidArgumentException $exception) {
				return $this->jsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
		}

		if (array_key_exists('timeZone', $payload)) {
			$timeZone = $payload['timeZone'];
			if (null !== $timeZone && !is_string($timeZone)) {
				return $this->jsonResponse(['error' => 'timeZone must be an IANA timezone string or null.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			if (is_string($timeZone) && '' === trim($timeZone)) {
				$timeZone = null;
			}
			try {
				$user->setTimeZone($timeZone);
				$changedFields[] = 'timeZone';
			} catch (\InvalidArgumentException $exception) {
				return $this->jsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
		}

		if ([] !== $changedFields) {
			$this->entityManager->flush();
			$this->auditRecorder->record(
				'User updated self-service profile',
				'updated',
				'user',
				$user->getId(),
				['fields' => $changedFields],
			);
		}

		return $this->jsonResponse($this->serializeUser($user));
	}

	/**
	 * @return array<string,mixed>
	 */
	private function serializeUser(User $user): array
	{
		$mfaConfig = new MfaUserConfiguration($user->getMultifactorPreferences() ?? []);

		return [
			'id' => $user->getId(),
			'username' => $user->getUsername() ?? '',
			'emails' => $user->getEmails() ?? [],
			'locale' => $user->getPreferredLocale()?->getTag(),
			'timeZone' => $user->getTimeZone()?->getId(),
			'roles' => $user->getRoles(),
			'mfa' => [
				'enabled' => $mfaConfig->isEnabled(),
				'methods' => $mfaConfig->getEnabledMethods(),
			],
		];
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
