<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Dto;

final readonly class BrandLintFinding
{
	public const CATEGORY_GLOSSARY = 'glossary';
	public const CATEGORY_PII = 'pii';
	public const CATEGORY_REGULATORY = 'regulatory';
	public const CATEGORY_TONE = 'tone';

	public const SEVERITY_ERROR = 'error';
	public const SEVERITY_WARNING = 'warning';

	public function __construct(
		public string $code,
		public string $category,
		public string $severity,
		public string $message,
		public ?string $blockId = null,
		public string $field = 'content',
		public ?string $matchedText = null,
		public ?string $suggestion = null,
		public ?int $ruleId = null,
		public ?string $criterion = null,
	) {
	}

	public function isError(): bool
	{
		return self::SEVERITY_ERROR === $this->severity;
	}

	/**
	 * @return array{
	 *     code: string,
	 *     category: string,
	 *     severity: string,
	 *     message: string,
	 *     blockId: ?string,
	 *     field: string,
	 *     matchedText: ?string,
	 *     suggestion: ?string,
	 *     ruleId: ?int,
	 *     criterion: ?string
	 * }
	 */
	public function toArray(): array
	{
		return [
			'code' => $this->code,
			'category' => $this->category,
			'severity' => $this->severity,
			'message' => $this->message,
			'blockId' => $this->blockId,
			'field' => $this->field,
			'matchedText' => $this->matchedText,
			'suggestion' => $this->suggestion,
			'ruleId' => $this->ruleId,
			'criterion' => $this->criterion,
		];
	}
}
