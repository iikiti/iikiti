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
			$req->setAmount((new Amount())->setCurrency($amount->currencyCode)->setValue($amount->amountMinor));
			$req->setReturnUrl(is_string($context['return_url'] ?? null) ? $context['return_url'] : 'https://localhost/checkout/return');

			$res = $api->payments($req, ['idempotencyKey' => $idempotencyKey]);
			$ref = $res->getPspReference();
			$code = $res->getResultCode();

			return [
				'status' => in_array($code, ['Authorised', 'Pending', 'Received'], true) ? 'authorized' : 'failed',
				'reference' => is_string($ref) ? $ref : null,
				'message' => in_array($code, ['Authorised', 'Pending', 'Received'], true) ? null : (string) $res->getRefusalReason(),
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Adyen authorize error: '.$e->getMessage()];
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
			$req->setAmount((new Amount())->setCurrency($amount->currencyCode)->setValue($amount->amountMinor));
			$req->setReference($idempotencyKey);

			$res = $api->captureAuthorisedPayment($pspReference, $req, ['idempotencyKey' => $idempotencyKey]);

			return [
				'status' => 'received' === $res->getStatus() ? 'captured' : 'failed',
				'reference' => $res->getPspReference(),
				'message' => null,
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => $pspReference, 'message' => 'Adyen capture error: '.$e->getMessage()];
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
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => $pspReference, 'message' => 'Adyen void error: '.$e->getMessage()];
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
			$req->setAmount((new Amount())->setCurrency($amount->currencyCode)->setValue($amount->amountMinor));
			$req->setReference($idempotencyKey);

			$res = $api->refundCapturedPayment($pspReference, $req, ['idempotencyKey' => $idempotencyKey]);

			return [
				'status' => 'received' === $res->getStatus() ? 'refunded' : 'failed',
				'reference' => $res->getPspReference(),
				'message' => null,
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => $pspReference, 'message' => 'Adyen refund error: '.$e->getMessage()];
		}
	}

	#[\Override]
	public function chargeStoredMethod(array $credentials, #[\SensitiveParameter] string $storedPaymentMethodId, Money $amount, string $idempotencyKey): array
	{
		try {
			$client = $this->buildClient($credentials);
			$api = new PaymentsApi($client);
			$req = new PaymentRequest();
			$req->setMerchantAccount((string) ($credentials['merchant_account'] ?? ''));
			$req->setReference($idempotencyKey);
			$req->setAmount((new Amount())->setCurrency($amount->currencyCode)->setValue($amount->amountMinor));
			$req->setShopperInteraction(PaymentRequest::SHOPPER_INTERACTION_CONT_AUTH);
			$req->setRecurringProcessingModel(PaymentRequest::RECURRING_PROCESSING_MODEL_SUBSCRIPTION);
			$req->setPaymentMethod(new CheckoutPaymentMethod((new CardDetails())->setStoredPaymentMethodId($storedPaymentMethodId)));
			$req->setReturnUrl('https://localhost/checkout/return');

			$res = $api->payments($req, ['idempotencyKey' => $idempotencyKey]);
			$code = $res->getResultCode();

			return [
				'status' => 'Authorised' === $code ? 'captured' : 'failed',
				'reference' => $res->getPspReference(),
				'message' => 'Authorised' === $code ? null : (string) $res->getRefusalReason(),
			];
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'reference' => null, 'message' => 'Adyen recurring charge error: '.$e->getMessage()];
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
