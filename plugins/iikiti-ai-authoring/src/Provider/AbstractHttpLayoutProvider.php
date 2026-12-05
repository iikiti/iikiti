<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Base HTTP LLM layout provider with SSRF-safe DNS/IP pinning, disabled
 * redirects, bounded response size, and strict JSON extraction.
 */
abstract class AbstractHttpLayoutProvider implements AiLayoutProviderInterface
{
	private const MAX_RESPONSE_BYTES = 2_097_152;

	public function __construct(
		protected readonly HttpClientInterface $httpClient,
	) {
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	protected function postJson(string $url, array $options, AiAuthoringConfig $config, ?int $timeoutOverride = null): array
	{
		$resolved = AiAuthoringConfig::validateAndResolveEndpointUrl(
			$url,
			'endpoint',
			resolveDns: true,
			allowLoopbackHttp: $config->isLoopbackAllowed(),
		);

		$timeout = $timeoutOverride ?? $config->timeoutSeconds;
		$requestOptions = array_merge($options, [
			'max_redirects' => 0,
			'timeout' => (float) max(5, $timeout),
		]);
		if (null !== $resolved['resolvedIp']) {
			$requestOptions['resolve'] = [$resolved['host'] => $resolved['resolvedIp']];
		}

		$response = $this->httpClient->request('POST', $url, $requestOptions);
		$status = $response->getStatusCode();
		if ($status >= 400) {
			$response->cancel();
			throw new \RuntimeException(sprintf('AI authoring API returned HTTP %d.', $status));
		}

		$headers = $response->getHeaders(false);
		$contentLength = $headers['content-length'][0] ?? null;
		if (is_numeric($contentLength) && (int) $contentLength > self::MAX_RESPONSE_BYTES) {
			$response->cancel();
			throw new \RuntimeException('AI authoring API response exceeded 2 MB size limit.');
		}

		$content = '';
		foreach ($this->httpClient->stream($response) as $chunk) {
			$content .= $chunk->getContent();
			if (strlen($content) > self::MAX_RESPONSE_BYTES) {
				$response->cancel();
				throw new \RuntimeException('AI authoring API response exceeded 2 MB size limit.');
			}
		}

		try {
			$decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new \RuntimeException('AI authoring API returned malformed JSON.');
		}

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * Strips optional markdown code fences and decodes a JSON object string.
	 *
	 * @return array<string,mixed>
	 */
	protected function decodeModelJson(string $rawText): array
	{
		$cleaned = trim($rawText);
		if (str_starts_with($cleaned, '```')) {
			$cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/s', '', $cleaned) ?? $cleaned;
			$cleaned = trim($cleaned);
		}

		try {
			$decoded = json_decode($cleaned, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new \RuntimeException('AI authoring model returned non-JSON output.');
		}

		if (!is_array($decoded)) {
			throw new \RuntimeException('AI authoring model did not return a JSON object.');
		}

		return $decoded;
	}

	/**
	 * Builds standard chat-style messages from a {@see LayoutPrompt}.
	 *
	 * @return list<array{role:string, content:string}>
	 */
	protected function buildChatMessages(LayoutPrompt $prompt, bool $includeSystem = true): array
	{
		$messages = [];
		if ($includeSystem) {
			$messages[] = ['role' => 'system', 'content' => $prompt->systemPrompt];
		}
		$messages[] = ['role' => 'user', 'content' => $prompt->userPrompt];
		foreach ($prompt->repairMessages as $msg) {
			$messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
		}

		return $messages;
	}
}
