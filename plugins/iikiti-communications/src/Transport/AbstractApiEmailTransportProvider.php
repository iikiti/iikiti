<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reusable base class for HTTP REST API email relay providers (SES, SendGrid, Mailgun, Postmark, Resend).
 * Enforces SSRF hardening, HTTPS-only endpoints, UTF-8 JSON encoding, bounded timeouts, and zero redirects.
 */
abstract class AbstractApiEmailTransportProvider extends AbstractEmailTransportProvider
{
	private readonly HttpClientInterface $scopedClient;

	public function __construct(
		private readonly EmailHttpClientFactory $httpClientFactory,
		protected readonly CommunicationsSecretStore $secretStore,
	) {
		$this->scopedClient = $this->httpClientFactory->create();
	}

	protected function requireSecret(EmailTransport $transport, string $secretKey, string $label): string
	{
		$value = $this->secretStore->getString($transport, $secretKey);
		if (null === $value || '' === trim($value)) {
			throw new \RuntimeException(sprintf('Missing %s credential for %s transport.', $label, $this->getLabel()));
		}

		return $value;
	}

	/**
	 * Sends an HTTPS JSON request with explicit UTF-8 charset and strict error handling.
	 *
	 * @param array<string, mixed>  $payload
	 * @param array<string, string> $headers
	 */
	protected function sendJsonRequest(
		string $method,
		string $url,
		array $payload,
		array $headers = [],
		?string $authBasic = null,
	): ResponseInterface {
		$this->httpClientFactory->assertHttpsUrl($url);
		$body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

		$options = [
			'headers' => array_merge([
				'Content-Type' => 'application/json; charset=utf-8',
				'Accept' => 'application/json',
			], $headers),
			'body' => $body,
		];
		if (null !== $authBasic) {
			$options['auth_basic'] = $authBasic;
		}

		return $this->scopedClient->request($method, $url, $options);
	}

	/**
	 * Sends an HTTPS request with a raw body (multipart, raw MIME, or SigV4-signed JSON).
	 *
	 * @param array<string, mixed> $options
	 */
	protected function sendRawRequest(string $method, string $url, array $options = []): ResponseInterface
	{
		$this->httpClientFactory->assertHttpsUrl($url);

		return $this->scopedClient->request($method, $url, $options);
	}

	protected function assertSuccessResponse(ResponseInterface $response, string $context): void
	{
		$status = $response->getStatusCode();
		if ($status >= 200 && $status < 300) {
			return;
		}

		$raw = '';
		try {
			$raw = $response->getContent(false);
		} catch (\Throwable) {
			// Ignore body read failures; report status only.
		}

		$detail = self::sanitizeProviderError($raw, sprintf('%s returned HTTP %d.', $context, $status));
		throw new \RuntimeException(sprintf('%s failed (HTTP %d): %s', $context, $status, $detail));
	}
}
