<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Vision;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Built-in SSRF-safe HTTP image captioning adapter supporting OpenAI-compatible
 * vision chat completions, Google Gemini `generateContent`, and Ollama `/api/generate`.
 */
final class HttpImageCaptioner implements ImageCaptionerInterface
{
	private const PROMPT = 'Describe the visual subjects, setting, objects, and visible text in this image concisely in 1-2 factual sentences for search indexing.';

	public function __construct(
		private readonly HttpClientInterface $httpClient,
	) {
	}

	public function supportsProvider(string $provider): bool
	{
		return in_array($provider, SemanticSearchConfig::ALLOWED_PROVIDERS, true);
	}

	public function caption(string $imageBytes, string $mimeType, SemanticSearchConfig $config): ?string
	{
		if ('' === $imageBytes || !$this->supportsProvider($config->provider)) {
			return null;
		}

		$base64 = base64_encode($imageBytes);
		$model = $config->resolvedVisionModel();

		$caption = match ($config->provider) {
			SemanticSearchConfig::PROVIDER_OPENAI => $this->captionOpenAi($base64, $mimeType, $model, $config),
			SemanticSearchConfig::PROVIDER_GEMINI => $this->captionGemini($base64, $mimeType, $model, $config),
			SemanticSearchConfig::PROVIDER_OLLAMA => $this->captionOllama($base64, $model, $config),
			default => null,
		};

		if (null === $caption) {
			return null;
		}

		$trimmed = trim(preg_replace('/\s+/u', ' ', $caption) ?? $caption);
		if ('' === $trimmed) {
			return null;
		}

		return mb_strlen($trimmed, 'UTF-8') > 1000 ? mb_substr($trimmed, 0, 1000, 'UTF-8') : $trimmed;
	}

	private function captionOpenAi(string $base64, string $mimeType, string $model, SemanticSearchConfig $config): ?string
	{
		$headers = ['Content-Type' => 'application/json'];
		if ('' !== $config->apiKey) {
			$headers['Authorization'] = 'Bearer '.$config->apiKey;
		}

		$url = $config->resolvedEndpoint().'/chat/completions';
		$decoded = $this->postJson($url, [
			'headers' => $headers,
			'json' => [
				'model' => $model,
				'max_tokens' => 160,
				'messages' => [[
					'role' => 'user',
					'content' => [
						['type' => 'text', 'text' => self::PROMPT],
						['type' => 'image_url', 'image_url' => ['url' => sprintf('data:%s;base64,%s', $mimeType, $base64)]],
					],
				]],
			],
		]);

		$content = $decoded['choices'][0]['message']['content'] ?? null;

		return is_string($content) ? $content : null;
	}

	private function captionGemini(string $base64, string $mimeType, string $model, SemanticSearchConfig $config): ?string
	{
		if ('' === $config->apiKey) {
			return null;
		}

		$modelPath = str_starts_with($model, 'models/') ? $model : 'models/'.$model;
		$url = sprintf('%s/v1beta/%s:generateContent', $config->resolvedEndpoint(), $modelPath);
		$decoded = $this->postJson($url, [
			'headers' => [
				'Content-Type' => 'application/json',
				'x-goog-api-key' => $config->apiKey,
			],
			'json' => [
				'contents' => [[
					'parts' => [
						['text' => self::PROMPT],
						['inlineData' => ['mimeType' => $mimeType, 'data' => $base64]],
					],
				]],
			],
		]);

		$text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;

		return is_string($text) ? $text : null;
	}

	private function captionOllama(string $base64, string $model, SemanticSearchConfig $config): ?string
	{
		$headers = ['Content-Type' => 'application/json'];
		if ('' !== $config->apiKey) {
			$headers['Authorization'] = 'Bearer '.$config->apiKey;
		}

		$url = $config->resolvedEndpoint().'/api/generate';
		$decoded = $this->postJson($url, [
			'headers' => $headers,
			'json' => [
				'model' => $model,
				'prompt' => self::PROMPT,
				'images' => [$base64],
				'stream' => false,
			],
		]);

		$response = $decoded['response'] ?? null;

		return is_string($response) ? $response : null;
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	private function postJson(string $url, array $options): array
	{
		$resolved = SemanticSearchConfig::validateAndResolveEndpointUrl($url, 'endpoint', resolveDns: true);
		$requestOptions = array_merge($options, [
			'max_redirects' => 0,
			'timeout' => 10.0,
		]);
		if (null !== $resolved['resolvedIp']) {
			$requestOptions['resolve'] = [$resolved['host'] => $resolved['resolvedIp']];
		}

		$response = $this->httpClient->request('POST', $url, $requestOptions);

		if ($response->getStatusCode() >= 400) {
			throw new \RuntimeException(sprintf('Vision captioning API returned HTTP %d.', $response->getStatusCode()));
		}

		$decoded = json_decode($response->getContent(false), true, 64, JSON_THROW_ON_ERROR);

		return is_array($decoded) ? $decoded : [];
	}
}
