<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Model;

/**
 * In-memory credential bundle for authenticating to private external plugin
 * sources. Never logged, never returned over HTTP, and redacted in var_dump().
 */
final readonly class ExternalSourceCredentials
{
	public function __construct(
		public ExternalAuthType $authType,
		#[\SensitiveParameter]
		public ?string $token = null,
		public ?string $username = null,
		#[\SensitiveParameter]
		public ?string $sshPrivateKey = null,
		#[\SensitiveParameter]
		public ?string $sshPassphrase = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array
	{
		return [
			'authType' => $this->authType->value,
			'hasToken' => null !== $this->token && '' !== $this->token,
			'username' => $this->username,
			'hasSshPrivateKey' => null !== $this->sshPrivateKey && '' !== $this->sshPrivateKey,
			'hasSshPassphrase' => null !== $this->sshPassphrase && '' !== $this->sshPassphrase,
		];
	}

	/**
	 * @return array<string, string|null>
	 */
	public function toSecretPayload(): array
	{
		return [
			'authType' => $this->authType->value,
			'token' => $this->token,
			'username' => $this->username,
			'sshPrivateKey' => $this->sshPrivateKey,
			'sshPassphrase' => $this->sshPassphrase,
		];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public static function fromSecretPayload(array $payload): self
	{
		$authType = ExternalAuthType::tryFrom((string) ($payload['authType'] ?? 'none')) ?? ExternalAuthType::None;

		return new self(
			authType: $authType,
			token: isset($payload['token']) && is_string($payload['token']) && '' !== $payload['token'] ? $payload['token'] : null,
			username: isset($payload['username']) && is_string($payload['username']) && '' !== $payload['username'] ? $payload['username'] : null,
			sshPrivateKey: isset($payload['sshPrivateKey']) && is_string($payload['sshPrivateKey']) && '' !== $payload['sshPrivateKey'] ? $payload['sshPrivateKey'] : null,
			sshPassphrase: isset($payload['sshPassphrase']) && is_string($payload['sshPassphrase']) && '' !== $payload['sshPassphrase'] ? $payload['sshPassphrase'] : null,
		);
	}

	/**
	 * Scrub any secret values from an error string before logging or throwing.
	 */
	public function scrub(string $message): string
	{
		$secrets = [];
		if (null !== $this->token && '' !== $this->token) {
			$secrets[] = $this->token;
			$secrets[] = rawurlencode($this->token);
			$username = null !== $this->username && '' !== trim($this->username) ? trim($this->username) : 'x-access-token';
			$secrets[] = base64_encode($username.':'.$this->token);
		}
		if (null !== $this->sshPassphrase && '' !== $this->sshPassphrase) {
			$secrets[] = $this->sshPassphrase;
		}
		if (null !== $this->sshPrivateKey && '' !== trim($this->sshPrivateKey)) {
			$secrets[] = $this->sshPrivateKey;
			$secrets[] = trim($this->sshPrivateKey);
			$lines = preg_split('/\r?\n/', trim($this->sshPrivateKey));
			foreach (is_array($lines) ? $lines : [] as $line) {
				$trimmedLine = trim($line);
				if (strlen($trimmedLine) >= 12) {
					$secrets[] = $trimmedLine;
				}
			}
		}
		if ([] === $secrets) {
			return $message;
		}

		return str_replace($secrets, '[REDACTED]', $message);
	}
}
