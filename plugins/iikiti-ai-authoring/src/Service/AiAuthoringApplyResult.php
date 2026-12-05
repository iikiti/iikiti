<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AiAuthoringApplyResult
{
	/**
	 * @param array<string,list<array<string,mixed>>> $tree
	 */
	public function __construct(
		public bool $ok,
		public int $version,
		public ?int $checkpointNumber,
		public array $tree,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'ok' => $this->ok,
			'version' => $this->version,
			'checkpointNumber' => $this->checkpointNumber,
			'tree' => $this->tree,
		];
	}
}
