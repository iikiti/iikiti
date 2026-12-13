<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorXero\Connector;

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
use iikiti\Extension\ConnectorXero\Client\XeroClientAdapterInterface;
use iikiti\Extension\ConnectorXero\ConnectedAccounts\XeroConnectedAccountProvider;
use iikiti\Extension\ConnectorXero\ConnectorXeroBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCore\Money\Money;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class XeroAccountingConnector implements AccountingSyncConnectorInterface
{
	public const KEY = 'xero';

	public function __construct(
		private XeroClientAdapterInterface $client,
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
		return ConnectorXeroBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Xero Accounting';
	}

	#[\Override]
	public function getCategory(): string
	{
		return ConnectorBinding::CATEGORY_ACCOUNTING;
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return XeroConnectedAccountProvider::KEY;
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
			'xeroTenantId' => ['type' => 'string', 'label' => 'Xero Tenant ID', 'required' => true],
			'defaultAccountCode' => ['type' => 'string', 'label' => 'Default Sales Account Code (e.g. 200)', 'required' => true],
			'paymentAccountCode' => ['type' => 'string', 'label' => 'Payment Clearing Account Code', 'required' => false],
		];
	}

	#[\Override]
	public function pushOrderEvent(ConnectorBinding $binding, ConnectedAccount $account, string $eventKey, array $orderPayload): ConnectorDeliveryResult
	{
		$tenantId = is_string($binding->getConfigJson()['xeroTenantId'] ?? null) ? trim($binding->getConfigJson()['xeroTenantId']) : '';
		$accountCode = is_string($binding->getConfigJson()['defaultAccountCode'] ?? null) ? trim($binding->getConfigJson()['defaultAccountCode']) : '';
		$paymentCode = is_string($binding->getConfigJson()['paymentAccountCode'] ?? null) && '' !== trim($binding->getConfigJson()['paymentAccountCode'])
			? trim($binding->getConfigJson()['paymentAccountCode'])
			: $accountCode;
		if ('' === $tenantId || '' === $accountCode) {
			return new ConnectorDeliveryResult(success: false, error: 'Xero xeroTenantId and defaultAccountCode are required in binding config.');
		}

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
			return new ConnectorDeliveryResult(success: false, error: 'Unable to resolve customer email for Xero order sync.');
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
			$contactLink = $this->links->findByLocal($binding->getSiteId(), self::KEY, 'customer', $customerEmail, 'xero_contact');
			$custRes = $this->client->upsertContact($token, $tenantId, $customerName, $customerEmail, $contactLink?->getExternalEntityId());
			if (!$custRes['ok'] || null === $custRes['id']) {
				return new ConnectorDeliveryResult(success: false, httpStatus: $custRes['status'], error: $custRes['error'], retryable: $custRes['status'] >= 500 || 429 === $custRes['status']);
			}
			if (!$contactLink instanceof ConnectorEntityLink) {
				$contactLink = new ConnectorEntityLink($binding->getSiteId(), $this->getPluginSlug(), self::KEY, 'customer', $customerEmail, 'xero_contact', $custRes['id']);
				$this->entityManager->persist($contactLink);
			}

			$invoiceLink = $this->links->findByLocal($binding->getSiteId(), self::KEY, 'order', $orderId, 'xero_invoice');
			if (!$invoiceLink instanceof ConnectorEntityLink) {
				$invRes = $this->client->createInvoice(
					$token,
					$tenantId,
					$custRes['id'],
					$orderNumber,
					$amountDecimal,
					$accountCode,
					$currency,
					sprintf('iikiti-xero-%d-%s', $binding->getSiteId(), $orderId),
				);
				if (!$invRes['ok'] || null === $invRes['id']) {
					return new ConnectorDeliveryResult(success: false, httpStatus: $invRes['status'], error: $invRes['error'], retryable: $invRes['status'] >= 500 || 429 === $invRes['status']);
				}
				$invoiceLink = new ConnectorEntityLink($binding->getSiteId(), $this->getPluginSlug(), self::KEY, 'order', $orderId, 'xero_invoice', $invRes['id']);
				$this->entityManager->persist($invoiceLink);
			}

			if ('ecommerce.payment.captured' === $eventKey) {
				$payRes = $this->client->recordPayment($token, $tenantId, $invoiceLink->getExternalEntityId(), $paymentCode, $amountDecimal);
				if (!$payRes['ok']) {
					return new ConnectorDeliveryResult(success: false, httpStatus: $payRes['status'], error: $payRes['error'], retryable: $payRes['status'] >= 500 || 429 === $payRes['status']);
				}
			} elseif (in_array($eventKey, ['ecommerce.payment.refunded', 'ecommerce.payment.partially_refunded', 'ecommerce.order.cancelled'], true)) {
				$cnRes = $this->client->createCreditNote($token, $tenantId, $custRes['id'], $amountDecimal, $accountCode, $currency);
				if (!$cnRes['ok']) {
					return new ConnectorDeliveryResult(success: false, httpStatus: $cnRes['status'], error: $cnRes['error'], retryable: $cnRes['status'] >= 500 || 429 === $cnRes['status']);
				}
			}

			$this->entityManager->flush();

			return new ConnectorDeliveryResult(success: true, httpStatus: 200, externalId: $invoiceLink->getExternalEntityId());
		} catch (\Throwable $e) {
			return new ConnectorDeliveryResult(success: false, error: ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Xero sync failed.'), retryable: true);
		}
	}

	#[\Override]
	public function verifyInboundWebhook(Request $request, ConnectorBinding $binding, #[\SensitiveParameter] string $signingSecret): InboundWebhookVerificationResult
	{
		$signature = $request->headers->get('x-xero-signature', '');
		if ('' === $signature) {
			return InboundWebhookVerificationResult::invalid('Missing x-xero-signature header.');
		}
		$rawBody = $request->getContent();
		$expected = base64_encode(hash_hmac('sha256', $rawBody, $signingSecret, true));
		if (!hash_equals($expected, $signature)) {
			return InboundWebhookVerificationResult::invalid('Invalid Xero webhook signature.');
		}

		// Xero Intent-to-Receive (ITR) handshake sends an empty events array and requires 200 OK with empty body.
		try {
			$decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
			if (is_array($decoded) && isset($decoded['events']) && [] === $decoded['events']) {
				return InboundWebhookVerificationResult::handshake(new Response('', Response::HTTP_OK));
			}
		} catch (\JsonException) {
			// Fall through to standard validation in controller.
		}

		return InboundWebhookVerificationResult::accepted(hash('sha256', $rawBody), 'xero.webhook');
	}

	#[\Override]
	public function processInboundWebhook(ConnectorBinding $binding, ConnectedAccount $account, array $payload): ConnectorSyncSummary
	{
		$extIds = [];
		foreach ((array) ($payload['events'] ?? []) as $ev) {
			if (is_array($ev) && is_string($ev['resourceId'] ?? null)) {
				$extIds[] = $ev['resourceId'];
			}
		}
		$linkMap = $this->links->findMapByExternalIds($binding->getSiteId(), self::KEY, 'xero_invoice', $extIds);

		$processed = 0;
		$updated = 0;
		$skipped = 0;
		foreach ((array) ($payload['events'] ?? []) as $ev) {
			if (!is_array($ev) || !is_string($ev['resourceId'] ?? null)) {
				continue;
			}
			++$processed;
			$link = $linkMap[$ev['resourceId']] ?? null;
			if (!$link instanceof ConnectorEntityLink) {
				++$skipped;
				continue;
			}
			if (is_string($ev['eventDateUtc'] ?? null)) {
				try {
					if (new \DateTimeImmutable($ev['eventDateUtc']) < $link->getLastSyncedAt()) {
						++$skipped;
						continue;
					}
				} catch (\Throwable) {
					// Ignore unparseable timestamps.
				}
			}
			$type = strtoupper((string) ($ev['eventType'] ?? 'UPDATE'));
			$state = 'DELETE' === $type ? ConnectorEntityLink::STATE_VOIDED : ConnectorEntityLink::STATE_SYNCED;
			$link->setSyncState($state);
			++$updated;
		}
		if ($updated > 0) {
			$this->entityManager->flush();
		}

		return new ConnectorSyncSummary(processed: $processed, updated: $updated, skipped: $skipped);
	}

	#[\Override]
	public function pollInboundChanges(ConnectorBinding $binding, ConnectedAccount $account, ?\DateTimeImmutable $since): ConnectorSyncSummary
	{
		$tenantId = is_string($binding->getConfigJson()['xeroTenantId'] ?? null) ? trim($binding->getConfigJson()['xeroTenantId']) : '';
		if ('' === $tenantId) {
			return new ConnectorSyncSummary(errors: 1, lastError: 'Xero xeroTenantId is missing.');
		}
		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$rows = $this->client->pollModifiedInvoices($token, $tenantId, $since);
			$updated = 0;
			$skipped = 0;
			foreach ($rows as $row) {
				$link = $this->links->findByExternal($binding->getSiteId(), self::KEY, 'xero_invoice', $row['id']);
				if (!$link instanceof ConnectorEntityLink) {
					++$skipped;
					continue;
				}
				$link->setSyncState($row['status']);
				++$updated;
			}
			if ($updated > 0) {
				$this->entityManager->flush();
			}

			return new ConnectorSyncSummary(processed: count($rows), updated: $updated, skipped: $skipped);
		} catch (\Throwable $e) {
			return new ConnectorSyncSummary(errors: 1, lastError: $e->getMessage());
		}
	}

	#[\Override]
	public function testConnection(ConnectorBinding $binding, ConnectedAccount $account): ConnectorTestResult
	{
		$tenantId = is_string($binding->getConfigJson()['xeroTenantId'] ?? null) ? trim($binding->getConfigJson()['xeroTenantId']) : '';
		if ('' === $tenantId) {
			return new ConnectorTestResult(false, 'Xero xeroTenantId is missing in binding config.');
		}
		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->testAuth($token, $tenantId);

			return new ConnectorTestResult($res['ok'], $res['message'], $res['status']);
		} catch (\Throwable $e) {
			return new ConnectorTestResult(false, $e->getMessage());
		}
	}
}
