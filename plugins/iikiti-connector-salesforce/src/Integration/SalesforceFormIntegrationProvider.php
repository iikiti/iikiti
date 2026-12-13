<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSalesforce\Integration;

use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Forms\Integration\FormIntegrationDispatchContext;
use iikiti\CMS\Forms\Integration\FormIntegrationProviderInterface;
use iikiti\CMS\Forms\Integration\FormIntegrationResult;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\Extension\ConnectorSalesforce\ConnectedAccounts\SalesforceConnectedAccountProvider;
use iikiti\Extension\ConnectorSalesforce\Connector\SalesforceCrmConnector;
use iikiti\Extension\ConnectorSalesforce\ConnectorSalesforceBundle;

final readonly class SalesforceFormIntegrationProvider implements FormIntegrationProviderInterface
{
	public const KEY = 'salesforce';

	public function __construct(
		private ConnectedAccountRepository $accounts,
		private SalesforceCrmConnector $connector,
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
		return 'Salesforce CRM';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Syncs form submissions to Salesforce Leads or Contacts with consent gating.';
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return SalesforceConnectedAccountProvider::KEY;
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'sObject' => ['type' => 'string', 'label' => 'Target sObject (Lead|Contact)', 'required' => false],
			'consentField' => ['type' => 'string', 'label' => 'Opt-in Consent Field Name', 'required' => false],
		];
	}

	#[\Override]
	public function dispatch(FormIntegrationDispatchContext $context): FormIntegrationResult
	{
		if (null === $context->connectedAccountId) {
			return new FormIntegrationResult(success: false, error: 'No Salesforce Connected Account assigned.', retryable: false);
		}
		$account = $this->accounts->find($context->connectedAccountId);
		if (!$account instanceof ConnectedAccount) {
			return new FormIntegrationResult(success: false, error: 'Salesforce Connected Account not found.', retryable: false);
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
			ConnectorSalesforceBundle::PLUGIN_SLUG,
			SalesforceCrmConnector::KEY,
			(int) $account->getId(),
			ConnectorBinding::CATEGORY_CRM,
			'Form '.$context->formSlug,
		);
		$binding->setConfigJson($context->config);
		$res = $this->connector->pushRecord($binding, $account, 'form.submitted', $record);

		return new FormIntegrationResult(
			success: $res->success,
			statusCode: $res->httpStatus,
			error: $res->error,
			retryable: $res->retryable,
		);
	}
}
