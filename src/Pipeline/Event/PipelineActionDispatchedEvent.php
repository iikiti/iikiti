<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Event;

use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a declarative core/plugin pipeline action delegates execution
 * to its owning domain listener. Fails closed if no listener marks it handled.
 */
final class PipelineActionDispatchedEvent extends Event
{
	private ?PipelineNodeResult $result = null;

	public function __construct(
		public readonly PipelineNodeContext $context,
	) {
	}

	public function setResult(PipelineNodeResult $result): void
	{
		$this->result = $result;
		$this->stopPropagation();
	}

	public function getResult(): ?PipelineNodeResult
	{
		return $this->result;
	}

	public function isHandled(): bool
	{
		return null !== $this->result;
	}
}
