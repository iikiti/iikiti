<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Field;

use iikiti\CMS\Forms\Field\AddressFormatProviderInterface;

final readonly class InternationalAddressFormatProvider implements AddressFormatProviderInterface
{
	#[\Override]
	public function getCountryCode(): string
	{
		return 'INTL';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'International';
	}

	#[\Override]
	public function getSubFields(): array
	{
		return [
			['key' => 'street1', 'label' => 'Address Line 1', 'required' => true],
			['key' => 'street2', 'label' => 'Address Line 2', 'required' => false],
			['key' => 'city', 'label' => 'City / Locality', 'required' => true],
			['key' => 'region', 'label' => 'State / Province / Region', 'required' => false],
			['key' => 'postal_code', 'label' => 'Postal Code', 'required' => false],
			['key' => 'country', 'label' => 'Country', 'required' => true],
		];
	}

	#[\Override]
	public function validate(array $value, bool $fieldRequired): array
	{
		if (!$fieldRequired) {
			return [];
		}
		$errors = [];
		foreach (['street1', 'city', 'country'] as $k) {
			if (!is_string($value[$k] ?? null) || '' === trim($value[$k])) {
				$errors[] = sprintf('Address %s is required.', $k);
			}
		}

		return $errors;
	}
}
