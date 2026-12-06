<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsZapier\Integration;

use iikiti\CMS\Forms\Integration\FormIntegrationDispatchContext;
use iikiti\CMS\Forms\Integration\FormIntegrationProviderInterface;
use iikiti\CMS\Forms\Integration\FormIntegrationResult;
use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ZapierFormIntegrationProvider implements FormIntegrationProviderInterface
{
	public const KEY = 'zapier';

	public function __construct(
		private HttpClientInterface $httpClient,
		private PublicHttpUrlValidator $urlValidator,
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
		return 'Zapier';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Sends form submissions to a Zapier Catch Hook URL with SSRF protection.';
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): ?string
	{
		return null;
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'hookUrl' => ['type' => 'url', 'label' => 'Zapier Catch Hook URL', 'required' => true],
		];
	}

	#[\Override]
	public function dispatch(FormIntegrationDispatchContext $context): FormIntegrationResult
	{
		$hookUrl = is_string($context->config['hookUrl'] ?? null) ? trim($context->config['hookUrl']) : '';
		if ('' === $hookUrl) {
			return new FormIntegrationResult(success: false, error: 'Zapier Catch Hook URL is not configured.', retryable: false);
		}

		try {
			$hookUrl = $this->urlValidator->assertValid($hookUrl);
		} catch (\InvalidArgumentException $e) {
			return new FormIntegrationResult(success: false, error: 'Blocked Zapier URL: '.$e->getMessage(), retryable: false);
		}

		$body = [
			'form_slug' => $context->formSlug,
			'submission_id' => $context->submissionId,
			'trigger_event' => $context->triggerEvent,
			'fields' => $context->payload,
		];
		foreach ($context->fieldMapping as $src => $dest) {
			if (isset($context->payload[$src]) && '' !== trim($dest)) {
				$body[$dest] = $context->payload[$src];
			}
		}

		try {
			$safeClient = new NoPrivateNetworkHttpClient($this->httpClient);
			$response = $safeClient->request('POST', $hookUrl, [
				'timeout' => 10,
				'max_redirects' => 0,
				'json' => $body,
			]);
			$status = $response->getStatusCode();

			return new FormIntegrationResult(
				success: $status >= 200 && $status < 300,
				statusCode: $status,
				error: $status >= 300 ? sprintf('Zapier returned HTTP %d.', $status) : null,
				retryable: $status >= 500 || 429 === $status || 408 === $status,
			);
		} catch (\Throwable $e) {
			return new FormIntegrationResult(success: false, error: $e->getMessage(), retryable: true);
		}
	}
}
