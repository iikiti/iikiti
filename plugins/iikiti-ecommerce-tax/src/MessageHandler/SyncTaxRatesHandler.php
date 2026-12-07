<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTax\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceTax\Entity\TaxSourceConfig;
use iikiti\Extension\EcommerceTax\Message\SyncTaxRatesMessage;
use iikiti\Extension\EcommerceTax\Service\TaxRateSyncService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class SyncTaxRatesHandler
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly TaxRateSyncService $syncService,
	) {
	}

	public function __invoke(SyncTaxRatesMessage $message): void
	{
		/** @var TaxSourceConfig|null $config */
		$config = $this->entityManager->getRepository(TaxSourceConfig::class)->findOneBy([
			'siteId' => $message->siteId,
			'sourceCode' => $message->sourceCode,
			'enabled' => true,
		]);
		if (null === $config) {
			return;
		}

		$this->syncService->syncSource($config, null, 'system');
	}
}
