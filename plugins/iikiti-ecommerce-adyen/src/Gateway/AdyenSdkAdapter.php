<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAdyen\Gateway;

use Adyen\Client;
use Adyen\Environment;
use Adyen\Model\Checkout\Amount;
use Adyen\Model\Checkout\CardDetails;
use Adyen\Model\Checkout\CheckoutPaymentMethod;
use Adyen\Model\Checkout\PaymentCancelRequest;
use Adyen\Model\Checkout\PaymentCaptureRequest;
use Adyen\Model\Checkout\PaymentRefundRequest;
use Adyen\Model\Checkout\PaymentRequest;
use Adyen\Service\Checkout\ModificationsApi;
use Adyen\Service\Checkout\PaymentsApi;
use iikiti\Extension\EcommerceCore\Money\Money;

final class AdyenSdkAdapter implements AdyenSdkAdapterInterface
{
	#[\Override]
	public function authorize(array $credentials, Money $amount, string $idempotencyKey, array $context = []): array
	{
		try {
			$client = $this->buildClient($credentials);
			$api = new PaymentsApi($client);
			$req = new PaymentRequest();
			$req->setMerchantAccount((string) ($credentials['merchant_account'] ?? ''));
			$req->setReference($idempotencyKey);
			$req->setAmount(new Amount()->setCurrency($amount->currencyCode)->setValue($amount->amountMinor));
			$req->setReturnUrl(is_string($context['return_url'] ?? null) ? $context['return_url'] : 'https://localhost/checkout/return');

			$res = $api->payments($req, ['idempotencyKey' => $idempotencyKey]);
			$ref = $res->getPspReference();
			$code = $res->getResultCode();

			return [
				'status' => in_array($code, ['Authorised', 'Pending', 'Received'], true) ? 'authorized' : 'failed',
				'reference' => is_string($ref) ? $ref : null,
				'message' => in_array($code, ['Authorised', 'Pending', 'Received'], true) ? null : (string) $res->getRefusalReason(),
			];
		} catch (\InvalidArgumentException $e) {
			return [
				'status' => 'failed',
				'reference' => null,
				'message' => 'Invalid Adyen live_url_prefix.' === $e->getMessage() ? $e->getMessage() : 'Adyen payment authorization error.',
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Adyen payment authorization error.'];
		}
	}

	#[\Override]
	public function capture(array $credentials, string $pspReference, Money $amount, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$api = new ModificationsApi($client);
			$req = new PaymentCaptureRequest();
			$req->setMerchantAccount((string) ($credentials['merchant_account'] ?? ''));
			$req->setAmount(new Amount()->setCurrency($amount->currencyCode)->setValue($amount->amountMinor));
			$req->setReference($idempotencyKey);

			$res = $api->captureAuthorisedPayment($pspReference, $req, ['idempotencyKey' => $idempotencyKey]);

			return [
				'status' => 'received' === $res->getStatus() ? 'captured' : 'failed',
				'reference' => $res->getPspReference(),
				'message' => null,
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $pspReference, 'message' => 'Adyen payment capture error.'];
		}
	}

	#[\Override]
	public function void(array $credentials, string $pspReference, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$api = new ModificationsApi($client);
			$req = new PaymentCancelRequest();
			$req->setMerchantAccount((string) ($credentials['merchant_account'] ?? ''));
			$req->setReference($idempotencyKey);

			$res = $api->cancelAuthorisedPaymentByPspReference($pspReference, $req, ['idempotencyKey' => $idempotencyKey]);

			return [
				'status' => 'received' === $res->getStatus() ? 'voided' : 'failed',
				'reference' => $res->getPspReference(),
				'message' => null,
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $pspReference, 'message' => 'Adyen payment void error.'];
		}
	}

	#[\Override]
	public function refund(array $credentials, string $pspReference, Money $amount, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$api = new ModificationsApi($client);
			$req = new PaymentRefundRequest();
			$req->setMerchantAccount((string) ($credentials['merchant_account'] ?? ''));
			$req->setAmount(new Amount()->setCurrency($amount->currencyCode)->setValue($amount->amountMinor));
			$req->setReference($idempotencyKey);

			$res = $api->refundCapturedPayment($pspReference, $req, ['idempotencyKey' => $idempotencyKey]);

			return [
				'status' => 'received' === $res->getStatus() ? 'refunded' : 'failed',
				'reference' => $res->getPspReference(),
				'message' => null,
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => $pspReference, 'message' => 'Adyen refund error.'];
		}
	}

	#[\Override]
	public function chargeStoredMethod(
		array $credentials,
		#[\SensitiveParameter]
		string $storedPaymentMethodId,
		Money $amount,
		string $idempotencyKey,
		#[\SensitiveParameter]
		?string $shopperReference = null,
	): array {
		try {
			$client = $this->buildClient($credentials);
			$api = new PaymentsApi($client);
			$req = new PaymentRequest();
			$req->setMerchantAccount((string) ($credentials['merchant_account'] ?? ''));
			$req->setReference($idempotencyKey);
			$req->setAmount(new Amount()->setCurrency($amount->currencyCode)->setValue($amount->amountMinor));
			$req->setShopperInteraction(PaymentRequest::SHOPPER_INTERACTION_CONT_AUTH);
			$req->setRecurringProcessingModel(PaymentRequest::RECURRING_PROCESSING_MODEL_SUBSCRIPTION);
			$req->setPaymentMethod(new CheckoutPaymentMethod(new CardDetails()->setStoredPaymentMethodId($storedPaymentMethodId)));
			if (null !== $shopperReference && '' !== trim($shopperReference)) {
				$req->setShopperReference(trim($shopperReference));
			}
			$req->setReturnUrl('https://localhost/checkout/return');

			$res = $api->payments($req, ['idempotencyKey' => $idempotencyKey]);
			$code = $res->getResultCode();
			$refusalCode = method_exists($res, 'getRefusalReasonCode') ? $res->getRefusalReasonCode() : null;
			$declineCode = is_string($refusalCode) && '' !== $refusalCode ? $refusalCode : (is_string($res->getRefusalReason()) && '' !== $res->getRefusalReason() ? $res->getRefusalReason() : null);

			return [
				'status' => 'Authorised' === $code ? 'captured' : 'failed',
				'reference' => $res->getPspReference(),
				'message' => 'Authorised' === $code ? null : (string) $res->getRefusalReason(),
				'declineCode' => 'Authorised' === $code ? null : $declineCode,
				'declineType' => null,
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Adyen recurring charge error.'];
		}
	}

	#[\Override]
	public function createUpdateSession(
		array $credentials,
		string $shopperReference,
		string $currencyCode,
		string $returnUrl,
		string $idempotencyKey,
	): array {
		try {
			$client = $this->buildClient($credentials);
			$api = new PaymentsApi($client);
			$req = new \Adyen\Model\Checkout\CreateCheckoutSessionRequest();
			$req->setMerchantAccount((string) ($credentials['merchant_account'] ?? ''));
			$req->setAmount(new Amount()->setCurrency(strtoupper($currencyCode))->setValue(0));
			$req->setReference($idempotencyKey);
			$req->setReturnUrl($returnUrl);
			$req->setShopperReference($shopperReference);
			$req->setShopperInteraction('Ecommerce');
			$req->setRecurringProcessingModel('Subscription');
			$req->setStorePaymentMethodMode('enabled');
			$req->setMode('hosted');

			$res = $api->sessions($req, ['idempotencyKey' => $idempotencyKey]);
			$url = method_exists($res, 'getUrl') ? $res->getUrl() : null;
			$id = $res->getId();

			return [
				'redirectUrl' => is_string($url) && '' !== $url ? $url : null,
				'sessionId' => is_string($id) && '' !== $id ? $id : null,
				'externalCustomerId' => $shopperReference,
				'merchantReference' => $idempotencyKey,
				'error' => is_string($url) && '' !== $url ? null : 'Adyen did not return a hosted session URL.',
			];
		} catch (\Throwable) {
			return [
				'redirectUrl' => null,
				'sessionId' => null,
				'externalCustomerId' => $shopperReference,
				'merchantReference' => $idempotencyKey,
				'error' => 'Adyen session creation error.',
			];
		}
	}

	#[\Override]
	public function getSessionResult(
		array $credentials,
		string $sessionId,
		string $expectedShopperReference,
		#[\SensitiveParameter]
		?string $sessionResult = null,
	): array {
		try {
			$client = $this->buildClient($credentials);
			$api = new PaymentsApi($client);
			$query = null !== $sessionResult && '' !== trim($sessionResult) ?
				['queryParams' => ['sessionResult' => trim($sessionResult)]] :
				[];
			$res = $api->getResultOfPaymentSession($sessionId, $query);
			$status = method_exists($res, 'getStatus') ? $res->getStatus() : null;
			$additional = method_exists($res, 'getAdditionalData') && is_array($res->getAdditionalData()) ? $res->getAdditionalData() : [];
			$shopperRef = is_string($additional['shopperReference'] ?? null) ? trim($additional['shopperReference']) : '';

			// Fail closed when expected shopperReference is set and gateway omits or mismatches it.
			if ('' !== $expectedShopperReference && ('' === $shopperRef || !hash_equals($expectedShopperReference, $shopperRef))) {
				return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Adyen shopperReference verification failed.'];
			}

			if ('completed' !== $status) {
				return ['status' => 'pending', 'paymentMethodTokenRef' => null, 'error' => 'Adyen session is not completed.'];
			}

			$storedId = $additional['tokenization.storedPaymentMethodId'] ??
				$additional['recurring.recurringDetailReference'] ??
				null;
			if (!is_string($storedId) || '' === trim($storedId)) {
				return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Adyen did not return a storedPaymentMethodId.'];
			}

			return [
				'status' => 'updated',
				'paymentMethodTokenRef' => trim($storedId),
				'externalCustomerId' => $shopperRef,
				'error' => null,
			];
		} catch (\Throwable) {
			return ['status' => 'failed', 'paymentMethodTokenRef' => null, 'error' => 'Adyen session verification error.'];
		}
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function buildClient(array $credentials): Client
	{
		$isLive = 'live' === ($credentials['environment'] ?? 'test');
		$livePrefix = is_string($credentials['live_url_prefix'] ?? null) ? trim($credentials['live_url_prefix']) : null;
		if ($isLive) {
			if (null === $livePrefix || '' === $livePrefix || 1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,62}$/D', $livePrefix)) {
				throw new \InvalidArgumentException('Invalid Adyen live_url_prefix.');
			}
		} else {
			$livePrefix = null;
		}

		$client = new Client();
		$client->setXApiKey((string) ($credentials['api_key'] ?? ''));
		$client->setTimeout(15);
		$client->setEnvironment($isLive ? Environment::LIVE : Environment::TEST, $livePrefix);

		return $client;
	}
}
