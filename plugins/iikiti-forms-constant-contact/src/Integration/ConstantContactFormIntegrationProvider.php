<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsConstantContact\Integration;

use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Forms\Integration\FormIntegrationDispatchContext;
use iikiti\CMS\Forms\Integration\FormIntegrationProviderInterface;
use iikiti\CMS\Forms\Integration\FormIntegrationResult;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\Extension\FormsConstantContact\ConnectedAccounts\ConstantContactConnectedAccountProvider;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ConstantContactFormIntegrationProvider implements FormIntegrationProviderInterface
{
	public const KEY = 'constant_contact';
	private const SIGNUP_URL = 'https://api.cc.email/v3/contacts/sign_up_form';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ConnectedAccountRepository $accounts,
		private ConnectedAccountTokenManager $tokenManager,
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
		return 'Constant Contact';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Subscribes form submitters to Constant Contact v3 lists using a Connected Account.';
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): ?string
	{
		return ConstantContactConnectedAccountProvider::KEY;
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'listIds' => ['type' => 'array', 'label' => 'Contact List IDs', 'required' => true],
			'consentField' => ['type' => 'string', 'label' => 'Opt-in Consent Field Name', 'required' => false],
		];
	}

	#[\Override]
	public function dispatch(FormIntegrationDispatchContext $context): FormIntegrationResult
	{
		if (null === $context->connectedAccountId) {
			return new FormIntegrationResult(success: false, error: 'No Constant Contact Connected Account assigned.', retryable: false);
		}
		$account = $this->accounts->find($context->connectedAccountId);
		if (!$account instanceof ConnectedAccount) {
			return new FormIntegrationResult(success: false, error: 'Constant Contact Connected Account not found.', retryable: false);
		}

		// Respect explicit opt-in consent field when configured.
		$consentField = is_string($context->config['consentField'] ?? null) ? trim($context->config['consentField']) : '';
		if ('' !== $consentField) {
			$consentVal = $context->payload[$consentField] ?? null;
			$accepted = is_array($consentVal) ? (bool) ($consentVal['accepted'] ?? false) : filter_var($consentVal, FILTER_VALIDATE_BOOLEAN);
			if (!$accepted) {
				return new FormIntegrationResult(success: true, statusCode: 204, responseMeta: ['skipped' => 'consent_not_granted']);
			}
		}

		$emailField = $context->fieldMapping['email_address'] ?? 'email';
		$email = is_string($context->payload[$emailField] ?? null) ? trim($context->payload[$emailField]) : '';
		if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return new FormIntegrationResult(success: false, error: 'No valid email address found in submission.', retryable: false);
		}

		$listIds = array_values(array_filter((array) ($context->config['listIds'] ?? []), 'is_string'));
		if ([] === $listIds) {
			return new FormIntegrationResult(success: false, error: 'At least one Constant Contact list ID is required.', retryable: false);
		}

		$body = [
			'email_address' => $email,
			'list_memberships' => $listIds,
		];
		foreach (['first_name', 'last_name', 'phone_number', 'company_name'] as $ccKey) {
			$src = $context->fieldMapping[$ccKey] ?? null;
			if (is_string($src) && is_scalar($context->payload[$src] ?? null) && '' !== trim((string) $context->payload[$src])) {
				$body[$ccKey] = trim((string) $context->payload[$src]);
			}
		}

		try {
			$accessToken = $this->tokenManager->getValidAccessToken($account);
			$response = $this->httpClient->request('POST', self::SIGNUP_URL, [
				'timeout' => 10,
				'headers' => ['Authorization' => 'Bearer '.$accessToken],
				'json' => $body,
			]);
			$status = $response->getStatusCode();

			return new FormIntegrationResult(
				success: $status >= 200 && $status < 300,
				statusCode: $status,
				error: $status >= 300 ? sprintf('Constant Contact returned HTTP %d.', $status) : null,
				retryable: $status >= 500 || 429 === $status,
			);
		} catch (\Throwable $e) {
			return new FormIntegrationResult(success: false, error: $e->getMessage(), retryable: true);
		}
	}
}
