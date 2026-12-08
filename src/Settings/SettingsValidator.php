<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsValidatorInterface;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class SettingsValidator
{
	/**
	 * @param iterable<SettingsValidatorInterface> $customValidators
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.settings_validator')]
		private iterable $customValidators = [],
	) {
	}

	/**
	 * Normalizes and validates incoming settings values against `$schema`.
	 *
	 * @param array<string,mixed> $incoming
	 * @param array<string,mixed> $current
	 *
	 * @return array{values: array<string,mixed>, errors: list<string>}
	 */
	public function validateAndNormalize(
		SettingsSchema $schema,
		SettingsScope $scope,
		int $targetId,
		array $incoming,
		array $current = [],
		bool $allowUnknownKeys = false,
	): array {
		$fieldsByKey = $schema->fieldsByKey();
		$errors = [];

		if (!$allowUnknownKeys) {
			foreach (array_keys($incoming) as $key) {
				if (!isset($fieldsByKey[$key])) {
					$errors[] = sprintf('Unknown setting key "%s".', $key);
				}
			}
		}

		$normalized = $current;
		foreach ($schema->fields as $field) {
			$key = $field->key;
			if ($field->readOnly) {
				$normalized[$key] = $current[$key] ?? $field->default;
				continue;
			}
			if (!array_key_exists($key, $incoming)) {
				if (!array_key_exists($key, $normalized)) {
					$normalized[$key] = $field->default;
				}
				continue;
			}

			$raw = $incoming[$key];
			[$val, $fieldError] = $this->coerceField($field, $raw);
			if (null !== $fieldError) {
				$errors[] = $fieldError;
				continue;
			}

			if ($field->required && (null === $val || '' === $val || [] === $val || (is_array($val) && true === ($val[SettingsSecretFilter::REDACTED_KEY] ?? null) && true !== ($val['configured'] ?? false)))) {
				$errors[] = sprintf('Setting "%s" is required.', $field->label);
				continue;
			}

			$normalized[$key] = $val;
		}

		if ([] === $errors) {
			foreach ($this->customValidators as $validator) {
				if ($validator->supports($schema->namespace)) {
					foreach ($validator->validate($schema, $scope, $targetId, $normalized, $current) as $err) {
						$errors[] = $err;
					}
				}
			}
		}

		return ['values' => $normalized, 'errors' => $errors];
	}

	/**
	 * @return array{0: mixed, 1: ?string}
	 */
	private function coerceField(SettingsField $field, mixed $raw): array
	{
		if (null === $raw) {
			return [null, null];
		}
		if ($field->sensitive && is_array($raw) && true === ($raw[SettingsSecretFilter::REDACTED_KEY] ?? null)) {
			return [$raw, null];
		}

		return match ($field->type) {
			'bool' => [is_bool($raw) ? $raw : filter_var($raw, FILTER_VALIDATE_BOOLEAN), null],
			'int' => $this->coerceInt($field, $raw),
			'float' => $this->coerceFloat($field, $raw),
			'string', 'text', 'secret', 'media' => is_scalar($raw) ? (mb_strlen((string) $raw) <= 65535 ? [(string) $raw, null] : [null, sprintf('Setting "%s" exceeds maximum length.', $field->label)]) : [null, sprintf('Setting "%s" must be a string.', $field->label)],
			'email' => $this->coerceEmail($field, $raw),
			'url' => $this->coerceUrl($field, $raw),
			'select' => $this->coerceSelect($field, $raw),
			'multiselect', 'list' => $this->coerceList($field, $raw),
			'json' => is_array($raw) ? [$raw, null] : [null, sprintf('Setting "%s" must be a JSON object or array.', $field->label)],
			default => [null, sprintf('Unsupported setting field type "%s".', $field->type)],
		};
	}

	/** @return array{0: ?int, 1: ?string} */
	private function coerceInt(SettingsField $field, mixed $raw): array
	{
		if (!is_numeric($raw)) {
			return [null, sprintf('Setting "%s" must be an integer.', $field->label)];
		}
		$v = (int) $raw;
		if (null !== $field->min && $v < $field->min) {
			return [null, sprintf('Setting "%s" must be at least %s.', $field->label, (string) $field->min)];
		}
		if (null !== $field->max && $v > $field->max) {
			return [null, sprintf('Setting "%s" must be at most %s.', $field->label, (string) $field->max)];
		}

		return [$v, null];
	}

	/** @return array{0: ?float, 1: ?string} */
	private function coerceFloat(SettingsField $field, mixed $raw): array
	{
		if (!is_numeric($raw)) {
			return [null, sprintf('Setting "%s" must be a number.', $field->label)];
		}
		$v = (float) $raw;
		if (null !== $field->min && $v < $field->min) {
			return [null, sprintf('Setting "%s" must be at least %s.', $field->label, (string) $field->min)];
		}
		if (null !== $field->max && $v > $field->max) {
			return [null, sprintf('Setting "%s" must be at most %s.', $field->label, (string) $field->max)];
		}

		return [$v, null];
	}

	/** @return array{0: ?string, 1: ?string} */
	private function coerceEmail(SettingsField $field, mixed $raw): array
	{
		if (!is_string($raw)) {
			return [null, sprintf('Setting "%s" must be an email string.', $field->label)];
		}
		$trimmed = trim($raw);
		if ('' === $trimmed) {
			return ['', null];
		}
		if (false === filter_var($trimmed, FILTER_VALIDATE_EMAIL)) {
			return [null, sprintf('Setting "%s" must be a valid email address.', $field->label)];
		}

		return [$trimmed, null];
	}

	/** @return array{0: ?string, 1: ?string} */
	private function coerceUrl(SettingsField $field, mixed $raw): array
	{
		if (!is_string($raw)) {
			return [null, sprintf('Setting "%s" must be a URL string.', $field->label)];
		}
		$trimmed = trim($raw);
		if ('' === $trimmed) {
			return ['', null];
		}
		$sanitized = UriHelper::sanitizeWebUrl($trimmed, ['http', 'https'], allowRootRelative: true);
		if (null === $sanitized) {
			return [null, sprintf('Setting "%s" must be a valid http(s) URL or relative path.', $field->label)];
		}

		return [$sanitized, null];
	}

	/** @return array{0: ?string, 1: ?string} */
	private function coerceSelect(SettingsField $field, mixed $raw): array
	{
		if (!is_scalar($raw)) {
			return [null, sprintf('Setting "%s" must be a scalar option.', $field->label)];
		}
		$v = (string) $raw;
		if (null !== $field->options && [] !== $field->options) {
			$allowed = array_column($field->options, 'value');
			if (!in_array($v, $allowed, true)) {
				return [null, sprintf('Setting "%s" has an invalid option "%s".', $field->label, $v)];
			}
		}

		return [$v, null];
	}

	/** @return array{0: ?list<string>, 1: ?string} */
	private function coerceList(SettingsField $field, mixed $raw): array
	{
		if (!is_array($raw)) {
			return [null, sprintf('Setting "%s" must be a list.', $field->label)];
		}
		$out = [];
		foreach ($raw as $item) {
			if (is_scalar($item)) {
				$s = trim((string) $item);
				if ('' !== $s) {
					$out[] = $s;
				}
			}
		}

		if (count($out) > 500) {
			return [null, sprintf('Setting "%s" exceeds maximum of 500 items.', $field->label)];
		}

		return [$out, null];
	}
}
