<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors\Task;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Connectors\AccountingSyncConnectorInterface;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorRegistry;
use iikiti\CMS\Connectors\CrmSyncConnectorInterface;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '15 minutes')]
final readonly class ConnectorPeriodicSyncTask
{
	public function __construct(
		private ConnectorRegistry $connectors,
		private ConnectorBindingRepository $bindings,
		private ConnectedAccountRepository $accounts,
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private EntityManagerInterface $entityManager,
	) {
	}

	public function __invoke(?int $siteId = null, ?string $pluginSlug = null): int
	{
		$count = 0;
		foreach ($this->bindings->findAllEnabledInbound($siteId, $pluginSlug) as $binding) {
			if (!$this->connectors->has($binding->getConnectorKey())) {
				continue;
			}
			$site = $this->sites->find($binding->getSiteId());
			if (!$site instanceof Site || !$this->activationChecker->isActiveForSite($binding->getPluginSlug(), $site)) {
				continue;
			}
			$account = $this->accounts->find($binding->getConnectedAccountId());
			if (!$account instanceof ConnectedAccount) {
				continue;
			}

			$connector = $this->connectors->get($binding->getConnectorKey());
			$since = $binding->getLastSyncAt();
			try {
				$summary = match (true) {
					$connector instanceof CrmSyncConnectorInterface => $connector->pollInboundChanges($binding, $account, $since),
					$connector instanceof AccountingSyncConnectorInterface => $connector->pollInboundChanges($binding, $account, $since),
					default => null,
				};
				if (null === $summary) {
					continue;
				}
				$binding->recordSyncResult(
					0 === $summary->errors ? 'succeeded' : 'failed',
					null !== $summary->lastError ? ConnectorErrorSanitizer::sanitize($summary->lastError) : null,
				);
				++$count;
			} catch (\Throwable $e) {
				$binding->recordSyncResult('failed', ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Periodic sync failed.'));
				++$count;
			}
		}
		if ($count > 0) {
			$this->entityManager->flush();
		}

		return $count;
	}
}
