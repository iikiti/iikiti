<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Scheduler;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Security\UserGroupMembershipService;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Daily cleanup revoking `account_type:<id>` UserGroup memberships for expired
 * time-boxed AccountTypeAssignments so CMS paywalls/sections stay synchronized.
 * (Pricing already fails closed immediately at expires_at.).
 */
#[AsCronTask('0 3 * * *', jitter: 60)]
final readonly class CleanupExpiredAccountTypeAssignmentsTask
{
	public function __construct(
		private Connection $connection,
		private UserGroupMembershipService $groupMembershipService,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function __invoke(): void
	{
		$qSchema = $this->connection->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($this->connection));
		/** @var list<array{id: int|string}> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id FROM %s.ecommerce_account_type_assignments WHERE expires_at IS NOT NULL AND expires_at <= NOW() ORDER BY id ASC LIMIT 200',
				$qSchema,
			),
		);

		foreach ($rows as $row) {
			$assignmentId = (int) $row['id'];
			$deleted = $this->connection->transactional(function (Connection $conn) use ($qSchema, $assignmentId): ?array {
				/** @var array{id: int|string, site_id: int|string, user_id: int|string, account_type_id: int|string}|false $locked */
				$locked = $conn->fetchAssociative(
					sprintf(
						'SELECT id, site_id, user_id, account_type_id FROM %s.ecommerce_account_type_assignments WHERE id = :id AND expires_at IS NOT NULL AND expires_at <= NOW() FOR UPDATE SKIP LOCKED',
						$qSchema,
					),
					['id' => $assignmentId],
				);
				if (false === $locked) {
					return null;
				}
				$affected = $conn->executeStatement(
					sprintf(
						'DELETE FROM %s.ecommerce_account_type_assignments WHERE id = :id AND expires_at IS NOT NULL AND expires_at <= NOW()',
						$qSchema,
					),
					['id' => $assignmentId],
				);
				if (1 !== $affected) {
					return null;
				}

				return [
					'id' => (int) $locked['id'],
					'site_id' => (int) $locked['site_id'],
					'user_id' => (int) $locked['user_id'],
					'account_type_id' => (int) $locked['account_type_id'],
				];
			});

			if (null === $deleted) {
				continue;
			}

			$siteId = $deleted['site_id'];
			$userId = $deleted['user_id'];
			$accountTypeId = $deleted['account_type_id'];
			$this->groupMembershipService->reconcileSourceMemberships(
				UserGroupMembershipService::accountTypeSourceKey($accountTypeId),
				$userId,
				[],
				actorType: 'system',
				siteId: $siteId,
			);
			$this->auditRecorder->record(
				summary: sprintf('Expired account type assignment %d revoked for user %d', $accountTypeId, $userId),
				action: 'ecom_account_assigned',
				objectType: 'ecommerce_account_type_assignments',
				objectId: $deleted['id'],
				actorType: 'system',
				siteId: $siteId,
			);
		}
	}
}
