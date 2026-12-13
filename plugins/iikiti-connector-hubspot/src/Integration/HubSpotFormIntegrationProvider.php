<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorHubSpot\Integration;

use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Forms\Integration\FormIntegrationDispatchContext;
use iikiti\CMS\Forms\Integration\FormIntegrationProviderInterface;
use iikiti\CMS\Forms\Integration\FormIntegrationResult;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\Extension\ConnectorHubSpot\ConnectedAccounts\HubSpotConnectedAccountProvider;
use iikiti\Extension\ConnectorHubSpot\Connector\HubSpotCrmConnector;
use iikiti\Extension\ConnectorHubSpot\ConnectorHubSpotBundle;

final readonly class HubSpotFormIntegrationProvider implements FormIntegrationProviderInterface
{
	public const KEY = 'hubspot';

	public function __construct(
		private ConnectedAccountRepository $accounts,
		private HubSpotCrmConnector $connector,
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
		return 'HubSpot CRM';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Syncs form submissions to HubSpot CRM contacts with consent gating.';
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return HubSpotConnectedAccountProvider::KEY;
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'consentField' => ['type' => 'string', 'label' => 'Opt-in Consent Field Name', 'required' => false],
		];
	}

	#[\Override]
	public function dispatch(FormIntegrationDispatchContext $context): FormIntegrationResult
	{
		if (null === $context->connectedAccountId) {
			return new FormIntegrationResult(success: false, error: 'No HubSpot Connected Account assigned.', retryable: false);
		}
		$account = $this->accounts->find($context->connectedAccountId);
		if (!$account instanceof ConnectedAccount) {
			return new FormIntegrationResult(success: false, error: 'HubSpot Connected Account not found.', retryable: false);
		}

		$consentField = is_string($context->config['consentField'] ?? null) ? trim($context->config['consentField']) : '';
		if ('' !== $consentField) {
			$val = $context->payload[$consentField] ?? null;
			$accepted = is_array($val) ? (bool) ($val['accepted'] ?? false) : filter_var($val, FILTER_VALIDATE_BOOLEAN);
			if (!$accepted) {
				return new FormIntegrationResult(success: true, statusCode: 204, responseMeta: ['skipped' => 'consent_not_granted']);
			}
		}

		$emailField = $context->fieldMapping['email'] ?? 'email';
		$record = [
			'email' => is_scalar($context->payload[$emailField] ?? null) ? (string) $context->payload[$emailField] : '',
		];
		foreach (['firstname', 'lastname', 'company', 'phone'] as $key) {
			$src = $context->fieldMapping[$key] ?? $key;
			if (is_scalar($context->payload[$src] ?? null)) {
				$record[$key] = (string) $context->payload[$src];
			}
		}

		$binding = new ConnectorBinding(
			$context->siteId,
			ConnectorHubSpotBundle::PLUGIN_SLUG,
			HubSpotCrmConnector::KEY,
			(int) $account->getId(),
			ConnectorBinding::CATEGORY_CRM,
			'Form '.$context->formSlug,
		);
		$res = $this->connector->pushRecord($binding, $account, 'form.submitted', $record);

		return new FormIntegrationResult(
			success: $res->success,
			statusCode: $res->httpStatus,
			error: $res->error,
			retryable: $res->retryable,
		);
	}
}
