<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSlack\Integration;

use iikiti\CMS\Connectors\ChatAlertPayload;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Forms\Integration\FormIntegrationDispatchContext;
use iikiti\CMS\Forms\Integration\FormIntegrationProviderInterface;
use iikiti\CMS\Forms\Integration\FormIntegrationResult;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\Extension\ConnectorSlack\ConnectedAccounts\SlackConnectedAccountProvider;
use iikiti\Extension\ConnectorSlack\Connector\SlackChatConnector;
use iikiti\Extension\ConnectorSlack\ConnectorSlackBundle;

final readonly class SlackFormIntegrationProvider implements FormIntegrationProviderInterface
{
	public const KEY = 'slack';

	public function __construct(
		private ConnectedAccountRepository $accounts,
		private SlackChatConnector $connector,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Slack';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Posts form submission alerts to a Slack channel or Incoming Webhook via a Connected Account.';
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return SlackConnectedAccountProvider::KEY;
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'channelId' => ['type' => 'string', 'label' => 'Slack Channel ID (OAuth accounts)', 'required' => false],
			'maskFields' => ['type' => 'array', 'label' => 'Field Names to Mask', 'required' => false],
		];
	}

	#[\Override]
	public function dispatch(FormIntegrationDispatchContext $context): FormIntegrationResult
	{
		if (null === $context->connectedAccountId) {
			return new FormIntegrationResult(success: false, error: 'No Slack Connected Account assigned.', retryable: false);
		}
		$account = $this->accounts->find($context->connectedAccountId);
		if (!$account instanceof ConnectedAccount) {
			return new FormIntegrationResult(success: false, error: 'Slack Connected Account not found.', retryable: false);
		}

		$masked = array_map('strval', (array) ($context->config['maskFields'] ?? []));
		$fields = [];
		foreach ($context->payload as $key => $val) {
			$fields[$key] = in_array($key, $masked, true) ? '••••••' : (is_scalar($val) ? mb_substr((string) $val, 0, 200) : '[complex]');
		}

		$binding = new ConnectorBinding(
			$context->siteId,
			ConnectorSlackBundle::PLUGIN_SLUG,
			SlackChatConnector::KEY,
			(int) $account->getId(),
			ConnectorBinding::CATEGORY_CHAT,
			'Form '.$context->formSlug,
		);
		$binding->setConfigJson($context->config);

		$result = $this->connector->sendAlert(
			$binding,
			$account,
			new ChatAlertPayload(
				eventKey: 'form.submitted',
				title: sprintf('New Form Submission: %s', $context->formSlug),
				summary: sprintf('Submission #%d received on form "%s".', $context->submissionId, $context->formSlug),
				fields: $fields,
			),
		);

		return new FormIntegrationResult(
			success: $result->success,
			statusCode: $result->httpStatus,
			error: $result->error,
			retryable: $result->retryable,
		);
	}
}
