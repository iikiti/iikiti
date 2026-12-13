<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSlack\Connector;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Connectors\ChatAlertConnectorInterface;
use iikiti\CMS\Connectors\ChatAlertPayload;
use iikiti\CMS\Connectors\ConnectorDeliveryResult;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorTestResult;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\Extension\ConnectorSlack\Client\SlackClientAdapterInterface;
use iikiti\Extension\ConnectorSlack\ConnectedAccounts\SlackConnectedAccountProvider;
use iikiti\Extension\ConnectorSlack\ConnectorSlackBundle;

final readonly class SlackChatConnector implements ChatAlertConnectorInterface
{
	public const KEY = 'slack';

	public function __construct(
		private SlackClientAdapterInterface $client,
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
		return ConnectorSlackBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Slack';
	}

	#[\Override]
	public function getCategory(): string
	{
		return ConnectorBinding::CATEGORY_CHAT;
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return SlackConnectedAccountProvider::KEY;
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
			'channelId' => ['type' => 'string', 'label' => 'Slack Channel ID (for OAuth accounts)', 'required' => false],
			'events' => ['type' => 'array', 'label' => 'Editorial Events', 'required' => false],
		];
	}

	#[\Override]
	public function sendAlert(ConnectorBinding $binding, ConnectedAccount $account, ChatAlertPayload $payload): ConnectorDeliveryResult
	{
		$blocks = $this->buildBlockKitPayload($payload);

		try {
			if (ConnectedAccount::STATUS_MANUAL === $account->getStatus()) {
				$webhookUrl = $this->tokenManager->getApiKey($account);
				if (null === $webhookUrl) {
					return new ConnectorDeliveryResult(success: false, error: 'Slack Incoming Webhook URL is missing.');
				}
				$res = $this->client->postWebhook($webhookUrl, $blocks);

				return new ConnectorDeliveryResult(
					success: $res['ok'],
					httpStatus: $res['status'],
					error: $res['error'],
					retryable: !$res['ok'] && ($res['status'] >= 500 || 429 === $res['status']),
				);
			}

			$channelId = is_string($binding->getConfigJson()['channelId'] ?? null) ? trim($binding->getConfigJson()['channelId']) : '';
			if ('' === $channelId) {
				return new ConnectorDeliveryResult(success: false, error: 'Slack channelId is required for OAuth accounts.');
			}
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->postMessage($token, $channelId, $blocks);

			return new ConnectorDeliveryResult(
				success: $res['ok'],
				httpStatus: $res['status'],
				error: $res['error'],
				retryable: !$res['ok'] && ($res['status'] >= 500 || 429 === $res['status']),
			);
		} catch (\Throwable $e) {
			return new ConnectorDeliveryResult(success: false, error: ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Slack delivery failed.'), retryable: true);
		}
	}

	#[\Override]
	public function testConnection(ConnectorBinding $binding, ConnectedAccount $account): ConnectorTestResult
	{
		try {
			if (ConnectedAccount::STATUS_MANUAL === $account->getStatus()) {
				$res = $this->sendAlert($binding, $account, new ChatAlertPayload('connector.test', 'iikiti Slack Test', 'Connection test succeeded.'));

				return new ConnectorTestResult($res->success, $res->success ? 'Slack webhook test alert sent.' : ($res->error ?? 'Test failed.'), $res->httpStatus);
			}
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->testAuth($token);

			return new ConnectorTestResult($res['ok'], $res['message'], $res['status']);
		} catch (\Throwable $e) {
			return new ConnectorTestResult(false, ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Slack connection test failed.'));
		}
	}

	/** @return array<string,mixed> */
	public function buildBlockKitPayload(ChatAlertPayload $payload): array
	{
		$blocks = [
			[
				'type' => 'header',
				'text' => ['type' => 'plain_text', 'text' => mb_substr($payload->title, 0, 150)],
			],
			[
				'type' => 'section',
				'text' => ['type' => 'mrkdwn', 'text' => $payload->summary],
			],
		];

		if ([] !== $payload->fields) {
			$mrkdwnFields = [];
			foreach ($payload->fields as $label => $value) {
				$mrkdwnFields[] = ['type' => 'mrkdwn', 'text' => sprintf("*%s:*\n%s", $label, $value)];
			}
			$blocks[] = ['type' => 'section', 'fields' => array_slice($mrkdwnFields, 0, 10)];
		}

		return [
			'text' => $payload->title.': '.$payload->summary,
			'blocks' => $blocks,
		];
	}
}
