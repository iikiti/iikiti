<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Contract;

final readonly class TaxProviderCredentials
{
	/**
	 * @param array<string, mixed> $values
	 */
	public function __construct(
		public string $environment,
		private array $values = [],
	) {
	}

	public function getString(string $key, ?string $default = null): ?string
	{
		$val = $this->values[$key] ?? null;
		if (!is_string($val)) {
			return $default;
		}
		$trimmed = trim($val);

		return '' !== $trimmed ? $trimmed : $default;
	}

	public function has(string $key): bool
	{
		return null !== $this->getString($key);
	}

	public function isProduction(): bool
	{
		return 'production' === $this->environment;
	}
}
