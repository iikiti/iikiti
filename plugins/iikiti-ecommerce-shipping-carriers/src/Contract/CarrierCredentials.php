<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

final readonly class CarrierCredentials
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

	public function fingerprint(): string
	{
		return hash('sha256', (string) json_encode([$this->environment, $this->values]));
	}
}
