<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\Communications\Entity\EmailTransport;

/**
 * Encrypted secret storage for EmailTransport credentials and webhook signing secrets.
 * Enforces two-step persistence: EmailTransport must already have an ID before secrets are set.
 */
final readonly class CommunicationsSecretStore
{
	public const string KEY_API_KEY = 'comm_api_key';
	public const string KEY_SMTP_PASSWORD = 'comm_smtp_password';
	public const string KEY_AWS_ACCESS_KEY_ID = 'comm_aws_access_key_id';
	public const string KEY_AWS_SECRET_ACCESS_KEY = 'comm_aws_secret_access_key';
	public const string KEY_WEBHOOK_SECRETS = 'comm_webhook_secrets';

	public function __construct(
		private SecretsApi $secretsApi,
	) {
	}

	public function setSecret(EmailTransport $transport, string $key, #[\SensitiveParameter] mixed $value): void
	{
		if (null === $transport->getId()) {
			throw new \LogicException('EmailTransport must be persisted and flushed before storing secrets.');
		}
		$this->secretsApi->set($transport, $key, $value);
	}

	public function getString(EmailTransport $transport, string $key): ?string
	{
		$val = $this->secretsApi->get($transport, $key);

		return is_string($val) && '' !== $val ? $val : null;
	}

	/**
	 * @return list<string>
	 */
	public function getWebhookSecrets(EmailTransport $transport): array
	{
		$val = $this->secretsApi->get($transport, self::KEY_WEBHOOK_SECRETS);
		if (is_string($val) && '' !== $val) {
			return [$val];
		}
		if (!is_array($val)) {
			return [];
		}

		$secrets = [];
		foreach ($val as $item) {
			if (is_string($item) && '' !== $item) {
				$secrets[] = $item;
			}
		}

		return $secrets;
	}

	public function hasSecret(EmailTransport $transport, string $key): bool
	{
		return $this->secretsApi->has($transport, $key);
	}

	public function deleteSecret(EmailTransport $transport, string $key): void
	{
		$this->secretsApi->delete($transport, $key);
	}
}
