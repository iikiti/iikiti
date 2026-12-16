<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineNodeResult
{
	public const STATUS_CONTINUE = 'continue';
	public const STATUS_STOP_SILENTLY = 'stop_silently';
	public const STATUS_THROW_ERROR = 'throw_error';
	public const STATUS_SUSPEND = 'suspend';

	/**
	 * @param array<string, mixed> $outputs        Map of output socket name => value
	 * @param list<string>|null    $activeBranches If non-null, only edges from these output sockets fire
	 * @param array<string, mixed> $metadata
	 */
	public function __construct(
		public string $status = self::STATUS_CONTINUE,
		public array $outputs = [],
		public ?array $activeBranches = null,
		public ?string $errorCode = null,
		public ?string $errorMessage = null,
		public ?PipelineStepResponse $stepResponse = null,
		public array $metadata = [],
	) {
	}

	/**
	 * @param array<string, mixed> $outputs
	 * @param list<string>|null    $activeBranches
	 * @param array<string, mixed> $metadata
	 */
	public static function continue(array $outputs = [], ?array $activeBranches = null, array $metadata = []): self
	{
		return new self(self::STATUS_CONTINUE, $outputs, $activeBranches, metadata: $metadata);
	}

	/** @param array<string, mixed> $metadata */
	public static function stopSilently(array $metadata = []): self
	{
		return new self(self::STATUS_STOP_SILENTLY, metadata: $metadata);
	}

	public static function throwError(string $errorCode, string $errorMessage): self
	{
		return new self(self::STATUS_THROW_ERROR, errorCode: $errorCode, errorMessage: $errorMessage);
	}

	public static function suspend(PipelineStepResponse $stepResponse): self
	{
		return new self(self::STATUS_SUSPEND, stepResponse: $stepResponse);
	}
}
