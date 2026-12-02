<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Provider;

use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\EnrichmentResultSanitizer;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Base HTTP AI provider with SSRF-safe DNS/IP pinning, disabled redirects,
 * structured WCAG JSON prompt building, and strict response sanitization.
 */
abstract class AbstractHttpEnrichmentProvider implements AiEnrichmentProviderInterface
{
	public function __construct(
		protected readonly HttpClientInterface $httpClient,
		protected readonly EnrichmentResultSanitizer $sanitizer,
	) {
	}

	protected function buildPrompt(EnrichmentInput $input): string
	{
		$localesJson = json_encode($input->targetLocales, JSON_THROW_ON_ERROR);
		$safeTitle = mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', $input->title) ?? $input->title), 0, 200, 'UTF-8');

		$lines = [
			'You are an accessibility and Digital Asset Management (DAM) metadata specialist.',
			sprintf('Asset title/filename: "%s" (MIME: %s).', $safeTitle, $input->mimeType),
			sprintf('Target BCP 47 locales: %s.', $localesJson),
			'Return ONLY a valid JSON object (no markdown fences) with these exact keys:',
			sprintf('- "alt": object mapping EACH target locale to concise, factual WCAG 2.2 alt text (<= %d chars, no "Image of" or "Photo of" prefixes; empty string "" only if purely decorative).', EnrichmentResultSanitizer::MAX_ALT_CHARS),
			'- "decorative": boolean (true only if the visual is purely ornamental with no informational value).',
			sprintf('- "description": object mapping EACH target locale to a 1-3 sentence editorial description (<= %d chars).', EnrichmentResultSanitizer::MAX_DESCRIPTION_CHARS),
			sprintf('- "tags": array of up to %d concise lowercase descriptive keyword tags.', $input->maxTags),
		];

		if ($input->requestOcr) {
			$lines[] = '- "ocr_text": string containing any legible text visible in the image, or "" if none.';
		}

		if (null !== $input->textExcerpt && '' !== trim($input->textExcerpt)) {
			$excerpt = mb_substr(trim($input->textExcerpt), 0, 4000, 'UTF-8');
			$lines[] = "Extracted document/OCR text excerpt:\n".$excerpt;
		}

		return implode("\n", $lines);
	}

	protected function buildOcrPrompt(): string
	{
		return 'Transcribe all legible text from this document page or image accurately, preserving natural reading order and line breaks. Return plain text only without commentary.';
	}

	protected function parseEnrichmentJson(string $rawText, EnrichmentInput $input, DamEnrichmentConfig $config): EnrichmentOutput
	{
		$cleaned = trim($rawText);
		if (str_starts_with($cleaned, '```')) {
			$cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/s', '', $cleaned) ?? $cleaned;
		}

		$decoded = json_decode(trim($cleaned), true);
		if (!is_array($decoded)) {
			throw new \RuntimeException('AI enrichment provider returned non-JSON output.');
		}

		$sanitized = $this->sanitizer->sanitize(
			$decoded,
			$input->targetLocales,
			$input->maxTags,
			$config->maxOcrBytes,
		);

		return new EnrichmentOutput(
			alt: $sanitized['alt'],
			description: $sanitized['description'],
			tags: $sanitized['tags'],
			decorative: $sanitized['decorative'],
			ocrText: $sanitized['ocrText'],
		);
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	protected function postJson(string $url, array $options, int $timeoutSeconds): array
	{
		$resolved = DamEnrichmentConfig::validateAndResolveEndpointUrl($url, 'endpoint', resolveDns: true);
		$requestOptions = array_merge($options, [
			'max_redirects' => 0,
			'timeout' => (float) max(5, $timeoutSeconds),
		]);
		if (null !== $resolved['resolvedIp']) {
			$requestOptions['resolve'] = [$resolved['host'] => $resolved['resolvedIp']];
		}

		$response = $this->httpClient->request('POST', $url, $requestOptions);
		$status = $response->getStatusCode();
		if ($status >= 400) {
			throw new \RuntimeException(sprintf('AI enrichment API returned HTTP %d.', $status));
		}

		$content = $response->getContent(false);
		if (strlen($content) > 2_097_152) {
			throw new \RuntimeException('AI enrichment API response exceeded 2 MB size limit.');
		}

		$decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);

		return is_array($decoded) ? $decoded : [];
	}
}
