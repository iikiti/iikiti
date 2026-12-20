<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Digest;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Notification\NotificationEmailSenderProvider;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\Mime\Address;

/**
 * Atomically claims due `notification_digest_items` via `FOR UPDATE SKIP LOCKED`,
 * skips inactive recipients, bounds retries (`MAX_ATTEMPTS = 3`), resolves
 * absolute HTTPS action URLs, and audits completed digest sends (`actorType: system`).
 */
final readonly class NotificationDigestProcessor
{
	public const int MAX_ATTEMPTS = 3;

	public function __construct(
		private Connection $connection,
		private UserRepository $users,
		private EmailSenderInterface $emailSender,
		private ?AuditRecorder $auditRecorder = null,
		private ?DatabaseTableNameResolver $tableNames = null,
		private ?SiteRepository $sites = null,
	) {
	}

	/**
	 * @return array{claimed:int, sent:int, groups:int, failed:int}
	 */
	public function processDue(int $limit = 200, ?\DateTimeImmutable $now = null): array
	{
		$nowUtc = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		$nowStr = $nowUtc->format('Y-m-d H:i:sP');
		$staleClaimBefore = $nowUtc->modify('-15 minutes')->format('Y-m-d H:i:sP');

		/** @var list<array{id:int|string, notification_id:int|string, recipient_user_id:int|string, site_id:int|string, cadence:string, title:string, body:string, action_url:?string, category:string}> $rows */
		$rows = $this->connection->transactional(function (Connection $conn) use ($nowStr, $staleClaimBefore, $limit): array {
			$sql = <<<'SQL'
					WITH due AS (
						SELECT id
						FROM notification_digest_items
						WHERE sent_at IS NULL
							AND attempt_count < :maxAttempts
							AND scheduled_for <= :now
							AND (claimed_at IS NULL OR claimed_at < :staleClaim)
						ORDER BY scheduled_for ASC, id ASC
						LIMIT :limit
						FOR UPDATE SKIP LOCKED
					),
					marked AS (
						UPDATE notification_digest_items d
						SET claimed_at = :now
						FROM due
						WHERE d.id = due.id
						RETURNING d.id, d.notification_id, d.recipient_user_id, d.site_id, d.cadence
					)
					SELECT m.id, m.notification_id, m.recipient_user_id, m.site_id, m.cadence,
						n.title, n.body, n.action_url, n.category
					FROM marked m
					INNER JOIN notifications n ON n.id = m.notification_id
					ORDER BY m.recipient_user_id ASC, m.site_id ASC, m.cadence ASC, m.id ASC
				SQL;

			return $conn->fetchAllAssociative(
				null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql,
				[
					'now' => $nowStr,
					'staleClaim' => $staleClaimBefore,
					'maxAttempts' => self::MAX_ATTEMPTS,
					'limit' => max(1, min(1000, $limit)),
				],
				[
					'maxAttempts' => \Doctrine\DBAL\ParameterType::INTEGER,
					'limit' => \Doctrine\DBAL\ParameterType::INTEGER,
				],
			);
		});

		if ([] === $rows) {
			return ['claimed' => 0, 'sent' => 0, 'groups' => 0, 'failed' => 0];
		}

		$groups = [];
		$userIds = [];
		$siteIds = [];
		foreach ($rows as $row) {
			$userId = (int) $row['recipient_user_id'];
			$siteId = (int) $row['site_id'];
			$cadence = $row['cadence'];
			$groupKey = $userId.':'.$siteId.':'.$cadence;
			$groups[$groupKey]['userId'] = $userId;
			$groups[$groupKey]['siteId'] = $siteId;
			$groups[$groupKey]['cadence'] = $cadence;
			$groups[$groupKey]['items'][] = $row;
			$userIds[$userId] = $userId;
			if ($siteId > 0) {
				$siteIds[$siteId] = $siteId;
			}
		}

		$usersById = [];
		foreach ($this->users->findBy(['id' => array_values($userIds)]) as $u) {
			if (null !== $u->getId()) {
				$usersById[(int) $u->getId()] = $u;
			}
		}

		$siteDomains = [];
		if ([] !== $siteIds && null !== $this->sites) {
			foreach ($this->sites->findBy(['id' => array_values($siteIds)]) as $site) {
				if (null !== $site->getId()) {
					foreach ($site->getProperties() as $prop) {
						if (Site::DOMAIN_PROPERTY_KEY === $prop->getName() && !$prop->isSecret() && is_scalar($prop->getValue())) {
							$domain = trim((string) $prop->getValue());
							if ('' !== $domain) {
								$siteDomains[(int) $site->getId()] = $domain;
							}
							break;
						}
					}
				}
			}
		}

		$sentCount = 0;
		$failedCount = 0;
		$groupCount = 0;
		$sentAtStr = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');

		foreach ($groups as $group) {
			$user = $usersById[$group['userId']] ?? null;
			$digestIds = array_map(static fn (array $r): int => (int) $r['id'], $group['items']);

			// Skip inactive/deleted users cleanly so they never receive digests.
			if (null === $user || !$user->isActive()) {
				$this->markSent($digestIds, $sentAtStr);
				continue;
			}

			$email = $this->resolvePrimaryEmail($user);
			if (null === $email) {
				$this->markSent($digestIds, $sentAtStr);
				continue;
			}

			$domain = $siteDomains[$group['siteId']] ?? null;
			$count = count($group['items']);
			$cadenceLabel = ucfirst($group['cadence']);
			$subject = sprintf('Your %s notification digest (%d)', $cadenceLabel, $count);
			$htmlParts = ['<h2>'.htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</h2><ul>'];
			$textParts = [$subject, ''];
			$contextItems = [];

			foreach ($group['items'] as $item) {
				$t = htmlspecialchars($item['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
				$b = htmlspecialchars($item['body'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
				$safeUrl = $this->resolveSafeEmailUrl($item['action_url'], $domain);
				$link = null !== $safeUrl ?
					' — <a href="'.htmlspecialchars($safeUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">Open</a>' :
					'';
				$htmlParts[] = '<li><strong>'.$t.'</strong>: '.$b.$link.'</li>';
				$textParts[] = '- '.$item['title'].': '.$item['body'].(null !== $safeUrl ? ' ('.$safeUrl.')' : '');
				$contextItems[] = [
					'title' => $item['title'],
					'body' => $item['body'],
					'actionUrl' => $safeUrl,
					'category' => $item['category'],
				];
			}
			$htmlParts[] = '</ul>';

			try {
				$result = $this->emailSender->send(new OutboundEmail(
					senderKey: NotificationEmailSenderProvider::DIGEST,
					siteId: $group['siteId'],
					recipients: [new Address($email)],
					context: [
						'cadence' => $group['cadence'],
						'count' => $count,
						'items' => $contextItems,
					],
					locale: $user->getPreferredLocale()?->getTag(),
					subjectOverride: $subject,
					htmlOverride: implode('', $htmlParts),
					textOverride: implode("\n", $textParts),
				));

				if ($result->isOk()) {
					$this->markSent($digestIds, $sentAtStr);
					$sentCount += $count;
					++$groupCount;
					$this->auditRecorder?->record(
						summary: sprintf('Sent %s notification digest (%d items) to user #%d', $group['cadence'], $count, $group['userId']),
						action: 'notification_digest_sent',
						objectType: 'User',
						objectId: $group['userId'],
						siteId: $group['siteId'],
						actorType: 'system',
					);
				} else {
					$this->recordFailure($digestIds, $result->error ?? 'send_failed');
					$failedCount += $count;
				}
			} catch (\Throwable $e) {
				$this->recordFailure($digestIds, mb_substr($e->getMessage(), 0, 500));
				$failedCount += $count;
			}
		}

		return ['claimed' => count($rows), 'sent' => $sentCount, 'groups' => $groupCount, 'failed' => $failedCount];
	}

	/**
	 * @param list<int> $ids
	 */
	private function markSent(array $ids, string $sentAtStr): void
	{
		if ([] === $ids) {
			return;
		}
		$sql = 'UPDATE notification_digest_items SET sent_at = :sentAt, last_error = NULL WHERE id IN (:ids)';
		$this->connection->executeStatement(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql,
			['sentAt' => $sentAtStr, 'ids' => $ids],
			['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
		);
	}

	/**
	 * @param list<int> $ids
	 */
	private function recordFailure(array $ids, string $error): void
	{
		if ([] === $ids) {
			return;
		}
		$sql = 'UPDATE notification_digest_items SET attempt_count = attempt_count + 1, last_error = :error, claimed_at = NULL WHERE id IN (:ids)';
		$this->connection->executeStatement(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql,
			['error' => mb_substr($error, 0, 500), 'ids' => $ids],
			['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
		);
	}

	private function resolveSafeEmailUrl(?string $raw, ?string $siteDomain): ?string
	{
		if (null === $raw || '' === trim($raw)) {
			return null;
		}
		$trimmed = trim($raw);
		if (UriHelper::isSafeInternalPath($trimmed) && null !== $siteDomain && '' !== $siteDomain) {
			$prefix = str_starts_with($siteDomain, 'http://') || str_starts_with($siteDomain, 'https://') ?
				rtrim($siteDomain, '/') :
				'https://'.rtrim($siteDomain, '/');
			$trimmed = $prefix.$trimmed;
		}

		return UriHelper::sanitizeWebUrl($trimmed, ['http', 'https'], allowRootRelative: false);
	}

	private function resolvePrimaryEmail(User $user): ?string
	{
		$emails = $user->getEmails();
		if (!is_array($emails)) {
			return null;
		}
		foreach ($emails as $email) {
			$trimmed = trim($email);
			if ('' !== $trimmed && false !== filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
				return $trimmed;
			}
		}

		return null;
	}
}
