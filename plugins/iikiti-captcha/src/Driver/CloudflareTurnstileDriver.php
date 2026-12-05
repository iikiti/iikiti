<?php

declare(strict_types=1);

namespace iikiti\Extension\Captcha\Driver;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class CloudflareTurnstileDriver implements CaptchaDriverInterface
{
	public const KEY = 'turnstile';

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
		return 'Cloudflare Turnstile';
	}

	#[\Override]
	public function getScriptUrl(): string
	{
		return 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
	}

	#[\Override]
	public function getResponseFieldName(): string
	{
		return 'cf-turnstile-response';
	}

	#[\Override]
	public function buildClientDescriptor(string $siteKey, array $options = []): array
	{
		return [
			'provider' => self::KEY,
			'siteKey' => $siteKey,
			'scriptUrl' => $this->getScriptUrl(),
			'responseField' => $this->getResponseFieldName(),
			'theme' => is_string($options['theme'] ?? null) ? $options['theme'] : 'auto',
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
			$data = $this->httpClient->request('POST', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', [
				'timeout' => 5,
				'body' => $body,
			])->toArray(false);

			return new CaptchaVerificationResult(
				success: true === ($data['success'] ?? false),
				errorCodes: array_values(array_filter((array) ($data['error-codes'] ?? []), 'is_string')),
				rawMeta: ['hostname' => $data['hostname'] ?? null, 'action' => $data['action'] ?? null],
			);
		} catch (\Throwable $e) {
			return new CaptchaVerificationResult(success: false, errorCodes: ['upstream_error'], upstreamError: true, rawMeta: ['error' => $e->getMessage()]);
		}
	}
}
