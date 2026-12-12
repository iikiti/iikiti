<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

use iikiti\CMS\Entity\Object\DeliveryToken;
use iikiti\CMS\Repository\Object\DeliveryTokenRepository;

/**
 * Surfaces non-revoked Headless Delivery API tokens that are expired or expiring soon.
 * Never exposes token hashes.
 */
final readonly class DeliveryTokenExpiryAlertProvider implements OpsHealthAlertProviderInterface
{
	public function __construct(
		private DeliveryTokenRepository $tokens,
	) {
	}

	#[\Override]
	public function getProviderKey(): string
	{
		return 'core.delivery_tokens';
	}

	#[\Override]
	public function collect(int $windowDays, \DateTimeImmutable $now): iterable
	{
		$horizon = $now->modify(sprintf('+%d days', $windowDays));
		$recentExpiredCutoff = $now->modify('-30 days');
		$all = $this->tokens->findBy([], null, 500, null, ['filterBySite' => false]);

		$alerts = [];
		foreach ($all as $token) {
			if ($token->isRevoked()) {
				continue;
			}
			$expiresAt = $token->getExpiresAt();
			if (null === $expiresAt || $expiresAt > $horizon || $expiresAt < $recentExpiredCutoff) {
				continue;
			}

			$isExpired = $expiresAt <= $now;
			$daysRemaining = (int) floor(($expiresAt->getTimestamp() - $now->getTimestamp()) / 86400);
			$severity = ($isExpired || $daysRemaining <= 3) ? OpsHealthAlert::SEVERITY_CRITICAL : OpsHealthAlert::SEVERITY_WARNING;
			$label = '' !== $token->getLabel() ? $token->getLabel() : ('Token #'.$token->getId());

			$alerts[] = new OpsHealthAlert(
				id: 'delivery_token:'.(string) $token->getId(),
				category: 'api_key',
				severity: $severity,
				title: $isExpired ? sprintf('Expired Delivery token "%s"', $label) : sprintf('Delivery token "%s" expiring soon', $label),
				summary: $isExpired ?
					sprintf('Delivery token "%s" (site #%s) expired on %s.', $label, (string) $token->getSiteId(), $expiresAt->format('Y-m-d H:i').' UTC') :
					sprintf('Delivery token "%s" (site #%s) expires in %d day(s).', $label, (string) $token->getSiteId(), max(0, $daysRemaining)),
				resourceType: 'delivery_token',
				resourceId: $token->getId(),
				siteId: $token->getSiteId(),
				expiresAt: $expiresAt,
				actionPath: '/sites',
				metadata: ['label' => $label],
			);
		}

		return $alerts;
	}
}
