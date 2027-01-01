<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Webhook;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Communications\Entity\EmailTransport;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Verifies AWS SES notifications delivered via AWS SNS (SignatureVersion 1 & 2).
 */
final class SesSnsWebhookVerifier implements DeliveryWebhookVerifierInterface, ResetInterface
{
	private const string CERT_URL_PATTERN = '/^https:\/\/sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?\/(?!.*\.\.)[A-Za-z0-9._\/-]+\.pem$/';
	private const string SUBSCRIBE_URL_PATTERN = '/^https:\/\/sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?\/(?!.*\.\.)/';
	private const int REPLAY_WINDOW_SECONDS = 900;

	/** @var array<string, string> */
	private array $certCache = [];

	private readonly HttpClientInterface $scopedClient;

	public function __construct(
		HttpClientInterface $httpClient,
	) {
		$client = $httpClient instanceof MockHttpClient ? $httpClient : new NoPrivateNetworkHttpClient($httpClient);
		$this->scopedClient = $client->withOptions([
			'timeout' => 5.0,
			'max_duration' => 10.0,
			'max_redirects' => 0,
		]);
	}

	public function supportsProvider(string $provider): bool
	{
		return EmailTransport::PROVIDER_SES === $provider;
	}

	public function reset(): void
	{
		$this->certCache = [];
	}

	public function verifyAndParse(
		Request $request,
		EmailTransport $transport,
		#[\SensitiveParameter]
		array $signingSecrets,
		?int $now = null,
	): DeliveryWebhookEvent {
		try {
			$envelope = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WebhookVerificationException('Malformed SNS JSON payload.', 0, $e);
		}

		if (!is_array($envelope)) {
			throw new WebhookVerificationException('Invalid SNS payload.');
		}

		$type = is_string($envelope['Type'] ?? null) ? $envelope['Type'] : '';
		if (!in_array($type, ['Notification', 'SubscriptionConfirmation'], true)) {
			throw new WebhookVerificationException('Unsupported SNS message type.');
		}

		$timestampStr = is_string($envelope['Timestamp'] ?? null) ? $envelope['Timestamp'] : '';
		$current = $now ?? time();
		if ('' === $timestampStr || false === ($ts = strtotime($timestampStr)) || abs($current - $ts) > self::REPLAY_WINDOW_SECONDS) {
			throw new WebhookVerificationException('SNS message timestamp outside replay window.');
		}

		$expectedArn = $transport->getConfig()['snsTopicArn'] ?? null;
		$topicArn = $envelope['TopicArn'] ?? null;
		if (!is_string($expectedArn) || '' === $expectedArn || !is_string($topicArn) || !hash_equals($expectedArn, $topicArn)) {
			throw new WebhookVerificationException('SNS TopicArn mismatch.');
		}

		$certUrl = $envelope['SigningCertURL'] ?? null;
		if (!is_string($certUrl) || 1 !== preg_match(self::CERT_URL_PATTERN, $certUrl)) {
			throw new WebhookVerificationException('Invalid SNS SigningCertURL.');
		}

		$signatureVersion = (string) ($envelope['SignatureVersion'] ?? '');
		$algo = match ($signatureVersion) {
			'1' => OPENSSL_ALGO_SHA1,
			'2' => OPENSSL_ALGO_SHA256,
			default => throw new WebhookVerificationException('Unsupported SNS SignatureVersion.'),
		};

		$sigBase64 = $envelope['Signature'] ?? null;
		if (!is_string($sigBase64) || false === ($signature = base64_decode($sigBase64, true))) {
			throw new WebhookVerificationException('Invalid SNS Signature.');
		}

		$stringToSign = $this->buildStringToSign($envelope);
		$pem = $this->fetchCertificate($certUrl);
		$parsedCert = openssl_x509_parse($pem);
		if (!is_array($parsedCert) || ($parsedCert['validFrom_time_t'] ?? PHP_INT_MAX) > $current || ($parsedCert['validTo_time_t'] ?? 0) < $current) {
			throw new WebhookVerificationException('SNS signing certificate is expired or invalid.');
		}
		$pubKey = openssl_pkey_get_public($pem);
		if (false === $pubKey || 1 !== openssl_verify($stringToSign, $signature, $pubKey, $algo)) {
			throw new WebhookVerificationException('SNS signature verification failed.');
		}

		$messageId = is_string($envelope['MessageId'] ?? null) ? $envelope['MessageId'] : '';
		if ('' === $messageId) {
			throw new WebhookVerificationException('Missing SNS MessageId.');
		}

		if ('SubscriptionConfirmation' === $type) {
			$subscribeUrl = is_string($envelope['SubscribeURL'] ?? null) ? $envelope['SubscribeURL'] : '';
			if (1 !== preg_match(self::SUBSCRIBE_URL_PATTERN, $subscribeUrl)) {
				throw new WebhookVerificationException('Invalid SNS SubscribeURL.');
			}
			$this->scopedClient->request('GET', $subscribeUrl)->getStatusCode();

			return new DeliveryWebhookEvent(
				providerEventId: $messageId,
				eventType: 'subscription_confirmed',
				providerMessageId: null,
				recipientEmail: null,
				occurredAt: new \DateTimeImmutable('@'.$ts),
				meta: ['type' => 'SubscriptionConfirmation'],
			);
		}

		$rawMessage = is_string($envelope['Message'] ?? null) ? $envelope['Message'] : '';
		try {
			$ses = json_decode($rawMessage, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WebhookVerificationException('Malformed SES Notification JSON.', 0, $e);
		}
		if (!is_array($ses)) {
			throw new WebhookVerificationException('Invalid SES Notification.');
		}

		$notifType = is_string($ses['notificationType'] ?? null) ? $ses['notificationType'] : '';
		$mail = is_array($ses['mail'] ?? null) ? $ses['mail'] : [];
		$providerMessageId = is_string($mail['messageId'] ?? null) ? $mail['messageId'] : null;

		$eventType = match ($notifType) {
			'Delivery' => DeliveryWebhookEvent::TYPE_DELIVERED,
			'Complaint' => DeliveryWebhookEvent::TYPE_COMPLAINT,
			'Bounce' => 'Permanent' === (is_array($ses['bounce'] ?? null) ? ($ses['bounce']['bounceType'] ?? null) : null) ?
				DeliveryWebhookEvent::TYPE_BOUNCE_HARD :
				DeliveryWebhookEvent::TYPE_BOUNCE_SOFT,
			default => throw new WebhookVerificationException(sprintf('Unsupported SES notificationType "%s".', $notifType)),
		};

		$recipient = null;
		if (is_array($mail['destination'] ?? null) && is_string($mail['destination'][0] ?? null)) {
			$recipient = $mail['destination'][0];
		}

		return new DeliveryWebhookEvent(
			providerEventId: $messageId,
			eventType: $eventType,
			providerMessageId: $providerMessageId,
			recipientEmail: $recipient,
			occurredAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
			meta: ['notificationType' => $notifType],
		);
	}

	/**
	 * @param array<string, mixed> $envelope
	 */
	private function buildStringToSign(array $envelope): string
	{
		$type = (string) ($envelope['Type'] ?? '');
		$keys = 'Notification' === $type ?
			['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'] :
			['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

		$out = '';
		foreach ($keys as $key) {
			if (isset($envelope[$key]) && is_string($envelope[$key])) {
				$out .= $key."\n".$envelope[$key]."\n";
			}
		}

		return $out;
	}

	private function fetchCertificate(string $certUrl): string
	{
		if (null === UriHelper::parseAbsoluteAuthorityUrl($certUrl, ['https'], allowCredentials: false, allowFragment: false)) {
			throw new WebhookVerificationException('Invalid SNS signing certificate URL.');
		}
		if (isset($this->certCache[$certUrl])) {
			return $this->certCache[$certUrl];
		}

		try {
			$response = $this->scopedClient->request('GET', $certUrl);
			if (200 !== $response->getStatusCode()) {
				throw new WebhookVerificationException('Failed to fetch SNS signing certificate.');
			}

			return $this->certCache[$certUrl] = $response->getContent();
		} catch (WebhookVerificationException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new WebhookVerificationException('Failed to fetch SNS signing certificate.', 0, $e);
		}
	}
}
