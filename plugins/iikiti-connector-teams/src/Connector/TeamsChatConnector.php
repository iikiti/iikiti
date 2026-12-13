<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorTeams\Connector;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Connectors\ChatAlertConnectorInterface;
use iikiti\CMS\Connectors\ChatAlertPayload;
use iikiti\CMS\Connectors\ConnectorDeliveryResult;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorTestResult;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\ConnectorTeams\Client\TeamsClientAdapterInterface;
use iikiti\Extension\ConnectorTeams\ConnectedAccounts\TeamsConnectedAccountProvider;
use iikiti\Extension\ConnectorTeams\ConnectorTeamsBundle;

final readonly class TeamsChatConnector implements ChatAlertConnectorInterface
{
	public const KEY = 'microsoft_teams';

	public function __construct(
		private TeamsClientAdapterInterface $client,
		private ConnectedAccountTokenManager $tokenManager,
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
		return ConnectorTeamsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Microsoft Teams';
	}

	#[\Override]
	public function getCategory(): string
	{
		return ConnectorBinding::CATEGORY_CHAT;
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return TeamsConnectedAccountProvider::KEY;
	}

	#[\Override]
	public function getSupportedDirections(): array
	{
		return [ConnectorBinding::DIRECTION_OUTBOUND];
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'teamId' => ['type' => 'string', 'label' => 'Team ID (OAuth accounts)', 'required' => false],
			'channelId' => ['type' => 'string', 'label' => 'Channel ID (OAuth accounts)', 'required' => false],
			'events' => ['type' => 'array', 'label' => 'Editorial Events', 'required' => false],
		];
	}

	#[\Override]
	public function sendAlert(ConnectorBinding $binding, ConnectedAccount $account, ChatAlertPayload $payload): ConnectorDeliveryResult
	{
		$card = $this->buildAdaptiveCard($payload);

		try {
			if (ConnectedAccount::STATUS_MANUAL === $account->getStatus()) {
				$webhookUrl = $this->tokenManager->getApiKey($account);
				if (null === $webhookUrl) {
					return new ConnectorDeliveryResult(success: false, error: 'Microsoft Teams Incoming Webhook URL is missing.');
				}
				$res = $this->client->postWebhook($webhookUrl, $card);

				return new ConnectorDeliveryResult(
					success: $res['ok'],
					httpStatus: $res['status'],
					error: $res['error'],
					retryable: !$res['ok'] && ($res['status'] >= 500 || 429 === $res['status']),
				);
			}

			$teamId = is_string($binding->getConfigJson()['teamId'] ?? null) ? trim($binding->getConfigJson()['teamId']) : '';
			$channelId = is_string($binding->getConfigJson()['channelId'] ?? null) ? trim($binding->getConfigJson()['channelId']) : '';
			if ('' === $teamId || '' === $channelId) {
				return new ConnectorDeliveryResult(success: false, error: 'teamId and channelId are required for OAuth Teams accounts.');
			}
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->postChannelMessage($token, $teamId, $channelId, $card);

			return new ConnectorDeliveryResult(
				success: $res['ok'],
				httpStatus: $res['status'],
				error: $res['error'],
				retryable: !$res['ok'] && ($res['status'] >= 500 || 429 === $res['status']),
			);
		} catch (\Throwable $e) {
			return new ConnectorDeliveryResult(success: false, error: ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Teams delivery failed.'), retryable: true);
		}
	}

	#[\Override]
	public function testConnection(ConnectorBinding $binding, ConnectedAccount $account): ConnectorTestResult
	{
		try {
			if (ConnectedAccount::STATUS_MANUAL === $account->getStatus()) {
				$res = $this->sendAlert($binding, $account, new ChatAlertPayload('connector.test', 'iikiti Teams Test', 'Connection test succeeded.'));

				return new ConnectorTestResult($res->success, $res->success ? 'Teams webhook test alert sent.' : ($res->error ?? 'Test failed.'), $res->httpStatus);
			}
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->testAuth($token);

			return new ConnectorTestResult($res['ok'], $res['message'], $res['status']);
		} catch (\Throwable $e) {
			return new ConnectorTestResult(false, ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Teams connection test failed.'));
		}
	}

	/** @return array<string,mixed> */
	public function buildAdaptiveCard(ChatAlertPayload $payload): array
	{
		$facts = [];
		foreach ($payload->fields as $k => $v) {
			$facts[] = ['title' => $k, 'value' => $v];
		}

		$body = [
			['type' => 'TextBlock', 'size' => 'Medium', 'weight' => 'Bolder', 'text' => $payload->title],
			['type' => 'TextBlock', 'wrap' => true, 'text' => $payload->summary],
		];
		if ([] !== $facts) {
			$body[] = ['type' => 'FactSet', 'facts' => array_slice($facts, 0, 12)];
		}

		return [
			'$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
			'type' => 'AdaptiveCard',
			'version' => '1.4',
			'body' => $body,
		];
	}
}
