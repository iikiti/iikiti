<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use iikiti\CMS\Forms\Field\AddressFormatProviderInterface;
use iikiti\CMS\Forms\Field\PhoneFormatProviderInterface;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Forms\Field\FormSignatureValidator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Validates and normalizes submitted form payloads against `fields_schema`,
 * supporting all standard browser inputs plus composite `name`, `address`,
 * `phone`, `consent`, `searchable_select`, `multi_select`, `username`,
 * `password`, `signature`, and `repeater` fields.
 */
final readonly class FormPayloadValidator
{
	/** @var array<string,AddressFormatProviderInterface> */
	private array $addressFormats;

	/** @var array<string,PhoneFormatProviderInterface> */
	private array $phoneFormats;

	/**
	 * @param iterable<AddressFormatProviderInterface> $addressProviders
	 * @param iterable<PhoneFormatProviderInterface>   $phoneProviders
	 */
	public function __construct(
		#[AutowireIterator('iikiti.forms.address_format_provider')]
		iterable $addressProviders = [],
		#[AutowireIterator('iikiti.forms.phone_format_provider')]
		iterable $phoneProviders = [],
	) {
		$addr = [];
		foreach ($addressProviders as $p) {
			$addr[strtoupper($p->getCountryCode())] = $p;
		}
		$this->addressFormats = $addr;

		$ph = [];
		foreach ($phoneProviders as $p) {
			$ph[strtoupper($p->getCountryCode())] = $p;
		}
		$this->phoneFormats = $ph;
	}

	/**
	 * @param list<array<string,mixed>> $schema
	 * @param array<string,mixed>       $rawInput
	 *
	 * @return array{normalized:array<string,mixed>,errors:array<string,list<string>>,searchText:string}
	 */
	public function validate(array $schema, array $rawInput, bool $allowUnknownFields = false): array
	{
		$normalized = [];
		$errors = [];
		$searchParts = [];

		$knownNames = [];
		foreach ($schema as $field) {
			$type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
			if (in_array($type, ['page_break', 'separator'], true)) {
				continue;
			}
			$name = is_string($field['name'] ?? null) ? trim($field['name']) : '';
			if ('' === $name) {
				continue;
			}
			$knownNames[$name] = true;
			$required = (bool) ($field['required'] ?? false);
			$raw = $rawInput[$name] ?? null;

			if ('repeater' === $type) {
				$children = is_array($field['fields'] ?? null) ? $field['fields'] : [];
				$rows = is_array($raw) ? array_values($raw) : [];
				$maxItems = is_numeric($field['maxItems'] ?? null) ? min(100, max(1, (int) $field['maxItems'])) : 25;
				$minItems = is_numeric($field['minItems'] ?? null) ? max(0, (int) $field['minItems']) : ($required ? 1 : 0);
				if (count($rows) < $minItems) {
					$errors[$name][] = sprintf('At least %d item(s) required.', $minItems);
				}
				if (count($rows) > $maxItems) {
					$errors[$name][] = sprintf('At most %d item(s) allowed.', $maxItems);
					$rows = array_slice($rows, 0, $maxItems);
				}
				$cleanRows = [];
				/** @var list<array<string,mixed>> $childSchema */
				$childSchema = array_values(array_filter($children, 'is_array'));
				foreach ($rows as $idx => $row) {
					$sub = $this->validate($childSchema, is_array($row) ? $row : [], false);
					$cleanRows[] = $sub['normalized'];
					if ('' !== $sub['searchText']) {
						$searchParts[] = $sub['searchText'];
					}
					foreach ($sub['errors'] as $subKey => $subErrs) {
						$errors[sprintf('%s.%d.%s', $name, $idx, $subKey)] = $subErrs;
					}
				}
				$normalized[$name] = $cleanRows;
				continue;
			}

			if ('address' === $type) {
				$country = strtoupper(is_string($field['country'] ?? null) ? $field['country'] : 'US');
				$provider = $this->addressFormats[$country] ?? $this->addressFormats['INTL'] ?? null;
				$val = is_array($raw) ? $this->sanitizeMap($raw) : [];
				if (null !== $provider) {
					$addrErrors = $provider->validate($val, $required);
					if ([] !== $addrErrors) {
						$errors[$name] = $addrErrors;
					}
				}
				$normalized[$name] = $val;
				$searchParts[] = implode(' ', array_filter(array_map('strval', $val), static fn (string $s): bool => '' !== $s));
				continue;
			}

			if ('name' === $type) {
				$val = is_array($raw) ? $this->sanitizeMap($raw) : [];
				if ($required && '' === trim($val['first'] ?? '') && '' === trim($val['last'] ?? '')) {
					$errors[$name][] = 'Name is required.';
				}
				$normalized[$name] = $val;
				$searchParts[] = implode(' ', array_filter(array_map('strval', $val), static fn (string $s): bool => '' !== $s));
				continue;
			}

			if ('phone' === $type) {
				$str = $this->sanitizeString($raw);
				if ($required && '' === $str) {
					$errors[$name][] = 'Phone number is required.';
				} elseif ('' !== $str) {
					$country = strtoupper(is_string($field['country'] ?? null) ? $field['country'] : 'US');
					$provider = $this->phoneFormats[$country] ?? $this->phoneFormats['INTL'] ?? null;
					if (null !== $provider) {
						if (null !== ($err = $provider->validate($str))) {
							$errors[$name][] = $err;
						} else {
							$str = $provider->normalize($str);
						}
					}
				}
				$normalized[$name] = $str;
				$searchParts[] = $str;
				continue;
			}

			if ('consent' === $type) {
				$accepted = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
				if ($required && !$accepted) {
					$errors[$name][] = 'Consent is required.';
				}
				$normalized[$name] = [
					'accepted' => $accepted,
					'consentText' => is_string($field['consentText'] ?? null) ? $field['consentText'] : '',
					'version' => is_string($field['consentVersion'] ?? null) ? $field['consentVersion'] : '1',
				];
				continue;
			}

			if (in_array($type, ['checkbox_group', 'multi_select'], true)) {
				$vals = is_array($raw) ? array_values(array_map($this->sanitizeString(...), $raw)) : ('' !== $this->sanitizeString($raw) ? [$this->sanitizeString($raw)] : []);
				if ($required && [] === $vals) {
					$errors[$name][] = 'Please select at least one option.';
				}
				$normalized[$name] = $vals;
				$searchParts[] = implode(' ', $vals);
				continue;
			}

			if ('signature' === $type) {
				$sigResult = FormSignatureValidator::validate($raw, $required);
				if (null !== $sigResult['error']) {
					$errors[$name][] = $sigResult['error'];
				}
				$normalized[$name] = $sigResult['value'];
				continue;
			}

			if ('payment' === $type) {
				// Never trust client-supplied transaction state or gateway references;
				// authoritative pricing & verification happen in FormPaymentBridge.
				$mode = is_string($field['paymentMode'] ?? null) ? $field['paymentMode'] : 'fixed';
				if ('preset_options' === $mode) {
					$presetId = is_array($raw) ? $this->sanitizeString($raw['presetId'] ?? '') : $this->sanitizeString($raw);
					if ($required && '' === $presetId) {
						$errors[$name][] = 'Please select a payment option.';
					}
					$normalized[$name] = ['mode' => 'preset_options', 'presetId' => $presetId];
				} elseif ('user_amount' === $mode) {
					$rawAmount = is_array($raw) ? ($raw['amountMinor'] ?? null) : $raw;
					$amountMinor = is_numeric($rawAmount) ? (int) $rawAmount : 0;
					$minMinor = is_numeric($field['minAmountMinor'] ?? null) ? max(1, (int) $field['minAmountMinor']) : 100;
					$maxMinor = is_numeric($field['maxAmountMinor'] ?? null) ? max($minMinor, (int) $field['maxAmountMinor']) : 100_000_000;
					if ($required && $amountMinor <= 0) {
						$errors[$name][] = 'Please enter a valid payment amount.';
					} elseif ($amountMinor > 0 && ($amountMinor < $minMinor || $amountMinor > $maxMinor)) {
						$errors[$name][] = sprintf('Amount must be between %d and %d minor units.', $minMinor, $maxMinor);
					}
					$normalized[$name] = ['mode' => 'user_amount', 'amountMinor' => $amountMinor];
				} else {
					$normalized[$name] = ['mode' => 'fixed'];
				}
				continue;
			}

			$str = $this->sanitizeString($raw);
			if ($required && '' === $str) {
				$errors[$name][] = sprintf('%s is required.', is_string($field['label'] ?? null) ? $field['label'] : $name);
			} elseif ('' !== $str) {
				if ('email' === $type && false === filter_var($str, FILTER_VALIDATE_EMAIL)) {
					$errors[$name][] = 'Please enter a valid email address.';
				} elseif ('url' === $type && null === UriHelper::parseAbsoluteAuthorityUrl($str, ['http', 'https'])) {
					$errors[$name][] = 'Please enter a valid URL.';
				} elseif (in_array($type, ['number', 'range'], true) && !is_numeric($str)) {
					$errors[$name][] = 'Please enter a valid number.';
				} elseif ('username' === $type && 1 !== preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $str)) {
					$errors[$name][] = 'Username must be 3–64 characters (letters, numbers, ., _, -).';
				}
			}

			// Never persist or index plaintext password values in form submissions.
			if ('password' === $type) {
				$normalized[$name] = '' !== $str ? '[REDACTED]' : '';
				continue;
			}

			$normalized[$name] = $str;
			if ('signature' !== $type && '' !== $str) {
				$searchParts[] = $str;
			}
		}

		if ($allowUnknownFields) {
			foreach ($rawInput as $k => $v) {
				if (!isset($knownNames[$k]) && !str_starts_with($k, '_')) {
					$normalized[$k] = is_array($v) ? $this->sanitizeMap($v) : $this->sanitizeString($v);
				}
			}
		}

		return [
			'normalized' => $normalized,
			'errors' => $errors,
			'searchText' => mb_substr(trim(implode(' ', array_filter($searchParts, static fn (string $s): bool => '' !== $s))), 0, 16384),
		];
	}

	private function sanitizeString(mixed $value): string
	{
		if (!is_scalar($value)) {
			return '';
		}
		$clean = str_replace("\0", '', (string) $value);

		return mb_substr(trim($clean), 0, 10000);
	}

	/**
	 * @param array<mixed> $map
	 *
	 * @return array<string,string>
	 */
	private function sanitizeMap(array $map): array
	{
		$out = [];
		foreach ($map as $k => $v) {
			if (is_string($k) && '' !== trim($k)) {
				$out[trim($k)] = $this->sanitizeString($v);
			}
		}

		return $out;
	}
}
