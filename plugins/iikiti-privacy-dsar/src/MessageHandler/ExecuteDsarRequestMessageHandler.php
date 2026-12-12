<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\MessageHandler;

use iikiti\Extension\PrivacyDsar\Message\ExecuteDsarRequestMessage;
use iikiti\Extension\PrivacyDsar\Service\DsarOrchestrator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ExecuteDsarRequestMessageHandler
{
	public function __construct(
		private DsarOrchestrator $orchestrator,
	) {
	}

	public function __invoke(ExecuteDsarRequestMessage $message): void
	{
		$this->orchestrator->execute($message->requestUuid);
	}
}
