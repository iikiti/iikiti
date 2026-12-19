<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Contract;

use iikiti\CMS\Export\Condition\ConditionOperator;

final readonly class ExportFieldDefinition
{
	/**
	 * @param list<string> $enumValues
	 */
	public function __construct(
		public string $key,
		public string $label,
		public ExportFieldType $type = ExportFieldType::String,
		public bool $filterable = true,
		public bool $defaultSelected = true,
		public array $enumValues = [],
		public ?string $sqlExpression = null,
		public bool $sqlCastTextForLike = false,
	) {
	}

	/**
	 * Public metadata serialized to the Admin UI. Never includes sqlExpression.
	 *
	 * @return array<string, mixed>
	 */
	public function toPublicArray(): array
	{
		return [
			'key' => $this->key,
			'label' => $this->label,
			'type' => $this->type->value,
			'filterable' => $this->filterable,
			'defaultSelected' => $this->defaultSelected,
			'enumValues' => $this->enumValues,
			'operators' => $this->filterable ?
				array_map(static fn (ConditionOperator $op): array => [
					'value' => $op->value,
					'label' => $op->label(),
					'unary' => $op->isUnary(),
					'multi' => $op->expectsArray(),
				], ConditionOperator::allowedForType($this->type)) :
				[],
		];
	}
}
