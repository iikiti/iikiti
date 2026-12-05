<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Field;

use iikiti\CMS\Forms\Field\AddressFormatProviderInterface;

final readonly class UsAddressFormatProvider implements AddressFormatProviderInterface
{
	#[\Override]
	public function getCountryCode(): string
	{
		return 'US';
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'United States';
	}

	#[\Override]
	public function getSubFields(): array
	{
		return [
			['key' => 'street1', 'label' => 'Street Address', 'required' => true],
			['key' => 'street2', 'label' => 'Apt / Suite', 'required' => false],
			['key' => 'city', 'label' => 'City', 'required' => true],
			['key' => 'state', 'label' => 'State', 'required' => true, 'pattern' => '^[A-Z]{2}$'],
			['key' => 'zip', 'label' => 'ZIP Code', 'required' => true, 'pattern' => '^\d{5}(?:-\d{4})?$'],
		];
	}

	#[\Override]
	public function validate(array $value, bool $fieldRequired): array
	{
		$errors = [];
		$zip = is_string($value['zip'] ?? null) ? trim($value['zip']) : '';
		if ($fieldRequired) {
			foreach (['street1', 'city', 'state', 'zip'] as $k) {
				if (!is_string($value[$k] ?? null) || '' === trim($value[$k])) {
					$errors[] = sprintf('Address %s is required.', $k);
				}
			}
		}
		if ('' !== $zip && 1 !== preg_match('/^\d{5}(?:-\d{4})?$/', $zip)) {
			$errors[] = 'Invalid US ZIP code format.';
		}

		return $errors;
	}
}
