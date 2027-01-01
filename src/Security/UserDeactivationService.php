<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\ControlPlane\Auth\ControlPlaneSessionRevocationDispatcher;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Event\UserDeactivatedEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Core account lifecycle business logic for deactivating/reactivating users
 * and immediately revoking active sessions and API tokens.
 */
class UserDeactivationService
{
	/** @var list<string> */
	private const array PROTECTED_SUPER_ROLES = ['ROLE_SUPER_ADMIN', 'ROLE_SYSTEM'];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ApiTokenManager $apiTokenManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly ?ControlPlaneSessionRevocationDispatcher $runtimeRevocationDispatcher = null,
	) {
	}

	/**
	 * Deactivates a user account, increments credentials_version (killing active
	 * sessions on next request), revokes all API tokens, and emits an audit event.
	 *
	 * Participates in an active outer transaction if one is already open;
	 * otherwise wraps in its own transaction.
	 *
	 * @throws \DomainException when attempting to deactivate the last active super admin / system user
	 */
	public function deactivate(
		User $user,
		string $source,
		?int $siteIdForAudit = null,
		?string $actorType = null,
	): void {
		$inOuterTx = $this->entityManager->getConnection()->isTransactionActive();
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$work = function () use ($user, $source, $now): void {
			if ($this->isLastActiveSuperAdmin($user)) {
				throw new \DomainException('Cannot deactivate the last active ROLE_SUPER_ADMIN or ROLE_SYSTEM account.');
			}

			$user->setAccountStatus(User::ACCOUNT_STATUS_DEACTIVATED);
			$user->setDeactivatedAt($now);
			$user->setDeactivationSource($source);
			$user->incrementCredentialsVersion();
			$this->apiTokenManager->revokeForUser($user, 'deactivation');
			$this->entityManager->flush();
		};

		if ($inOuterTx) {
			$work();
		} else {
			$this->entityManager->wrapInTransaction($work);
			$this->eventDispatcher->dispatch(new UserDeactivatedEvent($user, $source, $siteIdForAudit));
		}

		$this->runtimeRevocationDispatcher?->dispatchForUser($user, $source);

		$this->auditRecorder->record(
			summary: sprintf('Deactivated user "%s" (source: %s)', (string) $user->getUsername(), $source),
			action: 'user_deactivated',
			objectType: 'User',
			objectId: $user->getId(),
			details: [
				'user_id' => $user->getId(),
				'source' => $source,
				'credentials_version' => $user->getCredentialsVersion(),
			],
			actorType: $actorType ?? 'user',
			siteId: $siteIdForAudit,
			flush: !$inOuterTx,
		);
	}

	/**
	 * Reactivates a previously deactivated user account.
	 */
	public function reactivate(
		User $user,
		string $source,
		?int $siteIdForAudit = null,
		?string $actorType = null,
	): void {
		$inOuterTx = $this->entityManager->getConnection()->isTransactionActive();

		$work = function () use ($user): void {
			$user->setAccountStatus(User::ACCOUNT_STATUS_ACTIVE);
			$user->setDeactivatedAt(null);
			$user->setDeactivationSource(null);
			$this->entityManager->flush();
		};

		if ($inOuterTx) {
			$work();
		} else {
			$this->entityManager->wrapInTransaction($work);
		}

		$this->auditRecorder->record(
			summary: sprintf('Reactivated user "%s" (source: %s)', (string) $user->getUsername(), $source),
			action: 'user_reactivated',
			objectType: 'User',
			objectId: $user->getId(),
			details: [
				'user_id' => $user->getId(),
				'source' => $source,
			],
			actorType: $actorType ?? 'user',
			siteId: $siteIdForAudit,
			flush: !$inOuterTx,
		);
	}

	/**
	 * Forces immediate session and API token invalidation without changing account status.
	 */
	public function revokeSessions(
		User $user,
		string $reason,
		?int $siteIdForAudit = null,
		?string $actorType = null,
	): void {
		$inOuterTx = $this->entityManager->getConnection()->isTransactionActive();

		$work = function () use ($user, $reason): void {
			$user->incrementCredentialsVersion();
			$this->apiTokenManager->revokeForUser($user, $reason);
			$this->entityManager->flush();
		};

		if ($inOuterTx) {
			$work();
		} else {
			$this->entityManager->wrapInTransaction($work);
		}

		$this->auditRecorder->record(
			summary: sprintf('Revoked sessions and API tokens for user "%s" (%s)', (string) $user->getUsername(), $reason),
			action: 'user_sessions_revoked',
			objectType: 'User',
			objectId: $user->getId(),
			details: [
				'user_id' => $user->getId(),
				'reason' => $reason,
				'credentials_version' => $user->getCredentialsVersion(),
			],
			actorType: $actorType ?? 'user',
			siteId: $siteIdForAudit,
			flush: !$inOuterTx,
		);
	}

	/**
	 * Checks via a bounded LIMIT 1 DBAL query whether deactivating $user or
	 * removing its protected super roles would leave zero active
	 * ROLE_SUPER_ADMIN / ROLE_SYSTEM accounts.
	 */
	public function isLastActiveSuperAdmin(User $user): bool
	{
		if (!$this->hasProtectedSuperRole($user)) {
			return false;
		}

		$targetId = (int) ($user->getId() ?? 0);
		$table = $this->tableNames->resolve('object_properties');
		$conn = $this->entityManager->getConnection();

		$otherActive = $conn->fetchOne(
			sprintf(
				"SELECT 1 FROM %s r
				WHERE r.name = 'roles'
					AND r.object_id != :targetId
					AND jsonb_typeof(r.value::jsonb) = 'object'
					AND jsonb_typeof(r.value::jsonb -> '0') = 'array'
					AND (r.value::jsonb -> '0') ?| ARRAY['ROLE_SUPER_ADMIN', 'ROLE_SYSTEM']
					AND NOT EXISTS (
						SELECT 1 FROM %s s
						WHERE s.object_id = r.object_id
							AND s.name = 'account_status'
							AND s.value::jsonb = '\"deactivated\"'::jsonb
					)
				LIMIT 1",
				$table,
				$table,
			),
			['targetId' => $targetId],
		);

		return false === $otherActive;
	}

	private function hasProtectedSuperRole(User $user): bool
	{
		$rolesValue = $user->getProperties()->get('roles')?->getValue();
		$globalRoles = \is_array($rolesValue) && \is_array($rolesValue[0] ?? null) ? $rolesValue[0] : [];
		foreach (self::PROTECTED_SUPER_ROLES as $role) {
			if (\in_array($role, $globalRoles, true)) {
				return true;
			}
		}

		return false;
	}
}
