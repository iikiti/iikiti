<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;

/**
 * Surfaces Connected Accounts with expired/error status or expiring OAuth tokens.
 */
final readonly class ConnectedAccountAlertProvider implements OpsHealthAlertProviderInterface
{
	public function __construct(
		private ConnectedAccountRepository $accounts,
	) {
	}

	#[\Override]
	public function getProviderKey(): string
	{
		return 'core.connected_accounts';
	}

	#[\Override]
	public function collect(int $windowDays, \DateTimeImmutable $now): iterable
	{
		$horizon = $now->modify(sprintf('+%d days', $windowDays));
		/** @var list<ConnectedAccount> $rows */
		$rows = $this->accounts->createQueryBuilder('a')->
			where('a.status IN (:badStatuses)')->
			orWhere('a.tokenExpiresAt IS NOT NULL AND a.tokenExpiresAt <= :horizon')->
			setParameter('badStatuses', [ConnectedAccount::STATUS_EXPIRED, ConnectedAccount::STATUS_ERROR])->
			setParameter('horizon', $horizon)->
			setMaxResults(100)->
			getQuery()->
			getResult();

		$alerts = [];
		foreach ($rows as $account) {
			$status = $account->getStatus();
			$expiresAt = $account->getTokenExpiresAt();
			$isExpired = ConnectedAccount::STATUS_EXPIRED === $status || (null !== $expiresAt && $expiresAt <= $now);
			$isError = ConnectedAccount::STATUS_ERROR === $status;
			$label = '' !== $account->getLabel() ? $account->getLabel() : sprintf('%s (#%s)', $account->getProvider(), (string) $account->getId());

			$severity = ($isExpired || $isError) ? OpsHealthAlert::SEVERITY_CRITICAL : OpsHealthAlert::SEVERITY_WARNING;
			$title = match (true) {
				$isError => sprintf('Connected account "%s" in error state', $label),
				$isExpired => sprintf('Connected account "%s" token expired', $label),
				default => sprintf('Connected account "%s" token expiring soon', $label),
			};

			$daysRemaining = null !== $expiresAt ? (int) floor(($expiresAt->getTimestamp() - $now->getTimestamp()) / 86400) : null;
			$summary = match (true) {
				$isError => sprintf('Provider "%s" account "%s" requires re-authentication or credential repair.', $account->getProvider(), $label),
				$isExpired => sprintf('Provider "%s" token for "%s" has expired.', $account->getProvider(), $label),
				default => sprintf('Provider "%s" token for "%s" expires in %d day(s).', $account->getProvider(), $label, max(0, (int) $daysRemaining)),
			};

			$alerts[] = new OpsHealthAlert(
				id: 'connected_account:'.(string) $account->getId(),
				category: 'secret',
				severity: $severity,
				title: $title,
				summary: $summary,
				resourceType: 'connected_account',
				resourceId: $account->getId(),
				siteId: 0,
				expiresAt: $expiresAt,
				actionPath: '/connected-accounts',
				metadata: [
					'provider' => $account->getProvider(),
					'status' => $status,
				],
			);
		}

		return $alerts;
	}
}
