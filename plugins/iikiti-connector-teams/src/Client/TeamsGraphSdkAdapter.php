<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorTeams\Client;

use iikiti\CMS\Connectors\ConnectorWebhookUrlValidator;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class TeamsGraphSdkAdapter implements TeamsClientAdapterInterface
{
	public const ALLOWED_WEBHOOK_HOSTS = ['*.webhook.office.com', '*.logic.azure.com'];
	private const GRAPH_BASE = 'https://graph.microsoft.com/v1.0';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ConnectorWebhookUrlValidator $urlValidator,
	) {
	}

	#[\Override]
	public function listJoinedTeams(#[\SensitiveParameter] string $accessToken): array
	{
		$data = $this->httpClient->request('GET', self::GRAPH_BASE.'/me/joinedTeams', [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(false);

		$teams = [];
		foreach ((array) ($data['value'] ?? []) as $team) {
			if (!is_array($team) || !is_string($team['id'] ?? null)) {
				continue;
			}
			$teams[] = [
				'id' => $team['id'],
				'displayName' => is_string($team['displayName'] ?? null) ? $team['displayName'] : $team['id'],
			];
		}

		return $teams;
	}

	#[\Override]
	public function listChannels(#[\SensitiveParameter] string $accessToken, string $teamId): array
	{
		$data = $this->httpClient->request('GET', sprintf('%s/teams/%s/channels', self::GRAPH_BASE, rawurlencode($teamId)), [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		])->toArray(false);

		$channels = [];
		foreach ((array) ($data['value'] ?? []) as $channel) {
			if (!is_array($channel) || !is_string($channel['id'] ?? null)) {
				continue;
			}
			$channels[] = [
				'id' => $channel['id'],
				'displayName' => is_string($channel['displayName'] ?? null) ? $channel['displayName'] : $channel['id'],
			];
		}

		return $channels;
	}

	#[\Override]
	public function postChannelMessage(#[\SensitiveParameter] string $accessToken, string $teamId, string $channelId, array $adaptiveCard): array
	{
		$attachmentId = bin2hex(random_bytes(8));
		$response = $this->httpClient->request(
			'POST',
			sprintf('%s/teams/%s/channels/%s/messages', self::GRAPH_BASE, rawurlencode($teamId), rawurlencode($channelId)),
			[
				'timeout' => 10,
				'max_redirects' => 0,
				'headers' => ['Authorization' => 'Bearer '.$accessToken],
				'json' => [
					'body' => [
						'contentType' => 'html',
						'content' => sprintf('<attachment id="%s"></attachment>', $attachmentId),
					],
					'attachments' => [
						[
							'id' => $attachmentId,
							'contentType' => 'application/vnd.microsoft.card.adaptive',
							'content' => json_encode($adaptiveCard, JSON_THROW_ON_ERROR),
						],
					],
				],
			],
		);
		$status = $response->getStatusCode();
		$ok = $status >= 200 && $status < 300;

		return [
			'ok' => $ok,
			'status' => $status,
			'error' => $ok ? null : sprintf('Microsoft Graph returned HTTP %d.', $status),
		];
	}

	#[\Override]
	public function postWebhook(#[\SensitiveParameter] string $webhookUrl, array $adaptiveCard): array
	{
		$safeUrl = $this->urlValidator->assertValidForHosts($webhookUrl, self::ALLOWED_WEBHOOK_HOSTS);
		$safeClient = new NoPrivateNetworkHttpClient($this->httpClient);
		$response = $safeClient->request('POST', $safeUrl, [
			'timeout' => 10,
			'max_redirects' => 0,
			'json' => [
				'type' => 'message',
				'attachments' => [
					[
						'contentType' => 'application/vnd.microsoft.card.adaptive',
						'contentUrl' => null,
						'content' => $adaptiveCard,
					],
				],
			],
		]);
		$status = $response->getStatusCode();
		$ok = $status >= 200 && $status < 300;

		return [
			'ok' => $ok,
			'status' => $status,
			'error' => $ok ? null : sprintf('Teams webhook returned HTTP %d.', $status),
		];
	}

	#[\Override]
	public function testAuth(#[\SensitiveParameter] string $accessToken): array
	{
		$response = $this->httpClient->request('GET', self::GRAPH_BASE.'/me', [
			'timeout' => 10,
			'max_redirects' => 0,
			'headers' => ['Authorization' => 'Bearer '.$accessToken],
		]);
		$status = $response->getStatusCode();
		$ok = $status >= 200 && $status < 300;

		return [
			'ok' => $ok,
			'status' => $status,
			'message' => $ok ? 'Connected to Microsoft Teams via Graph API.' : sprintf('Microsoft Graph auth check failed (HTTP %d).', $status),
		];
	}
}
