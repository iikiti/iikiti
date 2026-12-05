<?php

declare(strict_types=1);

namespace iikiti\Extension\Captcha\Driver;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class GoogleRecaptchaV3Driver implements CaptchaDriverInterface
{
	public const KEY = 'recaptcha_v3';

	public function __construct(private HttpClientInterface $httpClient)
	{
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Google reCAPTCHA v3';
	}

	#[\Override]
	public function getScriptUrl(): string
	{
		return 'https://www.google.com/recaptcha/api.js';
	}

	#[\Override]
	public function getResponseFieldName(): string
	{
		return 'g-recaptcha-response';
	}

	#[\Override]
	public function buildClientDescriptor(string $siteKey, array $options = []): array
	{
		return [
			'provider' => self::KEY,
			'siteKey' => $siteKey,
			'scriptUrl' => $this->getScriptUrl().'?render='.rawurlencode($siteKey),
			'responseField' => $this->getResponseFieldName(),
			'action' => is_string($options['action'] ?? null) ? $options['action'] : 'form_submit',
		];
	}

	#[\Override]
	public function verify(string $token, string $secretKey, ?string $remoteIp = null, array $options = []): CaptchaVerificationResult
	{
		try {
			$body = ['secret' => $secretKey, 'response' => $token];
			if (null !== $remoteIp && '' !== $remoteIp) {
				$body['remoteip'] = $remoteIp;
			}
			$data = $this->httpClient->request('POST', 'https://www.google.com/recaptcha/api/siteverify', [
				'timeout' => 5,
				'body' => $body,
			])->toArray(false);

			$score = is_numeric($data['score'] ?? null) ? (float) $data['score'] : null;
			$threshold = is_numeric($options['scoreThreshold'] ?? null) ? (float) $options['scoreThreshold'] : 0.5;
			$passed = true === ($data['success'] ?? false) && (null === $score || $score >= $threshold);

			return new CaptchaVerificationResult(
				success: $passed,
				score: $score,
				errorCodes: array_values(array_filter((array) ($data['error-codes'] ?? []), 'is_string')),
				rawMeta: ['hostname' => $data['hostname'] ?? null, 'action' => $data['action'] ?? null],
			);
		} catch (\Throwable $e) {
			return new CaptchaVerificationResult(success: false, errorCodes: ['upstream_error'], upstreamError: true, rawMeta: ['error' => $e->getMessage()]);
		}
	}
}
