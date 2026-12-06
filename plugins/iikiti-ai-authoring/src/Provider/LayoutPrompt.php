<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Provider;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class LayoutPrompt
{
	/**
	 * @param list<array{role:string, content:string}> $repairMessages
	 */
	public function __construct(
		public string $systemPrompt,
		public string $userPrompt,
		public array $repairMessages = [],
	) {
	}

	#[\NoDiscard]
	public function withRepairAttempt(string $previousAssistantOutput, string $violationFeedback): self
	{
		$history = $this->repairMessages;
		$history[] = ['role' => 'assistant', 'content' => $previousAssistantOutput];
		$history[] = ['role' => 'user', 'content' => $violationFeedback];

		return clone($this, ['repairMessages' => $history]);
	}
}
