<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deterministic, non-rotating HMAC-SHA256 email hasher (versioned `v1:` prefix)
 * so UNIQUE(site_id, email_hash) and suppression lookups remain stable.
 */
final readonly class EmailHasher
{
	private string $emailSubkey;

	public function __construct(
		#[Autowire('%kernel.secret%')]
		#[\SensitiveParameter]
		private string $appSecret,
	) {
		$this->emailSubkey = hash_hmac('sha256', 'communications.email_hash.v1', $this->appSecret, true);
	}

	public function hash(string $email): string
	{
		$normalized = mb_strtolower(trim($email));

		return 'v1:'.hash_hmac('sha256', $normalized, $this->emailSubkey);
	}

	public function hashValue(string $value, string $purpose): string
	{
		$subkey = hash_hmac('sha256', 'communications.value.'.$purpose.'.v1', $this->appSecret, true);

		return 'v1:'.hash_hmac('sha256', $value, $subkey);
	}
}
