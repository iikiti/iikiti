<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\MessageHandler;

use iikiti\Extension\ContentHealth\Message\EvaluateStalenessMessage;
use iikiti\Extension\ContentHealth\Service\ContentStalenessEvaluator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class EvaluateStalenessMessageHandler
{
	public function __construct(
		private ContentStalenessEvaluator $evaluator,
	) {
	}

	public function __invoke(EvaluateStalenessMessage $message): void
	{
		$this->evaluator->evaluateSite($message->siteId);
	}
}
