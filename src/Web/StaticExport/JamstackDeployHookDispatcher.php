<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\StaticExport;

use iikiti\CMS\Entity\Object\StaticExportTarget;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use iikiti\CMS\Webhook\StandardWebhookSigner;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Dispatches SSRF-hardened JAMstack deploy-hook triggers (Vercel, Netlify,
 * Cloudflare Pages, GitHub Actions repository_dispatch, and Standard Webhooks
 * signed custom endpoints).
 */
final readonly class JamstackDeployHookDispatcher
{
	private const int TIMEOUT_SECONDS = 15;
	private const int MAX_RESPONSE_BYTES = 4096;

	public function __construct(
		private HttpClientInterface $httpClient,
		private PublicHttpUrlValidator $urlValidator,
		private StandardWebhookSigner $signer,
		private ?SecretsApi $secrets = null,
	) {
	}

	/**
	 * @param list<string> $affectedPaths
	 * @param list<string> $locales
	 *
	 * @return array{status:int,provider:string,responseSnippet:string}
	 */
	public function dispatch(StaticExportTarget $target, int $siteId, array $affectedPaths = [], array $locales = []): array
	{
		$provider = $target->getProvider();
		$webhookUrl = $this->readSecret($target, 'webhook_url');
		$signingSecret = $this->readSecret($target, 'signing_secret');
		$authToken = $this->readSecret($target, 'auth_token');

		if ('github' === $provider) {
			$repo = $target->getGithubRepo();
			if (null === $repo || 1 !== preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D', $repo)) {
				throw new \InvalidArgumentException('GitHub deploy hook requires a valid owner/repo value.');
			}
			$webhookUrl = sprintf('https://api.github.com/repos/%s/dispatches', $repo);
		}

		if (null === $webhookUrl || '' === trim($webhookUrl)) {
			throw new \InvalidArgumentException('Deploy hook URL is not configured.');
		}

		$validatedUrl = $this->urlValidator->assertValid($webhookUrl);

		$eventPayload = [
			'event' => 'content.updated',
			'siteId' => $siteId,
			'targetId' => (int) ($target->getId() ?? 0),
			'paths' => array_values(array_unique($affectedPaths)),
			'locales' => array_values(array_unique($locales)),
			'timestamp' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
		];

		$body = match ($provider) {
			'github' => json_encode([
				'event_type' => 'iikiti_content_update',
				'client_payload' => $eventPayload,
			], JSON_THROW_ON_ERROR),
			default => json_encode($eventPayload, JSON_THROW_ON_ERROR),
		};

		$headers = [
			'Content-Type' => 'application/json; charset=utf-8',
			'User-Agent' => 'iikiti-static-export/1.0',
			'X-Iikiti-Event' => 'content.updated',
		];

		if ('github' === $provider && null !== $authToken && '' !== $authToken) {
			$headers['Authorization'] = 'Bearer '.$authToken;
			$headers['Accept'] = 'application/vnd.github+json';
		} elseif ('custom' === $provider && null !== $signingSecret && '' !== $signingSecret) {
			$signed = $this->signer->signHeaders($body, $signingSecret);
			foreach ($signed as $k => $v) {
				$headers[$k] = $v;
			}
		}

		$safeClient = new NoPrivateNetworkHttpClient($this->httpClient);
		$response = $safeClient->request('POST', $validatedUrl, [
			'headers' => $headers,
			'body' => $body,
			'max_redirects' => 0,
			'timeout' => self::TIMEOUT_SECONDS,
		]);

		$status = $response->getStatusCode();
		$snippet = '';
		try {
			$snippet = substr($response->getContent(false), 0, self::MAX_RESPONSE_BYTES);
		} catch (\Throwable) {
			// Ignore unreadable response body.
		}

		if ($status < 200 || $status >= 300) {
			throw new \RuntimeException(sprintf('Deploy hook returned HTTP %d: %s', $status, substr($snippet, 0, 200)));
		}

		return [
			'status' => $status,
			'provider' => $provider,
			'responseSnippet' => $snippet,
		];
	}

	private function readSecret(StaticExportTarget $target, string $key): ?string
	{
		if (null === $this->secrets) {
			return null;
		}
		try {
			$value = $this->secrets->get($target, $key);

			return is_string($value) && '' !== $value ? $value : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
