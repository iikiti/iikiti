<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

final readonly class SettingsSchema
{
	/**
	 * @param list<SettingsScope>   $scopes
	 * @param list<string>          $requiredRoles
	 * @param list<SettingsSection> $sections
	 * @param list<SettingsField>   $fields
	 */
	public function __construct(
		public string $namespace,
		public string $label,
		public array $scopes,
		public array $fields,
		public ?string $pluginSlug = null,
		public ?string $description = null,
		public array $requiredRoles = ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'],
		public array $sections = [],
		public ?string $storageAdapterKey = null,
		public ?string $configKey = null,
		public RuntimeVisibility $runtimeVisibility = RuntimeVisibility::None,
	) {
	}

	public function supportsScope(SettingsScope $scope): bool
	{
		return in_array($scope, $this->scopes, true);
	}

	/** @return array<string,SettingsField> */
	public function fieldsByKey(): array
	{
		$map = [];
		foreach ($this->fields as $field) {
			$map[$field->key] = $field;
		}

		return $map;
	}

	/** @return array<string,mixed> */
	public function defaults(): array
	{
		$defaults = [];
		foreach ($this->fields as $field) {
			$defaults[$field->key] = $field->default;
		}

		return $defaults;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		$sections = $this->sections;
		if ([] === $sections) {
			$sections = [new SettingsSection('general', 'General', null, 10)];
		}
		usort($sections, static fn (SettingsSection $a, SettingsSection $b): int => $a->order <=> $b->order);

		$fields = $this->fields;
		usort($fields, static fn (SettingsField $a, SettingsField $b): int => $a->order <=> $b->order);

		return [
			'namespace' => $this->namespace,
			'pluginSlug' => $this->pluginSlug,
			'label' => $this->label,
			'description' => $this->description,
			'scopes' => array_map(static fn (SettingsScope $s): string => $s->value, $this->scopes),
			'requiredRoles' => $this->requiredRoles,
			'sections' => array_map(static fn (SettingsSection $s): array => $s->toArray(), $sections),
			'fields' => array_map(static fn (SettingsField $f): array => $f->toArray(), $fields),
			'runtimeVisibility' => $this->runtimeVisibility->value,
		];
	}
}
