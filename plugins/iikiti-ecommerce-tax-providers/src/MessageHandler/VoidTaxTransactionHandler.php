<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxVoidRequest;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxProviderConfig;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxTransactionRecord;
use iikiti\Extension\EcommerceTaxProviders\Message\VoidTaxTransactionMessage;
use iikiti\Extension\EcommerceTaxProviders\Service\LiveTaxAdapterRegistry;
use iikiti\Extension\EcommerceTaxProviders\Service\TaxProviderCredentialResolver;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class VoidTaxTransactionHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private LiveTaxAdapterRegistry $adapterRegistry,
		private TaxProviderCredentialResolver $credentialResolver,
		private AuditRecorder $auditRecorder,
	) {
	}

	public function __invoke(VoidTaxTransactionMessage $message): void
	{
		// Look up the order's committed tax record regardless of whether the site later switched providers.
		$record = $this->entityManager->getRepository(TaxTransactionRecord::class)->findOneBy([
			'siteId' => $message->siteId,
			'orderId' => $message->orderId,
		], ['id' => 'DESC']);
		if (!$record instanceof TaxTransactionRecord) {
			return;
		}
		if (null === $record->getExternalTransactionId() || TaxTransactionRecord::STATE_VOIDED === $record->getState() || TaxTransactionRecord::STATE_REFUNDED === $record->getState()) {
			return;
		}

		$site = $this->credentialResolver->loadSite($message->siteId);
		$adapter = $this->adapterRegistry->get($record->getProviderCode(), $site);
		if (null === $adapter) {
			return;
		}
		$config = $this->entityManager->getRepository(TaxProviderConfig::class)->findOneBy(['siteId' => $message->siteId]);
		$env = $config instanceof TaxProviderConfig ? $config->getEnvironment() : TaxProviderConfig::ENV_SANDBOX;
		$options = $config instanceof TaxProviderConfig ? $config->getProviderOptionsJson() : [];

		$credentials = $this->credentialResolver->resolve($message->siteId, $adapter->getProviderCode(), $env);
		$ok = $adapter->voidOrRefund(
			new LiveTaxVoidRequest(
				siteId: $message->siteId,
				orderId: $message->orderId,
				orderNumber: $record->getOrderNumber(),
				externalTransactionId: $record->getExternalTransactionId(),
				currencyCode: $record->getCurrencyCode(),
				refundAmountMinor: $message->refundAmountMinor,
				reason: $message->reason,
				providerOptions: $options,
			),
			$credentials,
		);

		if ($ok) {
			$newState = null !== $message->refundAmountMinor ?
				TaxTransactionRecord::STATE_PARTIALLY_REFUNDED :
				('refunded' === $message->reason ? TaxTransactionRecord::STATE_REFUNDED : TaxTransactionRecord::STATE_VOIDED);
			$record->setState($newState);
			$record->setLastError(null);
			$this->entityManager->flush();

			$this->auditRecorder->record(
				summary: sprintf('Updated tax transaction for order %s to %s', $record->getOrderNumber(), $newState),
				action: 'tax_transaction_voided',
				objectType: 'ecommerce_tax_transactions',
				objectId: $record->getId(),
				actorType: 'system',
				siteId: $message->siteId,
			);
		} else {
			$record->setLastError('Void/refund request rejected by provider.');
			$this->entityManager->flush();
		}
	}
}
