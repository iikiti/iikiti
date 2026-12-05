<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Field;

use iikiti\CMS\Forms\Field\PhoneFormatProviderInterface;

final readonly class UsPhoneFormatProvider implements PhoneFormatProviderInterface
{
	#[\Override]
	public function getCountryCode(): string
	{
		return 'US';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'United States (NANP)';
	}

	#[\Override]
	public function getPlaceholder(): string
	{
		return '(555) 123-4567';
	}

	#[\Override]
	public function validate(string $value): ?string
	{
		$digits = preg_replace('/\D+/', '', $value) ?? '';
		if (11 === strlen($digits) && str_starts_with($digits, '1')) {
			$digits = substr($digits, 1);
		}
		if (10 !== strlen($digits)) {
			return 'Please enter a valid 10-digit US phone number.';
		}

		return null;
	}

	#[\Override]
	public function normalize(string $value): string
	{
		$digits = preg_replace('/\D+/', '', $value) ?? '';
		if (10 === strlen($digits)) {
			return '+1'.$digits;
		}
		if (11 === strlen($digits) && str_starts_with($digits, '1')) {
			return '+'.$digits;
		}

		return trim($value);
	}
}
