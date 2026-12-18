<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

use iikiti\CMS\Entity\Object\ApiToken;
use iikiti\CMS\Repository\Object\ApiTokenRepository;

/**
 * Surfaces user API tokens that are expired or expiring within the warning window.
 * Never exposes token hashes or raw token values.
 */
final readonly class ApiTokenExpiryAlertProvider implements OpsHealthAlertProviderInterface
{
	public function __construct(
		private ApiTokenRepository $tokens,
	) {
	}

	#[\Override]
	public function getProviderKey(): string
	{
		return 'core.api_tokens';
	}

	#[\Override]
	public function collect(int $windowDays, \DateTimeImmutable $now): iterable
	{
		$horizon = $now->modify(sprintf('+%d days', $windowDays));
		$recentExpiredCutoff = $now->modify('-30 days');

		/** @var list<ApiToken> $rows */
		$rows = $this->tokens->createQueryBuilder('t')->
			leftJoin('t.user', 'u')->
			addSelect('u')->
			where('t.expiresAt IS NOT NULL')->
			andWhere('t.expiresAt <= :horizon')->
			andWhere('t.expiresAt >= :cutoff')->
			setParameter('horizon', $horizon)->
			setParameter('cutoff', $recentExpiredCutoff)->
			orderBy('t.expiresAt', \SortDirection::Ascending)->
			setMaxResults(100)->
			getQuery()->
			getResult();

		$alerts = [];
		foreach ($rows as $token) {
			$expiresAt = $token->getExpiresAt();
			if (!$expiresAt instanceof \DateTimeImmutable) {
				continue;
			}

			$isExpired = $expiresAt <= $now;
			$daysRemaining = (int) floor(($expiresAt->getTimestamp() - $now->getTimestamp()) / 86400);
			$severity = ($isExpired || $daysRemaining <= 3) ? OpsHealthAlert::SEVERITY_CRITICAL : OpsHealthAlert::SEVERITY_WARNING;

			try {
				$username = $token->getUser()->getUsername();
				$ownerLabel = null !== $username ? $username : ('User #'.$token->getUser()->getId());
			} catch (\Throwable) {
				$ownerLabel = 'Unknown user';
			}

			$alerts[] = new OpsHealthAlert(
				id: 'api_token:'.(string) $token->getId(),
				category: 'api_key',
				severity: $severity,
				title: $isExpired ? sprintf('Expired API token (#%s)', (string) $token->getId()) : sprintf('API token expiring soon (#%s)', (string) $token->getId()),
				summary: $isExpired ?
					sprintf('API token for %s expired on %s.', $ownerLabel, $expiresAt->format('Y-m-d H:i').' UTC') :
					sprintf('API token for %s expires in %d day(s) (%s).', $ownerLabel, max(0, $daysRemaining), $expiresAt->format('Y-m-d H:i').' UTC'),
				resourceType: 'api_token',
				resourceId: $token->getId(),
				siteId: 0,
				expiresAt: $expiresAt,
				actionPath: '/users',
				metadata: ['owner' => $ownerLabel],
			);
		}

		return $alerts;
	}
}
