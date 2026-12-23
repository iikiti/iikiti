<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Impersonation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Manager\UserRoleManager;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Manages server-side time-boxed, audited, strictly read-only "View As User"
 * impersonation sessions across both the stateless `api` firewall and the
 * stateful `main` firewall.
 */
class ImpersonationManager
{
	public const int DEFAULT_TTL_SECONDS = 900;
	public const int MIN_TTL_SECONDS = 60;
	public const int MAX_TTL_SECONDS = 3600;
	public const string TOKEN_PREFIX = 'imp1_';
	public const string SESSION_KEY = '_iikiti_impersonation_session_id';
	public const string API_TOKEN_SESSION_KEY = '_iikiti_impersonation_api_token';
	public const string REQUEST_ATTRIBUTE = '_iikiti_impersonation';
	public const string ORIGINAL_TOKEN_ATTRIBUTE = '_iikiti_impersonation_original_token';

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly EntityManagerInterface $entityManager,
		private readonly UserRepository $userRepository,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly RoleHierarchyInterface $roleHierarchy,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * Starts a new read-only impersonation session.
	 *
	 * @return array{context: ImpersonationContext, apiToken: string, activationToken: string}
	 */
	public function start(
		User $actor,
		User $target,
		string $reason,
		int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
		int $siteId = 0,
		?string $ipAddress = null,
		?string $userAgent = null,
		?ImpersonationContext $existingImpersonation = null,
	): array {
		if (null !== $existingImpersonation) {
			throw new \DomainException('Nested or chained impersonation is not allowed.', 403);
		}

		$this->assertGlobalSuperAdmin($actor);

		$actorId = (int) ($actor->getId() ?? 0);
		$targetId = (int) ($target->getId() ?? 0);
		if ($actorId <= 0 || $targetId <= 0) {
			throw new \InvalidArgumentException('Both actor and target users must be persisted.');
		}
		if ($actorId === $targetId) {
			throw new \InvalidArgumentException('You cannot impersonate your own account.');
		}
		if (!$target->isActive()) {
			throw new \DomainException('Cannot impersonate a deactivated user account.', 409);
		}

		if ($this->userHasSystemRoleAnywhere($target) && !$this->actorHasGlobalSystemRole($actor)) {
			throw new \DomainException('Only ROLE_SYSTEM may impersonate a ROLE_SYSTEM account.', 403);
		}

		$trimmedReason = trim($reason);
		if ('' === $trimmedReason || strlen($trimmedReason) > 500) {
			throw new \InvalidArgumentException('A reason between 1 and 500 characters is required to start View As impersonation.');
		}

		$boundedTtl = max(self::MIN_TTL_SECONDS, min(self::MAX_TTL_SECONDS, $ttlSeconds));
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$expiresAt = $now->modify(sprintf('+%d seconds', $boundedTtl));

		$activationToken = self::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$tokenHash = hash('sha256', $activationToken);
		$table = $this->tableNames->resolve('impersonation_sessions');

		$sessionIdRaw = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (
					session_token_hash, actor_user_id, target_user_id, site_id, reason,
					started_at, expires_at, created_ip, user_agent
				) VALUES (
					:tokenHash, :actorUserId, :targetUserId, :siteId, :reason,
					:startedAt, :expiresAt, :createdIp, :userAgent
				) RETURNING id',
				$table,
			),
			[
				'tokenHash' => $tokenHash,
				'actorUserId' => $actorId,
				'targetUserId' => $targetId,
				'siteId' => max(0, $siteId),
				'reason' => $trimmedReason,
				'startedAt' => $now->format(\DateTimeInterface::ATOM),
				'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
				'createdIp' => null !== $ipAddress ? substr($ipAddress, 0, 45) : null,
				'userAgent' => null !== $userAgent ? substr($userAgent, 0, 512) : null,
			],
		);

		$sessionId = (int) $sessionIdRaw;
		$context = new ImpersonationContext(
			sessionId: $sessionId,
			actorUserId: $actorId,
			actorUsername: $actor->getUsername() ?? '#'.$actorId,
			targetUserId: $targetId,
			targetUsername: $target->getUsername() ?? '#'.$targetId,
			expiresAt: $expiresAt,
			reason: $trimmedReason,
			siteId: max(0, $siteId),
			readOnly: true,
		);

		$apiToken = $this->mintBoundApiToken($context, $target);

		$this->auditRecorder->record(
			summary: sprintf(
				'%s started read-only View As impersonation of %s (expires %s)',
				$context->actorUsername,
				$context->targetUsername,
				$expiresAt->format('H:i \U\T\C'),
			),
			action: 'impersonation_started',
			objectType: 'User',
			objectId: $targetId,
			details: [
				'session_id' => $sessionId,
				'actor_user_id' => $actorId,
				'actor_username' => $context->actorUsername,
				'target_user_id' => $targetId,
				'target_username' => $context->targetUsername,
				'ttl_seconds' => $boundedTtl,
				'expires_at' => $expiresAt->format(\DATE_ATOM),
				'reason' => $trimmedReason,
				'read_only' => true,
			],
			siteId: max(0, $siteId),
		);

		return [
			'context' => $context,
			'apiToken' => $apiToken->getToken(),
			'activationToken' => $activationToken,
		];
	}

	/**
	 * Resolves an active impersonation session by ID, failing closed if missing,
	 * ended, expired, mismatched actor, deactivated actor/target, or demoted actor.
	 */
	public function resolveActiveSession(int $sessionId, ?int $expectedActorUserId = null): ?ImpersonationContext
	{
		if ($sessionId <= 0) {
			return null;
		}

		$table = $this->tableNames->resolve('impersonation_sessions');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT id, actor_user_id, target_user_id, site_id, reason, expires_at, ended_at FROM %s WHERE id = :id', $table),
			['id' => $sessionId],
		);

		if (!\is_array($row) || null !== $row['ended_at']) {
			return null;
		}

		$actorId = (int) $row['actor_user_id'];
		$targetId = (int) $row['target_user_id'];
		if (null !== $expectedActorUserId && $actorId !== $expectedActorUserId) {
			return null;
		}

		$expiresAt = new \DateTimeImmutable((string) $row['expires_at']);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if ($expiresAt <= $now) {
			$this->endSession($sessionId, 'expired', actorType: 'system');

			return null;
		}

		$actor = $this->userRepository->find($actorId);
		$target = $this->userRepository->find($targetId);
		if (!$actor instanceof User || !$actor->isActive() || !$target instanceof User || !$target->isActive()) {
			$this->endSession($sessionId, 'target_deactivated', actorType: 'system');

			return null;
		}

		if (!$this->isGlobalSuperAdmin($actor) || ($this->userHasSystemRoleAnywhere($target) && !$this->actorHasGlobalSystemRole($actor))) {
			$this->endSession($sessionId, 'actor_demoted', actorType: 'system');

			return null;
		}

		return new ImpersonationContext(
			sessionId: $sessionId,
			actorUserId: $actorId,
			actorUsername: $actor->getUsername() ?? '#'.$actorId,
			targetUserId: $targetId,
			targetUsername: $target->getUsername() ?? '#'.$targetId,
			expiresAt: $expiresAt->setTimezone(new \DateTimeZone('UTC')),
			reason: (string) $row['reason'],
			siteId: (int) $row['site_id'],
			readOnly: true,
		);
	}

	/**
	 * Atomically consumes a one-time activation token bound to the authenticated
	 * actor so it cannot be replayed across sessions or browsers.
	 */
	public function verifyActivationToken(string $rawToken, User $actor): ?ImpersonationContext
	{
		if (!str_starts_with($rawToken, self::TOKEN_PREFIX)) {
			return null;
		}

		$actorId = (int) ($actor->getId() ?? 0);
		if ($actorId <= 0) {
			return null;
		}

		$table = $this->tableNames->resolve('impersonation_sessions');
		$id = $this->connection->fetchOne(
			sprintf(
				'UPDATE %s
				SET activated_at = NOW()
				WHERE session_token_hash = :hash
					AND actor_user_id = :actorId
					AND activated_at IS NULL
					AND ended_at IS NULL
					AND expires_at > NOW()
				RETURNING id',
				$table,
			),
			[
				'hash' => hash('sha256', $rawToken),
				'actorId' => $actorId,
			],
		);

		if (false === $id || null === $id) {
			return null;
		}

		return $this->resolveActiveSession((int) $id, $actorId);
	}

	/**
	 * Ends an impersonation session and revokes all ApiTokens bound to it.
	 */
	public function endSession(
		int $sessionId,
		string $reason = 'manual_exit',
		?User $revokedBy = null,
		string $actorType = 'user',
	): bool {
		if ($sessionId <= 0) {
			return false;
		}

		$table = $this->tableNames->resolve('impersonation_sessions');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT actor_user_id, target_user_id, site_id, ended_at FROM %s WHERE id = :id', $table),
			['id' => $sessionId],
		);

		if (!\is_array($row)) {
			return false;
		}

		$affected = $this->connection->executeStatement(
			sprintf('UPDATE %s SET ended_at = NOW(), ended_reason = :reason WHERE id = :id AND ended_at IS NULL', $table),
			['id' => $sessionId, 'reason' => substr($reason, 0, 64)],
		);

		$this->revokeBoundApiTokens($sessionId);

		if ($affected > 0) {
			$action = 'revoked' === $reason ? 'impersonation_revoked' : 'impersonation_ended';
			$this->auditRecorder->record(
				summary: sprintf('Ended View As impersonation session #%d (%s)', $sessionId, $reason),
				action: $action,
				objectType: 'User',
				objectId: (int) $row['target_user_id'],
				details: [
					'session_id' => $sessionId,
					'actor_user_id' => (int) $row['actor_user_id'],
					'target_user_id' => (int) $row['target_user_id'],
					'ended_reason' => $reason,
					'revoked_by_user_id' => $revokedBy?->getId(),
				],
				siteId: (int) $row['site_id'],
				actorType: $actorType,
			);

			return true;
		}

		return false;
	}

	public function endAllForActor(int $actorUserId, string $reason = 'logout'): int
	{
		if ($actorUserId <= 0) {
			return 0;
		}

		$table = $this->tableNames->resolve('impersonation_sessions');
		/** @var list<int|string> $sessionIds */
		$sessionIds = $this->connection->fetchFirstColumn(
			sprintf('SELECT id FROM %s WHERE actor_user_id = :actorId AND ended_at IS NULL', $table),
			['actorId' => $actorUserId],
		);

		$count = 0;
		foreach ($sessionIds as $sid) {
			if ($this->endSession((int) $sid, $reason)) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Reuses a session-cached ApiToken bound to the active impersonation session
	 * when still valid, otherwise mints a fresh one (never inheriting Sudo Mode
	 * authentication proofs).
	 */
	public function getOrCreateImpersonationApiToken(
		ImpersonationContext $context,
		User $target,
		?SessionInterface $session = null,
	): ApiToken {
		if (null !== $session) {
			$cached = $session->get(self::API_TOKEN_SESSION_KEY);
			if (
				\is_array($cached) &&
				($cached['sessionId'] ?? null) === $context->sessionId &&
				\is_string($cached['token'] ?? null) &&
				'' !== $cached['token']
			) {
				$repo = $this->entityManager->getRepository(ApiToken::class);
				$existing = $repo->findOneBy([
					'tokenHash' => hash('sha256', $cached['token']),
					'impersonationSessionId' => $context->sessionId,
				]);
				if ($existing instanceof ApiToken && !$existing->isExpired()) {
					$existing->setPlainToken($cached['token']);

					return $existing;
				}
			}
		}

		$token = $this->mintBoundApiToken($context, $target);
		if (null !== $session) {
			$session->set(self::API_TOKEN_SESSION_KEY, [
				'sessionId' => $context->sessionId,
				'token' => $token->getToken(),
			]);
		}

		return $token;
	}

	/**
	 * Backwards-compatible helper delegating to {@see getOrCreateImpersonationApiToken()}.
	 */
	public function createImpersonationApiToken(ImpersonationContext $context, User $target): ApiToken
	{
		return $this->getOrCreateImpersonationApiToken($context, $target);
	}

	/**
	 * Lists active and recent impersonation sessions for super-admin oversight.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listSessions(int $limit = 50): array
	{
		$boundedLimit = max(1, min(200, $limit));
		$table = $this->tableNames->resolve('impersonation_sessions');
		/** @var list<array<string, mixed>> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, actor_user_id, target_user_id, site_id, reason, started_at, expires_at, ended_at, ended_reason, created_ip
				FROM %s
				ORDER BY started_at DESC
				LIMIT %d',
				$table,
				$boundedLimit,
			),
		);

		$userIds = [];
		foreach ($rows as $row) {
			$userIds[] = (int) $row['actor_user_id'];
			$userIds[] = (int) $row['target_user_id'];
		}
		$userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
		$usernames = [];
		if ([] !== $userIds) {
			/** @var list<User> $users */
			$users = $this->userRepository->findBy(['id' => $userIds]);
			foreach ($users as $u) {
				$usernames[(int) $u->getId()] = $u->getUsername() ?? '#'.$u->getId();
			}
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$items = [];
		foreach ($rows as $row) {
			$actorId = (int) $row['actor_user_id'];
			$targetId = (int) $row['target_user_id'];
			$expiresAt = new \DateTimeImmutable((string) $row['expires_at']);
			$endedAt = null !== $row['ended_at'] ? new \DateTimeImmutable((string) $row['ended_at']) : null;
			$active = null === $endedAt && $expiresAt > $now;

			$items[] = [
				'id' => (int) $row['id'],
				'actorUserId' => $actorId,
				'actorUsername' => $usernames[$actorId] ?? '#'.$actorId,
				'targetUserId' => $targetId,
				'targetUsername' => $usernames[$targetId] ?? '#'.$targetId,
				'siteId' => (int) $row['site_id'],
				'reason' => (string) $row['reason'],
				'startedAt' => new \DateTimeImmutable((string) $row['started_at'])->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
				'expiresAt' => $expiresAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
				'endedAt' => $endedAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
				'endedReason' => null !== $row['ended_reason'] ? (string) $row['ended_reason'] : null,
				'active' => $active,
				'createdIp' => null !== $row['created_ip'] ? (string) $row['created_ip'] : null,
			];
		}

		return $items;
	}

	public function assertGlobalSuperAdmin(User $actor): void
	{
		if (!$this->isGlobalSuperAdmin($actor)) {
			throw new \DomainException('Global ROLE_SUPER_ADMIN privileges are required to impersonate users.', 403);
		}
	}

	private function isGlobalSuperAdmin(User $actor): bool
	{
		if (!$this->siteAccessPolicy->isGlobalAdmin($actor)) {
			return false;
		}
		$globalRoles = array_values(UserRoleManager::convertEnumsToStrings($actor->getGlobalRoles()));

		return \in_array('ROLE_SUPER_ADMIN', $this->roleHierarchy->getReachableRoleNames($globalRoles), true);
	}

	private function actorHasGlobalSystemRole(User $actor): bool
	{
		$globalRoles = array_values(UserRoleManager::convertEnumsToStrings($actor->getGlobalRoles()));

		return \in_array('ROLE_SYSTEM', $this->roleHierarchy->getReachableRoleNames($globalRoles), true);
	}

	private function userHasSystemRoleAnywhere(User $user): bool
	{
		$rolesProp = $user->getProperties()->get('roles')?->getValue();
		if (!\is_array($rolesProp)) {
			return false;
		}

		$allRoles = [];
		foreach ($rolesProp as $siteRoles) {
			if (!\is_array($siteRoles)) {
				continue;
			}
			foreach ($siteRoles as $role) {
				if (\is_string($role)) {
					$allRoles[] = $role;
				}
			}
		}

		if ([] === $allRoles) {
			return false;
		}

		return \in_array('ROLE_SYSTEM', $this->roleHierarchy->getReachableRoleNames(array_values(array_unique($allRoles))), true);
	}

	private function mintBoundApiToken(ImpersonationContext $context, User $target): ApiToken
	{
		$rawToken = ApiToken::TOKEN_PREFIX.bin2hex(random_bytes(32));
		$token = new ApiToken();
		$token->setToken($rawToken);
		$token->setSiteId(0);
		$token->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$token->setUser($target);
		$token->setExpiresAt($context->expiresAt);
		$token->setImpersonationSessionId($context->sessionId);
		// Intentionally empty: impersonation tokens must NEVER inherit Sudo Mode proofs.
		$token->setAuthenticationProofs([]);

		$this->entityManager->persist($token);
		$this->entityManager->flush();

		return $token;
	}

	private function revokeBoundApiTokens(int $sessionId): void
	{
		/** @var \iikiti\CMS\Repository\Object\ApiTokenRepository $repo */
		$repo = $this->entityManager->getRepository(ApiToken::class);
		/** @var list<ApiToken> $tokens */
		$tokens = $repo->findBy(['impersonationSessionId' => $sessionId], options: ['cache' => false]);
		if ([] === $tokens) {
			return;
		}
		foreach ($tokens as $token) {
			$this->entityManager->remove($token);
		}
		$this->entityManager->flush();
	}
}
