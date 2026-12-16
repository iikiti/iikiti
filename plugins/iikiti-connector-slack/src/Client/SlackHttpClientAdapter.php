<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSlack\Client;

use iikiti\CMS\Connectors\ConnectorWebhookUrlValidator;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SlackHttpClientAdapter implements SlackClientAdapterInterface
{
	public const ALLOWED_WEBHOOK_HOSTS = ['hooks.slack.com', 'hooks.gov-slack.com'];
	private const API_BASE = 'https://slack.com/api';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ConnectorWebhookUrlValidator $urlValidator,
	) {
	}

	#[\Override]
	public function listChannels(#[\SensitiveParameter] string $accessToken): array
	{
		$data = $this->httpClient->request('GET', self::API_BASE.'/conversations.list', [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'query' => ['types' => 'public_channel,private_channel', 'limit' => 200],
		])->toArray(false);

		$channels = [];
		foreach ((array) ($data['channels'] ?? []) as $channel) {
			if (!is_array($channel) || !is_string($channel['id'] ?? null)) {
				continue;
			}
			$channels[] = [
				'id' => $channel['id'],
				'name' => is_string($channel['name'] ?? null) ? '#'.$channel['name'] : $channel['id'],
			];
		}

		return $channels;
	}

	#[\Override]
	public function postMessage(#[\SensitiveParameter] string $accessToken, string $channelId, array $payload): array
	{
		$body = array_merge(['channel' => $channelId], $payload);
		$response = $this->httpClient->request('POST', self::API_BASE.'/chat.postMessage', [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
			'json' => $body,
		]);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		$ok = $status >= 200 && $status < 300 && (bool) ($data['ok'] ?? false);

		return [
			'ok' => $ok,
			'status' => $status,
			'error' => $ok ? null : (is_string($data['error'] ?? null) ? $data['error'] : sprintf('Slack returned HTTP %d', $status)),
		];
	}

	#[\Override]
	public function postWebhook(#[\SensitiveParameter] string $webhookUrl, array $payload): array
	{
		$safeUrl = $this->urlValidator->assertValidForHosts($webhookUrl, self::ALLOWED_WEBHOOK_HOSTS);
		$safeClient = new NoPrivateNetworkHttpClient($this->httpClient);
		$response = $safeClient->request('POST', $safeUrl, [
			'timeout' => 10,
			'max_redirects' => 0,
			'json' => $payload,
		]);
		$status = $response->getStatusCode();
		$ok = $status >= 200 && $status < 300;

		return [
			'ok' => $ok,
			'status' => $status,
			'error' => $ok ? null : sprintf('Slack webhook returned HTTP %d.', $status),
		];
	}

	#[\Override]
	public function testAuth(#[\SensitiveParameter] string $accessToken): array
	{
		$response = $this->httpClient->request('POST', self::API_BASE.'/auth.test', [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		]);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		$ok = $status >= 200 && $status < 300 && (bool) ($data['ok'] ?? false);

		return [
			'ok' => $ok,
			'status' => $status,
			'message' => $ok ?
				sprintf('Connected to Slack workspace "%s".', is_string($data['team'] ?? null) ? $data['team'] : 'unknown') :
				(is_string($data['error'] ?? null) ? 'Slack auth.test failed: '.$data['error'] : 'Slack auth.test failed.'),
		];
	}
}
