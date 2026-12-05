<?php

declare(strict_types=1);

namespace iikiti\Extension\Captcha\Driver;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.captcha.driver')]
interface CaptchaDriverInterface
{
	public function getKey(): string;

	public function getLabel(): string;

	public function getScriptUrl(): string;

	public function getResponseFieldName(): string;

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	public function buildClientDescriptor(string $siteKey, array $options = []): array;

	/**
	 * @param array<string,mixed> $options
	 */
	public function verify(string $token, string $secretKey, ?string $remoteIp = null, array $options = []): CaptchaVerificationResult;
}
