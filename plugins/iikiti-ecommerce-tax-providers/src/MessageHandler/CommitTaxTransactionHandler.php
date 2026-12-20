<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxCommitRequest;
use iikiti\Extension\EcommerceTaxProviders\Contract\LiveTaxLineItem;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxProviderConfig;
use iikiti\Extension\EcommerceTaxProviders\Entity\TaxTransactionRecord;
use iikiti\Extension\EcommerceTaxProviders\Message\CommitTaxTransactionMessage;
use iikiti\Extension\EcommerceTaxProviders\Pipeline\TaxProvidersPipelineProvider;
use iikiti\Extension\EcommerceTaxProviders\Service\LiveTaxAdapterRegistry;
use iikiti\Extension\EcommerceTaxProviders\Service\TaxProviderCredentialResolver;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class CommitTaxTransactionHandler
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private LiveTaxAdapterRegistry $adapterRegistry,
		private TaxProviderCredentialResolver $credentialResolver,
		private AuditRecorder $auditRecorder,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function __invoke(CommitTaxTransactionMessage $message): void
	{
		$config = $this->entityManager->getRepository(TaxProviderConfig::class)->findOneBy(['siteId' => $message->siteId]);
		if (!$config instanceof TaxProviderConfig || !$config->isEnabled() || !$config->shouldCommitTransactions() || 'none' === $config->getProviderCode()) {
			return;
		}

		$site = $this->credentialResolver->loadSite($message->siteId);
		$adapter = $this->adapterRegistry->get($config->getProviderCode(), $site);
		if (null === $adapter) {
			return;
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$orderRow = $conn->fetchAssociative(
			sprintf('SELECT id, order_number, currency_code, shipping_address_json, tax_calculation_ref, tax_provider_code, vat_reverse_charge, customer_vat_id FROM %s.ecommerce_orders WHERE id = :id AND site_id = :siteId', $qSchema),
			['id' => $message->orderId, 'siteId' => $message->siteId],
		);
		if (false === $orderRow) {
			return;
		}
		$orderProvider = is_string($orderRow['tax_provider_code'] ?? null) ? $orderRow['tax_provider_code'] : null;
		if (null === $orderProvider || $orderProvider !== $adapter->getProviderCode()) {
			return;
		}

		$rawTax = $conn->fetchOne(
			sprintf("SELECT COALESCE(SUM(amount_minor), 0) FROM %s.ecommerce_order_adjustments WHERE order_id = :orderId AND type = 'tax'", $qSchema),
			['orderId' => $message->orderId],
		);
		$taxTotalMinor = is_numeric($rawTax) ? (int) $rawTax : 0;
		$rawShipping = $conn->fetchOne(
			sprintf("SELECT COALESCE(SUM(amount_minor), 0) FROM %s.ecommerce_order_adjustments WHERE order_id = :orderId AND type = 'shipping'", $qSchema),
			['orderId' => $message->orderId],
		);
		$shippingMinor = is_numeric($rawShipping) ? max(0, (int) $rawShipping) : 0;
		$rawDiscount = $conn->fetchOne(
			sprintf('SELECT COALESCE(SUM(ABS(amount_minor)), 0) FROM %s.ecommerce_order_adjustments WHERE order_id = :orderId AND amount_minor < 0', $qSchema),
			['orderId' => $message->orderId],
		);
		$discountMinor = is_numeric($rawDiscount) ? max(0, (int) $rawDiscount) : 0;

		$itemRows = $conn->fetchAllAssociative(
			sprintf('SELECT sku, title, quantity, total_minor FROM %s.ecommerce_order_items WHERE order_id = :orderId ORDER BY id ASC', $qSchema),
			['orderId' => $message->orderId],
		);
		$lineItems = [];
		$subtotalMinor = 0;
		foreach ($itemRows as $row) {
			$lineMinor = max(0, (int) ($row['total_minor'] ?? 0));
			$subtotalMinor += $lineMinor;
			$lineItems[] = new LiveTaxLineItem(
				reference: (string) ($row['sku'] ?? 'ITEM'),
				quantity: max(1, (int) ($row['quantity'] ?? 1)),
				amountMinor: $lineMinor,
				description: is_string($row['title'] ?? null) ? $row['title'] : null,
			);
		}

		$orderNumber = (string) $orderRow['order_number'];
		$currency = (string) $orderRow['currency_code'];
		$calcRef = is_string($orderRow['tax_calculation_ref'] ?? null) ? $orderRow['tax_calculation_ref'] : null;
		$destination = [];
		if (is_string($orderRow['shipping_address_json'] ?? null)) {
			$decoded = json_decode($orderRow['shipping_address_json'], true);
			if (is_array($decoded)) {
				$destination = $decoded;
			}
		}

		// Atomic claim: insert quoted row if missing (no race on uniq_ecom_tax_tx_site_order_prov).
		$nowStr = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		$conn->executeStatement(
			sprintf(
				'INSERT INTO %s.ecommerce_tax_transactions (site_id, order_id, order_number, provider_code, external_calculation_id, state, total_tax_minor, currency_code, vat_reverse_charge, customer_vat_id, created_at, updated_at) VALUES (:siteId, :orderId, :orderNumber, :providerCode, :calcRef, :state, :taxMinor, :currency, :rc, :vatId, :now, :now) ON CONFLICT (site_id, order_id, provider_code) DO NOTHING',
				$qSchema,
			),
			[
				'siteId' => $message->siteId,
				'orderId' => $message->orderId,
				'orderNumber' => substr($orderNumber, 0, 64),
				'providerCode' => $adapter->getProviderCode(),
				'calcRef' => $calcRef,
				'state' => TaxTransactionRecord::STATE_QUOTED,
				'taxMinor' => $taxTotalMinor,
				'currency' => substr($currency, 0, 3),
				'rc' => (bool) ($orderRow['vat_reverse_charge'] ?? false),
				'vatId' => is_string($orderRow['customer_vat_id'] ?? null) ? $orderRow['customer_vat_id'] : null,
				'now' => $nowStr,
			],
		);

		$record = $this->entityManager->getRepository(TaxTransactionRecord::class)->findOneBy([
			'siteId' => $message->siteId,
			'orderId' => $message->orderId,
			'providerCode' => $adapter->getProviderCode(),
		]);
		if (!$record instanceof TaxTransactionRecord || TaxTransactionRecord::STATE_COMMITTED === $record->getState()) {
			return;
		}

		$credentials = $this->credentialResolver->resolve($message->siteId, $adapter->getProviderCode(), $config->getEnvironment());
		$result = $adapter->commit(
			new LiveTaxCommitRequest(
				siteId: $message->siteId,
				orderId: $message->orderId,
				orderNumber: $orderNumber,
				currencyCode: $currency,
				totalTaxMinor: $taxTotalMinor,
				calculationRef: $calcRef,
				providerOptions: $config->getProviderOptionsJson(),
				lineItems: $lineItems,
				subtotalMinor: $subtotalMinor,
				shippingMinor: $shippingMinor,
				discountMinor: $discountMinor,
				destination: $destination,
				originAddress: $config->getOriginAddressJson() ?? [],
			),
			$credentials,
		);

		if ($result->success) {
			$record->setState(TaxTransactionRecord::STATE_COMMITTED);
			$record->setExternalTransactionId($result->externalTransactionId);
			$record->setLastError(null);
			$this->entityManager->flush();

			$this->auditRecorder->record(
				summary: sprintf('Committed tax transaction for order %s via %s', $orderNumber, $adapter->getProviderCode()),
				action: 'tax_transaction_committed',
				objectType: 'ecommerce_tax_transactions',
				objectId: $record->getId(),
				actorType: 'system',
				siteId: $message->siteId,
			);
			$this->pipelineDispatcher?->dispatch($message->siteId, TaxProvidersPipelineProvider::TRIGGER_COMMITTED, [
				'site_id' => $message->siteId,
				'order_id' => $message->orderId,
				'order_number' => $orderNumber,
				'provider_code' => $adapter->getProviderCode(),
				'total_tax_minor' => $taxTotalMinor,
			]);
		} else {
			$record->setState(TaxTransactionRecord::STATE_FAILED);
			$record->setLastError($result->errorMessage ?? 'Commit failed.');
			$this->entityManager->flush();

			$this->auditRecorder->record(
				summary: sprintf('Failed to commit tax transaction for order %s via %s', $orderNumber, $adapter->getProviderCode()),
				action: 'tax_transaction_failed',
				objectType: 'ecommerce_tax_transactions',
				objectId: $record->getId(),
				actorType: 'system',
				siteId: $message->siteId,
			);
			$this->pipelineDispatcher?->dispatch($message->siteId, TaxProvidersPipelineProvider::TRIGGER_FAILED, [
				'site_id' => $message->siteId,
				'order_id' => $message->orderId,
				'order_number' => $orderNumber,
				'provider_code' => $adapter->getProviderCode(),
				'error' => $record->getLastError() ?? '',
			]);
		}
	}
}
