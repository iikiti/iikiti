<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\Scheduler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceTax\Entity\TaxSourceConfig;
use iikiti\Extension\EcommerceTax\Message\SyncTaxRatesMessage;
use iikiti\Extension\EcommerceTax\Service\TaxRateSyncService;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('6 hours', schedule: 'default')]
final class TaxRateUpdateCheckTask
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly TaxRateSyncService $syncService,
		private readonly MessageBusInterface $messageBus,
	) {
	}

	public function __invoke(): void
	{
		/** @var list<TaxSourceConfig> $configs */
		$configs = $this->entityManager->getRepository(TaxSourceConfig::class)->findBy(['enabled' => true]);
		foreach ($configs as $config) {
			try {
				$result = $this->syncService->checkForUpdates($config);
				if ($result->hasUpdate) {
					$this->messageBus->dispatch(new SyncTaxRatesMessage($config->getSiteId(), $config->getSourceCode()));
				}
			} catch (\Throwable $e) {
				$config->setLastCheckedAt(new \DateTimeImmutable());
				$config->setLastStatus('error');
				$config->setLastError($e->getMessage());
				$this->entityManager->flush();
			}
		}
	}
}
