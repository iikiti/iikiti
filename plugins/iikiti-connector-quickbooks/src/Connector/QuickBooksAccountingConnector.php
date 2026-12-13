<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorQuickBooks\Connector;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Connectors\AccountingSyncConnectorInterface;
use iikiti\CMS\Connectors\ConnectorDeliveryResult;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorSyncSummary;
use iikiti\CMS\Connectors\ConnectorTestResult;
use iikiti\CMS\Connectors\InboundWebhookVerificationResult;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\ConnectorEntityLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\ConnectorEntityLinkRepository;
use iikiti\Extension\ConnectorQuickBooks\Client\QuickBooksClientAdapterInterface;
use iikiti\Extension\ConnectorQuickBooks\ConnectedAccounts\QuickBooksConnectedAccountProvider;
use iikiti\Extension\ConnectorQuickBooks\ConnectorQuickBooksBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\HttpFoundation\Request;

final readonly class QuickBooksAccountingConnector implements AccountingSyncConnectorInterface
{
	public const KEY = 'quickbooks';

	public function __construct(
		private QuickBooksClientAdapterInterface $client,
		private ConnectedAccountTokenManager $tokenManager,
		private ConnectorEntityLinkRepository $links,
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorQuickBooksBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'QuickBooks Online';
	}

	#[\Override]
	public function getCategory(): string
	{
		return ConnectorBinding::CATEGORY_ACCOUNTING;
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return QuickBooksConnectedAccountProvider::KEY;
	}

	#[\Override]
	public function getSupportedDirections(): array
	{
		return [ConnectorBinding::DIRECTION_OUTBOUND, ConnectorBinding::DIRECTION_INBOUND, ConnectorBinding::DIRECTION_BIDIRECTIONAL];
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'defaultItemRef' => ['type' => 'string', 'label' => 'Default Income Item/Account Ref', 'required' => true],
			'sandbox' => ['type' => 'boolean', 'label' => 'Use QuickBooks Sandbox', 'required' => false],
		];
	}

	#[\Override]
	public function pushOrderEvent(ConnectorBinding $binding, ConnectedAccount $account, string $eventKey, array $orderPayload): ConnectorDeliveryResult
	{
		$realmId = is_string($account->getMetadata()['realmId'] ?? null) ? $account->getMetadata()['realmId'] : (string) $account->getExternalId();
		if ('' === $realmId) {
			return new ConnectorDeliveryResult(success: false, error: 'QuickBooks realmId is missing on Connected Account.');
		}
		$itemRef = is_string($binding->getConfigJson()['defaultItemRef'] ?? null) ? trim($binding->getConfigJson()['defaultItemRef']) : '';
		if ('' === $itemRef) {
			return new ConnectorDeliveryResult(success: false, error: 'QuickBooks defaultItemRef is required in binding config.');
		}
		$sandbox = (bool) ($binding->getConfigJson()['sandbox'] ?? false);

		$orderId = (string) ($orderPayload['orderId'] ?? '');
		$orderNumber = (string) ($orderPayload['orderNumber'] ?? $orderId);
		$customerEmail = strtolower(trim((string) ($orderPayload['customerEmail'] ?? '')));
		$customerName = trim((string) ($orderPayload['customerName'] ?? ''));
		$hasPayloadAmount = is_numeric($orderPayload['totalMinor'] ?? null);
		$totalMinor = $hasPayloadAmount ? (int) $orderPayload['totalMinor'] : 0;
		$hasPayloadCurrency = is_string($orderPayload['currencyCode'] ?? null) && '' !== trim($orderPayload['currencyCode']);
		$currency = $hasPayloadCurrency ? trim($orderPayload['currencyCode']) : 'USD';
		$userId = is_numeric($orderPayload['userId'] ?? null) ? (int) $orderPayload['userId'] : null;

		if ('' === $customerEmail && ctype_digit($orderId)) {
			$order = $this->entityManager->find(Order::class, (int) $orderId);
			if ($order instanceof Order && $order->getSiteId() === $binding->getSiteId()) {
				$orderNumber = $order->getOrderNumber();
				$customerEmail = $order->getCustomerEmail();
				if (!$hasPayloadAmount) {
					$totalMinor = $order->getTotal()->amountMinor;
				}
				if (!$hasPayloadCurrency) {
					$currency = $order->getTotal()->currencyCode;
				}
				$userId = $order->getUserId();
			}
		}
		if ('' === $customerEmail) {
			return new ConnectorDeliveryResult(success: false, error: 'Unable to resolve customer email for QuickBooks order sync.');
		}
		if ('' === $customerName && null !== $userId) {
			$user = $this->entityManager->find(User::class, $userId);
			if ($user instanceof User && '' !== trim((string) $user->getUsername())) {
				$customerName = trim((string) $user->getUsername());
			}
		}
		$customerName = '' !== $customerName ? $customerName : $customerEmail;
		$amountDecimal = (new Money($totalMinor, $currency))->toMajorDecimalString();

		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$customerLink = $this->links->findByLocal($binding->getSiteId(), self::KEY, 'customer', $customerEmail, 'qbo_customer');
			$custRes = $this->client->upsertCustomer($token, $realmId, $customerName, $customerEmail, $customerLink?->getExternalEntityId(), $sandbox);
			if (!$custRes['ok'] || null === $custRes['id']) {
				return new ConnectorDeliveryResult(success: false, httpStatus: $custRes['status'], error: $custRes['error'], retryable: $custRes['status'] >= 500 || 429 === $custRes['status']);
			}
			if (!$customerLink instanceof ConnectorEntityLink) {
				$customerLink = new ConnectorEntityLink($binding->getSiteId(), $this->getPluginSlug(), self::KEY, 'customer', $customerEmail, 'qbo_customer', $custRes['id']);
				$this->entityManager->persist($customerLink);
			}

			$invoiceLink = $this->links->findByLocal($binding->getSiteId(), self::KEY, 'order', $orderId, 'qbo_invoice');
			if (!$invoiceLink instanceof ConnectorEntityLink) {
				$invRes = $this->client->createInvoice($token, $realmId, $custRes['id'], $orderNumber, $amountDecimal, $itemRef, $currency, $sandbox);
				if (!$invRes['ok'] || null === $invRes['id']) {
					return new ConnectorDeliveryResult(success: false, httpStatus: $invRes['status'], error: $invRes['error'], retryable: $invRes['status'] >= 500 || 429 === $invRes['status']);
				}
				$invoiceLink = new ConnectorEntityLink($binding->getSiteId(), $this->getPluginSlug(), self::KEY, 'order', $orderId, 'qbo_invoice', $invRes['id']);
				$this->entityManager->persist($invoiceLink);
			}

			if ('ecommerce.payment.captured' === $eventKey) {
				$payRes = $this->client->recordPayment($token, $realmId, $custRes['id'], $invoiceLink->getExternalEntityId(), $amountDecimal, $sandbox);
				if (!$payRes['ok']) {
					return new ConnectorDeliveryResult(success: false, httpStatus: $payRes['status'], error: $payRes['error'], retryable: $payRes['status'] >= 500 || 429 === $payRes['status']);
				}
			} elseif (in_array($eventKey, ['ecommerce.payment.refunded', 'ecommerce.payment.partially_refunded', 'ecommerce.order.cancelled'], true)) {
				$cmRes = $this->client->createCreditMemo($token, $realmId, $custRes['id'], $amountDecimal, $itemRef, $sandbox);
				if (!$cmRes['ok']) {
					return new ConnectorDeliveryResult(success: false, httpStatus: $cmRes['status'], error: $cmRes['error'], retryable: $cmRes['status'] >= 500 || 429 === $cmRes['status']);
				}
			}

			$this->entityManager->flush();

			return new ConnectorDeliveryResult(success: true, httpStatus: 200, externalId: $invoiceLink->getExternalEntityId());
		} catch (\Throwable $e) {
			return new ConnectorDeliveryResult(success: false, error: ConnectorErrorSanitizer::sanitize($e->getMessage(), 'QuickBooks sync failed.'), retryable: true);
		}
	}

	#[\Override]
	public function verifyInboundWebhook(Request $request, ConnectorBinding $binding, #[\SensitiveParameter] string $signingSecret): InboundWebhookVerificationResult
	{
		$signature = $request->headers->get('intuit-signature', '');
		if ('' === $signature) {
			return InboundWebhookVerificationResult::invalid('Missing intuit-signature header.');
		}
		$rawContent = $request->getContent();
		$expected = base64_encode(hash_hmac('sha256', $rawContent, $signingSecret, true));
		if (!hash_equals($expected, $signature)) {
			return InboundWebhookVerificationResult::invalid('Invalid Intuit webhook signature.');
		}

		return InboundWebhookVerificationResult::accepted(hash('sha256', $rawContent), 'quickbooks.webhook');
	}

	#[\Override]
	public function processInboundWebhook(ConnectorBinding $binding, ConnectedAccount $account, array $payload): ConnectorSyncSummary
	{
		$extIds = [];
		foreach ((array) ($payload['eventNotifications'] ?? []) as $notif) {
			if (!is_array($notif)) {
				continue;
			}
			foreach ((array) ($notif['dataChangeEvent']['entities'] ?? []) as $ent) {
				if (is_array($ent) && is_string($ent['id'] ?? null)) {
					$extIds[] = $ent['id'];
				}
			}
		}
		$linkMap = $this->links->findMapByExternalIds($binding->getSiteId(), self::KEY, 'qbo_invoice', $extIds);

		$processed = 0;
		$updated = 0;
		$skipped = 0;
		foreach ((array) ($payload['eventNotifications'] ?? []) as $notif) {
			if (!is_array($notif)) {
				continue;
			}
			foreach ((array) ($notif['dataChangeEvent']['entities'] ?? []) as $ent) {
				if (!is_array($ent) || !is_string($ent['id'] ?? null)) {
					continue;
				}
				++$processed;
				$link = $linkMap[$ent['id']] ?? null;
				if (!$link instanceof ConnectorEntityLink) {
					++$skipped;
					continue;
				}
				if (is_string($ent['lastUpdated'] ?? null)) {
					try {
						if (new \DateTimeImmutable($ent['lastUpdated']) < $link->getLastSyncedAt()) {
							++$skipped;
							continue;
						}
					} catch (\Throwable) {
						// Ignore unparseable timestamps.
					}
				}
				$op = strtolower((string) ($ent['operation'] ?? 'update'));
				$state = 'void' === $op || 'delete' === $op ? ConnectorEntityLink::STATE_VOIDED : ConnectorEntityLink::STATE_SYNCED;
				$link->setSyncState($state);
				++$updated;
			}
		}
		if ($updated > 0) {
			$this->entityManager->flush();
		}

		return new ConnectorSyncSummary(processed: $processed, updated: $updated, skipped: $skipped);
	}

	#[\Override]
	public function pollInboundChanges(ConnectorBinding $binding, ConnectedAccount $account, ?\DateTimeImmutable $since): ConnectorSyncSummary
	{
		$realmId = is_string($account->getMetadata()['realmId'] ?? null) ? $account->getMetadata()['realmId'] : (string) $account->getExternalId();
		if ('' === $realmId) {
			return new ConnectorSyncSummary(errors: 1, lastError: 'QuickBooks realmId is missing.');
		}
		$sandbox = (bool) ($binding->getConfigJson()['sandbox'] ?? false);

		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$changes = $this->client->pollCdcChanges($token, $realmId, $since, $sandbox);
			$updated = 0;
			$skipped = 0;
			foreach ($changes as $change) {
				$link = $this->links->findByExternal($binding->getSiteId(), self::KEY, 'qbo_invoice', $change['id']);
				if (!$link instanceof ConnectorEntityLink) {
					++$skipped;
					continue;
				}
				$link->setSyncState($change['status']);
				++$updated;
			}
			if ($updated > 0) {
				$this->entityManager->flush();
			}

			return new ConnectorSyncSummary(processed: count($changes), updated: $updated, skipped: $skipped);
		} catch (\Throwable $e) {
			return new ConnectorSyncSummary(errors: 1, lastError: $e->getMessage());
		}
	}

	#[\Override]
	public function testConnection(ConnectorBinding $binding, ConnectedAccount $account): ConnectorTestResult
	{
		$realmId = is_string($account->getMetadata()['realmId'] ?? null) ? $account->getMetadata()['realmId'] : (string) $account->getExternalId();
		if ('' === $realmId) {
			return new ConnectorTestResult(false, 'QuickBooks realmId is missing on Connected Account.');
		}
		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->testAuth($token, $realmId, (bool) ($binding->getConfigJson()['sandbox'] ?? false));

			return new ConnectorTestResult($res['ok'], $res['message'], $res['status']);
		} catch (\Throwable $e) {
			return new ConnectorTestResult(false, $e->getMessage());
		}
	}
}
