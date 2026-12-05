<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

/**
 * Declares a browser storage key (localStorage/sessionStorage) used by a plugin.
 */
final readonly class StorageKeyDeclaration
{
	public function __construct(
		public string $storage,
		public string $keyPattern,
		public string $category,
		public string $purpose,
		public ?string $serviceKey = null,
	) {
	}

	public function matches(string $key): bool
	{
		if ($this->keyPattern === $key) {
			return true;
		}

		if (str_contains($this->keyPattern, '*')) {
			$regex = '/^'.str_replace('\*', '.*', preg_quote($this->keyPattern, '/')).'$/D';

			return 1 === preg_match($regex, $key);
		}

		return false;
	}
}
