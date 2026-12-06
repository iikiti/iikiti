<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Money;

use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final readonly class MoneyNormalizer implements NormalizerInterface
{
	/**
	 * @param array<string, mixed> $context
	 *
	 * @return array{amountMinor: int, currency: string, formatted: string, decimal: string}
	 */
	#[\Override]
	public function normalize(mixed $data, ?string $format = null, array $context = []): array
	{
		if (!$data instanceof Money) {
			throw new \InvalidArgumentException('Expected instance of Money.');
		}

		$locale = is_string($context['locale'] ?? null) ? $context['locale'] : 'en_US';

		return [
			'amountMinor' => $data->amountMinor,
			'currency' => $data->currencyCode,
			'decimal' => $data->toMajorDecimalString(),
			'formatted' => $data->format($locale),
		];
	}

	/**
	 * @param array<string, mixed> $context
	 */
	#[\Override]
	public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
	{
		return $data instanceof Money;
	}

	/**
	 * @return array<class-string|'*'|'object'|string, bool|null>
	 */
	#[\Override]
	public function getSupportedTypes(?string $format): array
	{
		return [
			Money::class => true,
		];
	}
}
