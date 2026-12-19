<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayPal\Gateway;

use iikiti\Extension\EcommerceCore\Money\Money;
use PaypalServerSdkLib\Authentication\ClientCredentialsAuthCredentialsBuilder;
use PaypalServerSdkLib\Environment;
use PaypalServerSdkLib\Models\Builders\AmountWithBreakdownBuilder;
use PaypalServerSdkLib\Models\Builders\CaptureRequestBuilder;
use PaypalServerSdkLib\Models\Builders\CardRequestBuilder;
use PaypalServerSdkLib\Models\Builders\MoneyBuilder;
use PaypalServerSdkLib\Models\Builders\OrderRequestBuilder;
use PaypalServerSdkLib\Models\Builders\PaymentSourceBuilder;
use PaypalServerSdkLib\Models\Builders\PurchaseUnitRequestBuilder;
use PaypalServerSdkLib\Models\Builders\RefundRequestBuilder;
use PaypalServerSdkLib\Models\CheckoutPaymentIntent;
use PaypalServerSdkLib\PaypalServerSdkClient;
use PaypalServerSdkLib\PaypalServerSdkClientBuilder;

final class PayPalSdkAdapter implements PayPalSdkAdapterInterface
{
	#[\Override]
	public function authorize(array $credentials, Money $amount, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$orderBody = OrderRequestBuilder::init(
				CheckoutPaymentIntent::AUTHORIZE,
				[
					PurchaseUnitRequestBuilder::init(
						AmountWithBreakdownBuilder::init($amount->currencyCode, $amount->toMajorDecimalString())->build()
					)->build(),
				],
			)->build();

			$response = $client->getOrdersController()->createOrder([
				'body' => $orderBody,
				'paypalRequestId' => $idempotencyKey,
			]);
			$result = $response->getResult();
			$id = is_object($result) && method_exists($result, 'getId') ? $result->getId() : null;

			return [
				'status' => $response->isSuccess() && is_string($id) ? 'authorized' : 'failed',
				'reference' => is_string($id) ? $id : null,
				'message' => $response->isSuccess() ? null : sprintf('PayPal authorize failed (HTTP %d)', $response->getStatusCode()),
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'PayPal authorize error.'];
		}
	}

	#[\Override]
	public function capture(array $credentials, string $authorizationId, ?Money $amount, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$params = [
				'authorizationId' => $authorizationId,
				'paypalRequestId' => $idempotencyKey,
			];
			if (null !== $amount) {
				$params['body'] = CaptureRequestBuilder::init()->
					amount(MoneyBuilder::init($amount->currencyCode, $amount->toMajorDecimalString())->build())->
					build();
			}
			$response = $client->getPaymentsController()->captureAuthorizedPayment($params);
			$result = $response->getResult();
			$id = is_object($result) && method_exists($result, 'getId') ? $result->getId() : $authorizationId;

			return [
				'status' => $response->isSuccess() ? 'captured' : 'failed',
				'reference' => is_string($id) ? $id : $authorizationId,
				'message' => $response->isSuccess() ? null : sprintf('PayPal capture failed (HTTP %d)', $response->getStatusCode()),
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $authorizationId, 'message' => 'PayPal capture error.'];
		}
	}

	#[\Override]
	public function void(array $credentials, string $authorizationId, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$response = $client->getPaymentsController()->voidPayment([
				'authorizationId' => $authorizationId,
				'paypalRequestId' => $idempotencyKey,
			]);

			return [
				'status' => $response->isSuccess() ? 'voided' : 'failed',
				'reference' => $authorizationId,
				'message' => $response->isSuccess() ? null : sprintf('PayPal void failed (HTTP %d)', $response->getStatusCode()),
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $authorizationId, 'message' => 'PayPal void error.'];
		}
	}

	#[\Override]
	public function refund(array $credentials, string $captureId, Money $amount, string $idempotencyKey, ?string $reason = null): array
	{
		try {
			$client = $this->buildClient($credentials);
			$money = MoneyBuilder::init($amount->currencyCode, $amount->toMajorDecimalString())->build();
			$refundBody = RefundRequestBuilder::init()->amount($money);
			if (null !== $reason && '' !== $reason) {
				$refundBody->noteToPayer($reason);
			}
			$response = $client->getPaymentsController()->refundCapturedPayment([
				'captureId' => $captureId,
				'paypalRequestId' => $idempotencyKey,
				'body' => $refundBody->build(),
			]);
			$result = $response->getResult();
			$id = is_object($result) && method_exists($result, 'getId') ? $result->getId() : $captureId;

			return [
				'status' => $response->isSuccess() ? 'refunded' : 'failed',
				'reference' => is_string($id) ? $id : $captureId,
				'message' => $response->isSuccess() ? null : sprintf('PayPal refund failed (HTTP %d)', $response->getStatusCode()),
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $captureId, 'message' => 'PayPal refund error.'];
		}
	}

	#[\Override]
	public function chargeVaultToken(
		array $credentials,
		#[\SensitiveParameter]
		string $vaultId,
		Money $amount,
		string $idempotencyKey,
		#[\SensitiveParameter]
		?string $customerId = null,
	): array {
		unset($customerId);

		try {
			$client = $this->buildClient($credentials);
			$orderBody = OrderRequestBuilder::init(
				CheckoutPaymentIntent::CAPTURE,
				[
					PurchaseUnitRequestBuilder::init(
						AmountWithBreakdownBuilder::init($amount->currencyCode, $amount->toMajorDecimalString())->build()
					)->build(),
				],
			)->
				paymentSource(
					PaymentSourceBuilder::init()->
						card(CardRequestBuilder::init()->vaultId($vaultId)->build())->
						build()
				)->
				build();

			$response = $client->getOrdersController()->createOrder([
				'body' => $orderBody,
				'paypalRequestId' => $idempotencyKey,
			]);
			$result = $response->getResult();
			$id = is_object($result) && method_exists($result, 'getId') ? $result->getId() : null;
			$declineCode = null;
			if (!$response->isSuccess() && method_exists($response, 'getBody')) {
				$decoded = json_decode((string) $response->getBody(), true);
				$issue = is_array($decoded) ? ($decoded['details'][0]['issue'] ?? $decoded['name'] ?? null) : null;
				$declineCode = is_string($issue) && '' !== $issue ? $issue : null;
			}

			return [
				'status' => $response->isSuccess() && is_string($id) ? 'captured' : 'failed',
				'reference' => is_string($id) ? $id : null,
				'message' => $response->isSuccess() ? null : sprintf('PayPal vault charge failed (HTTP %d)', $response->getStatusCode()),
				'declineCode' => $declineCode,
				'declineType' => null,
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'PayPal vault charge error.'];
		}
	}

	#[\Override]
	public function createVaultSetupToken(
		array $credentials,
		#[\SensitiveParameter]
		?string $customerId,
		string $returnUrl,
		string $cancelUrl,
		string $idempotencyKey,
	): array {
		try {
			$client = $this->buildClient($credentials);
			if (!method_exists($client, 'getVaultController')) {
				return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'Installed PayPal SDK does not expose Vault controller.'];
			}

			$body = [
				'payment_source' => [
					'card' => [
						'experience_context' => [
							'return_url' => $returnUrl,
							'cancel_url' => $cancelUrl,
						],
					],
				],
			];
			if (null !== $customerId && '' !== trim($customerId)) {
				$body['customer'] = ['id' => trim($customerId)];
			}

			$response = $client->getVaultController()->createSetupToken([
				'body' => $body,
				'paypalRequestId' => $idempotencyKey,
			]);
			$result = $response->getResult();
			$setupId = is_object($result) && method_exists($result, 'getId') ? $result->getId() : null;
			$approveUrl = null;
			if (is_object($result) && method_exists($result, 'getLinks') && is_array($result->getLinks())) {
				foreach ($result->getLinks() as $link) {
					if (is_object($link) && method_exists($link, 'getRel') && 'approve' === $link->getRel() && method_exists($link, 'getHref')) {
						$approveUrl = $link->getHref();
						break;
					}
				}
			}

			return [
				'redirectUrl' => is_string($approveUrl) && '' !== $approveUrl ? $approveUrl : null,
				'sessionId' => is_string($setupId) && '' !== $setupId ? $setupId : null,
				'externalCustomerId' => $customerId,
				'error' => $response->isSuccess() && is_string($approveUrl) ? null : sprintf('PayPal setup token failed (HTTP %d)', $response->getStatusCode()),
			];
		} catch (\Throwable) {
			return ['redirectUrl' => null, 'sessionId' => null, 'error' => 'PayPal setup token error.'];
		}
	}

	#[\Override]
	public function createPaymentTokenFromSetupToken(
		array $credentials,
		string $setupTokenId,
		#[\SensitiveParameter]
		?string $expectedCustomerId,
		string $idempotencyKey,
	): array {
		try {
			$client = $this->buildClient($credentials);
			if (!method_exists($client, 'getVaultController')) {
				return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Installed PayPal SDK does not expose Vault controller.'];
			}

			$response = $client->getVaultController()->createPaymentToken([
				'body' => [
					'payment_source' => [
						'token' => [
							'id' => $setupTokenId,
							'type' => 'SETUP_TOKEN',
						],
					],
				],
				'paypalRequestId' => $idempotencyKey,
			]);
			$result = $response->getResult();
			$tokenId = is_object($result) && method_exists($result, 'getId') ? $result->getId() : null;
			$customer = is_object($result) && method_exists($result, 'getCustomer') ? $result->getCustomer() : null;
			$returnedCustomerId = is_object($customer) && method_exists($customer, 'getId') ? $customer->getId() : null;

			$expected = null !== $expectedCustomerId ? trim($expectedCustomerId) : '';
			$actualCustomer = is_string($returnedCustomerId) ? trim($returnedCustomerId) : '';
			// Fail closed when expectedCustomerId is provided and PayPal omits or mismatches customer.id.
			if ('' !== $expected && ('' === $actualCustomer || !hash_equals($expected, $actualCustomer))) {
				return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'PayPal customer verification failed.'];
			}

			if (!$response->isSuccess() || !is_string($tokenId) || '' === $tokenId) {
				return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => sprintf('PayPal vault exchange failed (HTTP %d)', $response->getStatusCode())];
			}

			return [
				'status' => 'updated',
				'paymentMethodTokenRef' => $tokenId,
				'externalCustomerId' => '' !== $actualCustomer ? $actualCustomer : $expectedCustomerId,
				'error' => null,
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'PayPal vault exchange error.'];
		}
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function buildClient(array $credentials): PaypalServerSdkClient
	{
		$clientId = is_string($credentials['client_id'] ?? null) ? $credentials['client_id'] : '';
		$clientSecret = is_string($credentials['client_secret'] ?? null) ? $credentials['client_secret'] : '';
		$env = 'production' === ($credentials['environment'] ?? 'sandbox') ?
			Environment::PRODUCTION :
			Environment::SANDBOX;

		return PaypalServerSdkClientBuilder::init()->
			clientCredentialsAuthCredentials(
				ClientCredentialsAuthCredentialsBuilder::init($clientId, $clientSecret)
			)->
			environment($env)->
			timeout(15)->
			build();
	}
}
