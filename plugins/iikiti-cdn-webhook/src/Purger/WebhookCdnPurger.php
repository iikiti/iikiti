<?php

declare(strict_types=1);

namespace iikiti\Extension\CdnWebhook\Purger;

use iikiti\CMS\Cache\Edge\Attribute\AsCdnPurger;
use iikiti\CMS\Cache\Edge\CacheTagHeaderFormat;
use iikiti\CMS\Cache\Edge\CdnPurgerInterface;
use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Cache\Edge\PurgeResult;
use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use iikiti\CMS\Webhook\StandardWebhookSigner;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCdnPurger('webhook')]
final readonly class WebhookCdnPurger implements CdnPurgerInterface
{
	private HttpClientInterface $httpClient;
	private StandardWebhookSigner $signer;
	private PublicHttpUrlValidator $urlValidator;

	public function __construct(
		HttpClientInterface $httpClient,
		?StandardWebhookSigner $signer = null,
		?PublicHttpUrlValidator $urlValidator = null,
		bool $allowPrivateNetwork = false,
	) {
		$this->httpClient = $allowPrivateNetwork ? $httpClient : new NoPrivateNetworkHttpClient($httpClient);
		$this->signer = $signer ?? new StandardWebhookSigner();
		$this->urlValidator = $urlValidator ?? new PublicHttpUrlValidator();
	}

	public function tagHeaderFormat(array $config = []): CacheTagHeaderFormat
	{
		$raw = $config['headerFormat'] ?? null;

		return is_string($raw) ? (CacheTagHeaderFormat::tryFrom($raw) ?? CacheTagHeaderFormat::CacheTag) : CacheTagHeaderFormat::CacheTag;
	}

	public function maxTagsPerRequest(): int
	{
		return 100;
	}

	public function validateConfig(array $config): array
	{
		$url = $config['url'] ?? null;
		if (!is_string($url)) {
			throw new \InvalidArgumentException('Webhook purger requires an HTTPS url.');
		}
		$validatedUrl = $this->urlValidator->assertValid($url);

		$format = $config['headerFormat'] ?? CacheTagHeaderFormat::CacheTag->value;
		if (!is_string($format) || null === CacheTagHeaderFormat::tryFrom($format)) {
			throw new \InvalidArgumentException('Invalid headerFormat for webhook purger.');
		}

		return [
			'url' => $validatedUrl,
			'headerFormat' => $format,
		];
	}

	public function purgeTags(PurgeContext $context, array $tags): PurgeResult
	{
		return $this->send($context, [
			'siteId' => $context->site->getId(),
			'action' => 'purge_tags',
			'tags' => $tags,
			'urls' => [],
			'all' => false,
		], count($tags));
	}

	public function purgeUrls(PurgeContext $context, array $urls): PurgeResult
	{
		return $this->send($context, [
			'siteId' => $context->site->getId(),
			'action' => 'purge_urls',
			'tags' => [],
			'urls' => $urls,
			'all' => false,
		], count($urls));
	}

	public function purgeAll(PurgeContext $context): PurgeResult
	{
		return $this->send($context, [
			'siteId' => $context->site->getId(),
			'action' => 'purge_all',
			'tags' => [],
			'urls' => [],
			'all' => true,
		], 1);
	}

	public function testConnection(PurgeContext $context): PurgeResult
	{
		return $this->send($context, [
			'siteId' => $context->site->getId(),
			'action' => 'test',
			'tags' => [],
			'urls' => [],
			'all' => false,
		], 0);
	}

	/** @param array<string,mixed> $body */
	private function send(PurgeContext $context, array $body, int $count): PurgeResult
	{
		$url = is_string($context->config['url'] ?? null) ? $context->config['url'] : '';
		try {
			$url = $this->urlValidator->assertValid($url);
		} catch (\InvalidArgumentException $exception) {
			return PurgeResult::failure('webhook', $exception->getMessage(), retryable: false);
		}

		$secret = $context->getSecret();
		if (null === $secret) {
			return PurgeResult::failure('webhook', 'Webhook signing secret is not configured.', retryable: false);
		}

		$payload = json_encode($body, JSON_THROW_ON_ERROR);
		$headers = array_merge(
			['Content-Type' => 'application/json'],
			$this->signer->signHeaders($payload, $secret),
		);

		try {
			$response = $this->httpClient->request('POST', $url, [
				'headers' => $headers,
				'body' => $payload,
				'max_redirects' => 0,
				'timeout' => 5.0,
			]);
			$status = $response->getStatusCode();
			if ($status >= 200 && $status < 300) {
				return PurgeResult::ok('webhook', $count, $status);
			}

			return PurgeResult::failure(
				'webhook',
				sprintf('Webhook endpoint returned HTTP %d.', $status),
				httpStatus: $status,
				retryable: $status >= 500 || 429 === $status,
			);
		} catch (\Throwable) {
			return PurgeResult::failure('webhook', 'Webhook transport error.', retryable: true);
		}
	}
}
