<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use Psr\Log\LoggerInterface;

final readonly class SenderPolicyResolver
{
	public function __construct(
		private CommunicationsSettings $settings,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * @return array{allowed: bool, reason: ?string, templateId: ?int}
	 */
	public function evaluate(int $siteId, EmailSenderDescriptor $descriptor, string $recipientHash): array
	{
		$policy = $this->settings->getSenderPolicy($siteId, $descriptor->key);

		if (!$descriptor->critical && !$policy['enabled']) {
			return ['allowed' => false, 'reason' => 'sender_disabled', 'templateId' => $policy['templateId']];
		}

		$suppressionReason = $this->findSuppressionReason($siteId, $recipientHash);
		if (null !== $suppressionReason) {
			if ($descriptor->critical || EmailCategory::Security === $descriptor->category) {
				$this->logger?->warning('Sending critical/security email to suppressed recipient.', [
					'senderKey' => $descriptor->key,
					'siteId' => $siteId,
					'reason' => $suppressionReason,
				]);

				return ['allowed' => true, 'reason' => null, 'templateId' => $policy['templateId']];
			}

			if (EmailCategory::Marketing === $descriptor->category) {
				return ['allowed' => false, 'reason' => 'suppressed:'.$suppressionReason, 'templateId' => $policy['templateId']];
			}

			if (in_array($suppressionReason, ['bounce_hard', 'complaint'], true)) {
				return ['allowed' => false, 'reason' => 'suppressed:'.$suppressionReason, 'templateId' => $policy['templateId']];
			}
		}

		return ['allowed' => true, 'reason' => null, 'templateId' => $policy['templateId']];
	}

	private function findSuppressionReason(int $siteId, string $emailHash): ?string
	{
		$table = $this->tableNames->resolve('comm_suppressions');
		$reason = $this->connection->fetchOne(
			sprintf('SELECT reason FROM %s WHERE site_id = :siteId AND email_hash = :hash AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1', $table),
			['siteId' => $siteId, 'hash' => $emailHash],
		);

		return is_string($reason) && '' !== $reason ? $reason : null;
	}
}
