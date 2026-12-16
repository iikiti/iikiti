<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Message;

final readonly class ExecutePipelineRunMessage
{
	/**
	 * @param array<string, mixed> $triggerPayload
	 * @param array<string, mixed> $seedOutputs    Optional node outputs when replaying from a failed node
	 */
	public function __construct(
		public int $runId,
		public int $siteId,
		public array $triggerPayload = [],
		public int $recursionDepth = 0,
		public ?string $resumeFromNodeId = null,
		public array $seedOutputs = [],
	) {
	}
}
