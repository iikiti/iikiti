<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Crypto;

use iikiti\CMS\Crypto\ApplicationKeyring;

final readonly class DirectoryKeyring extends ApplicationKeyring
{
	public static function fromRawJson(#[\SensitiveParameter] ?string $rawKeysJson, ?string $activeKeyId): self
	{
		$trimmedJson = null !== $rawKeysJson ? trim($rawKeysJson) : '';
		$trimmedActive = null !== $activeKeyId ? trim($activeKeyId) : '';
		if ('' === $trimmedJson) {
			return new self([], '');
		}

		$decoded = json_decode($trimmedJson, true);
		if (!is_array($decoded)) {
			throw new \InvalidArgumentException('IIKITI_DIRECTORY_ENCRYPTION_KEYS must be a valid JSON object.');
		}

		return new self($decoded, $trimmedActive);
	}

	public function isConfigured(): bool
	{
		return [] !== $this->getKeyIds();
	}
}
