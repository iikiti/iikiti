<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Field;

use iikiti\CMS\Forms\Field\PhoneFormatProviderInterface;

final readonly class InternationalPhoneFormatProvider implements PhoneFormatProviderInterface
{
	#[\Override]
	public function getCountryCode(): string
	{
		return 'INTL';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'International (E.164)';
	}

	#[\Override]
	public function getPlaceholder(): string
	{
		return '+1 555 123 4567';
	}

	#[\Override]
	public function validate(string $value): ?string
	{
		$digits = preg_replace('/\D+/', '', $value) ?? '';
		if (strlen($digits) < 7 || strlen($digits) > 15) {
			return 'Please enter a valid international phone number (7–15 digits).';
		}

		return null;
	}

	#[\Override]
	public function normalize(string $value): string
	{
		$digits = preg_replace('/\D+/', '', $value) ?? '';

		return '' !== $digits ? '+'.$digits : trim($value);
	}
}
