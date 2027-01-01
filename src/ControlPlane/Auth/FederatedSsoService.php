<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\ControlPlane\Transport\NonceReplayGuard;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\ApiTokenManager;
use iikiti\CMS\Security\ManagedRoleReconciler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Handles cross-origin login-CSRF-safe Federated Admin SSO handoffs between
 * Control Plane and Remote Site Runtimes, plus session & API token revocation.
 *
 * Security invariants:
 * - Handoff codes are single-use opaque secrets (30s TTL) bound to `runtime_uuid` + `state_hash`.
 * - Asserted roles are filtered against an explicit site-scoped allowlist; Control Plane
 *   Global Admins map strictly to site-scoped `ROLE_ADMIN` (never `ROLE_SUPER_ADMIN`/`ROLE_SYSTEM`).
 * - Back-channel identity assertions are Ed25519-signed over raw canonical base64 payload bytes
 *   with `iat`/`exp` window checks and single-use `jti` replay protection.
 */
final readonly class FederatedSsoService
{
	public const string SSO_COOKIE_NAME = 'iikiti_cp_sso_state';
	public const string ASSERTION_DOMAIN = 'iikiti-cp-sso-v1:';
	public const int HANDOFF_CODE_TTL_SECONDS = 30;
	public const int ASSERTION_TTL_SECONDS = 60;
	public const int MAX_CLOCK_SKEW_SECONDS = 30;

	/** @var list<string> */
	private const array ALLOWED_SITE_ROLES = [
		'ROLE_ADMIN',
		'ROLE_SITE_MANAGER',
		'ROLE_MANAGER',
		'ROLE_EDITOR',
		'ROLE_AUTHOR',
		'ROLE_MEMBER',
		'ROLE_USER',
	];

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ControlPlaneSigningKeyring $signingKeyring,
		private NonceReplayGuard $nonceGuard,
		private AuditRecorder $auditRecorder,
		private ?ApiTokenManager $apiTokenManager = null,
		private ?ManagedRoleReconciler $roleReconciler = null,
	) {
	}

	/**
	 * Mints a single-use 30s handoff code on the Control Plane.
	 *
	 * @param list<string> $siteRolesForTargetSite
	 *
	 * @return array{code: string, runtimeBaseUrl: string}
	 */
	public function createHandoffCode(
		string $runtimeUuid,
		string $state,
		User $user,
		array $siteRolesForTargetSite,
	): array {
		if (strlen($state) < 16 || strlen($state) > 128) {
			throw new \InvalidArgumentException('Invalid SSO state parameter.');
		}

		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$runtime = $this->connection->fetchAssociative(
			sprintf("SELECT id, site_id, base_url FROM %s WHERE runtime_uuid = :uuid AND status = 'active'", $runtimesTable),
			['uuid' => $runtimeUuid],
		);
		if (!is_array($runtime)) {
			throw new \RuntimeException('Target Site Runtime is unknown or inactive.');
		}

		$siteScopedRoles = $this->mapToSiteScopedRoles($siteRolesForTargetSite);
		if ([] === $siteScopedRoles) {
			throw new \RuntimeException('User has no permitted site-scoped roles for this runtime.');
		}

		$plainCode = 'iksso_'.bin2hex(random_bytes(24));
		$codeHash = hash('sha256', $plainCode);
		$stateHash = hash('sha256', $state);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', self::HANDOFF_CODE_TTL_SECONDS));

		$emails = $user->getEmails();
		$email = is_array($emails) && isset($emails[0]) ? $emails[0] : $user->getUserIdentifier();

		$handoffTable = $this->tableNames->resolve('cp_sso_handoff_codes');
		$this->connection->insert($handoffTable, [
			'code_hash' => $codeHash,
			'runtime_uuid' => $runtimeUuid,
			'state_hash' => $stateHash,
			'user_uuid' => (string) $user->getUuid(),
			'user_email' => $email,
			'display_name' => $user->getUsername() ?? $user->getUserIdentifier(),
			'site_roles_json' => json_encode($siteScopedRoles, JSON_THROW_ON_ERROR),
			'expires_at' => $expiresAt->format('Y-m-d H:i:sP'),
		]);

		$this->auditRecorder->record(
			summary: sprintf('Issued SSO handoff code for user "%s" to runtime "%s".', $user->getUserIdentifier(), $runtimeUuid),
			action: 'runtime_sso_handoff',
			objectType: 'site',
			objectId: (int) $runtime['site_id'],
			details: ['runtime_uuid' => $runtimeUuid, 'site_roles' => $siteScopedRoles],
			siteId: (int) $runtime['site_id'],
		);

		return [
			'code' => $plainCode,
			'runtimeBaseUrl' => rtrim((string) $runtime['base_url'], '/'),
		];
	}

	/**
	 * Redeems a single-use handoff code on the Control Plane back-channel and
	 * returns an Ed25519-signed raw base64 assertion bound to `$runtimeUuid`.
	 *
	 * @return array{payload: string, assertion: array<string, mixed>, signature: string, kid: string}
	 */
	public function exchangeHandoffCode(
		#[\SensitiveParameter]
		string $plainCode,
		string $runtimeUuid,
		string $state,
	): array {
		$codeHash = hash('sha256', $plainCode);
		$stateHash = hash('sha256', $state);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$nowSql = $now->format('Y-m-d H:i:sP');
		$handoffTable = $this->tableNames->resolve('cp_sso_handoff_codes');

		$row = $this->connection->transactional(function () use ($handoffTable, $codeHash, $runtimeUuid, $stateHash, $nowSql, $now): array {
			$record = $this->connection->fetchAssociative(
				sprintf('SELECT * FROM %s WHERE code_hash = :hash FOR UPDATE', $handoffTable),
				['hash' => $codeHash],
			);
			if (!is_array($record)) {
				throw new \RuntimeException('SSO handoff code is invalid.');
			}
			if (null !== $record['consumed_at']) {
				throw new \RuntimeException('SSO handoff code has already been consumed.');
			}
			if (new \DateTimeImmutable((string) $record['expires_at']) < $now) {
				throw new \RuntimeException('SSO handoff code has expired.');
			}
			if (!hash_equals((string) $record['runtime_uuid'], $runtimeUuid)) {
				throw new \RuntimeException('SSO handoff code audience mismatch.');
			}
			if (!hash_equals((string) $record['state_hash'], $stateHash)) {
				throw new \RuntimeException('SSO handoff state mismatch.');
			}

			$this->connection->update($handoffTable, ['consumed_at' => $nowSql], ['code_hash' => $codeHash]);

			return $record;
		});

		$roles = json_decode((string) ($row['site_roles_json'] ?? '[]'), true);
		$assertion = [
			'jti' => Uuid::v7()->toRfc4122(),
			'aud' => $runtimeUuid,
			'iat' => $now->getTimestamp(),
			'exp' => $now->getTimestamp() + self::ASSERTION_TTL_SECONDS,
			'sub' => (string) $row['user_uuid'],
			'email' => (string) $row['user_email'],
			'displayName' => (string) $row['display_name'],
			'roles' => is_array($roles) ? $this->mapToSiteScopedRoles(array_values(array_filter($roles, 'is_string'))) : [],
		];

		$payloadJson = json_encode($assertion, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		$payloadB64 = base64_encode($payloadJson);
		$signed = $this->signingKeyring->sign(self::ASSERTION_DOMAIN.$payloadB64);

		return [
			'payload' => $payloadB64,
			'assertion' => $assertion,
			'signature' => $signed['signature'],
			'kid' => $signed['kid'],
		];
	}

	/**
	 * Verifies an Ed25519-signed raw base64 SSO assertion on the Site Runtime,
	 * enforcing audience binding, `iat`/`exp` window, and single-use `jti`
	 * replay protection.
	 *
	 * @param array<string, string> $controlPlanePublicKeys kid => base64 Ed25519 pubkey
	 *
	 * @return array<string, mixed>|null decoded assertion payload if valid, null otherwise
	 */
	public function verifyAssertionPayloadOnRuntime(
		string $payloadB64,
		string $signatureBase64,
		string $kid,
		string $expectedRuntimeUuid,
		array $controlPlanePublicKeys,
		?int $now = null,
	): ?array {
		$publicKeyB64 = $controlPlanePublicKeys[$kid] ?? '';
		if ('' === $publicKeyB64 || '' === $payloadB64) {
			return null;
		}
		$publicKey = base64_decode($publicKeyB64, true);
		$signature = base64_decode($signatureBase64, true);
		if (
			false === $publicKey || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen($publicKey) ||
			false === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen($signature)
		) {
			return null;
		}

		if (!sodium_crypto_sign_verify_detached($signature, self::ASSERTION_DOMAIN.$payloadB64, $publicKey)) {
			return null;
		}

		$rawJson = base64_decode($payloadB64, true);
		if (false === $rawJson) {
			return null;
		}
		try {
			$assertion = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		if (!is_array($assertion)) {
			return null;
		}

		$aud = (string) ($assertion['aud'] ?? '');
		$jti = (string) ($assertion['jti'] ?? '');
		$iat = (int) ($assertion['iat'] ?? 0);
		$exp = (int) ($assertion['exp'] ?? 0);
		$currentTime = $now ?? time();

		if (
			'' === $jti ||
			!hash_equals($expectedRuntimeUuid, $aud) ||
			$iat <= 0 ||
			$exp <= $iat ||
			$iat > $currentTime + self::MAX_CLOCK_SKEW_SECONDS ||
			$exp < $currentTime ||
			($exp - $iat) > self::ASSERTION_TTL_SECONDS
		) {
			return null;
		}

		if (!$this->nonceGuard->consumeSsoJti($jti, max(60, ($exp - $currentTime) + 60))) {
			return null;
		}

		return $assertion;
	}

	/**
	 * Looks up or JIT-provisions a local User on the Site Runtime from a
	 * verified SSO assertion and reconciles ONLY site-scoped roles.
	 *
	 * @param array<string, mixed> $assertion
	 */
	public function provisionAndReconcileUser(
		EntityManagerInterface $entityManager,
		UserRepository $userRepository,
		UserPasswordHasherInterface $passwordHasher,
		Site $site,
		array $assertion,
	): User {
		$siteId = (int) ($site->getId() ?? 0);
		if ($siteId <= 0) {
			throw new \RuntimeException('Site Runtime target site must be persisted before SSO provisioning.');
		}

		$sub = trim((string) ($assertion['sub'] ?? ''));
		$displayName = trim((string) ($assertion['displayName'] ?? ''));
		$email = trim((string) ($assertion['email'] ?? ''));
		$rawRoles = is_array($assertion['roles'] ?? null) ? array_values(array_filter($assertion['roles'], 'is_string')) : [];
		$siteRoles = $this->mapToSiteScopedRoles($rawRoles);

		if ('' === $sub || [] === $siteRoles) {
			throw new \RuntimeException('Verified SSO assertion is missing subject UUID or permitted site roles.');
		}

		$user = $userRepository->findOneBy(['uuid' => $sub]);
		if (!$user instanceof User && '' !== $displayName) {
			$user = $userRepository->loadUserByIdentifier($displayName);
		}

		if (!$user instanceof User) {
			$user = new User();
			$user->assignUuid($sub);
			$username = '' !== $displayName ? $displayName : ('cp-'.substr(hash('sha256', $sub), 0, 12));
			$user->setProperty('username', $username);
			if ('' !== $email) {
				$user->setProperty('emails', [$email]);
			}
			$user->setProperty('password', $passwordHasher->hashPassword($user, bin2hex(random_bytes(32))));
			$user->setAccountStatus(User::ACCOUNT_STATUS_ACTIVE);
			$entityManager->persist($user);
		}

		$previousRoles = array_values(array_map(
			static fn (mixed $role): string => $role instanceof \BackedEnum ? (string) $role->value : (string) $role,
			$user->getSiteRoles($siteId),
		));

		$reconciler = $this->roleReconciler ?? new ManagedRoleReconciler();
		$reconciler->reconcile(
			$user,
			$siteId,
			[$siteId => $siteRoles],
			[$siteId => $previousRoles],
			[$siteId],
		);
		$entityManager->flush();

		return $user;
	}

	/**
	 * Maps Control Plane roles to an explicit allowlist of site-scoped roles.
	 * Never grants `ROLE_SUPER_ADMIN`, `ROLE_SYSTEM`, or cross-site/plugin roles.
	 *
	 * @param list<string> $rawRoles
	 *
	 * @return list<string>
	 */
	public function mapToSiteScopedRoles(array $rawRoles): array
	{
		$mapped = [];
		foreach ($rawRoles as $role) {
			$normalized = strtoupper(trim($role));
			if (in_array($normalized, ['ROLE_SUPER_ADMIN', 'ROLE_SYSTEM'], true)) {
				$mapped[] = 'ROLE_ADMIN';
				continue;
			}
			if (in_array($normalized, self::ALLOWED_SITE_ROLES, true)) {
				$mapped[] = $normalized;
			}
		}

		return array_values(array_unique($mapped));
	}

	/**
	 * Revokes both active sessions (`credentials_version++`) and API tokens for
	 * a local user on a Site Runtime.
	 */
	public function revokeLocalUserSessions(User $user): void
	{
		$user->incrementCredentialsVersion();
		$this->apiTokenManager?->revokeForUser($user, 'control_plane_revocation');
		$this->auditRecorder->record(
			summary: sprintf('Revoked sessions and API tokens for user "%s" via Control Plane.', $user->getUserIdentifier()),
			action: 'runtime_sessions_revoked',
			objectType: 'User',
			objectId: $user->getId(),
			actorType: 'system',
		);
	}
}
