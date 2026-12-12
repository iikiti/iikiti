<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\MessageHandler;

use iikiti\Extension\ContentHealth\Message\RunLinkScanMessage;
use iikiti\Extension\ContentHealth\Service\LinkScannerService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RunLinkScanMessageHandler
{
	public function __construct(
		private LinkScannerService $scanner,
	) {
	}

	public function __invoke(RunLinkScanMessage $message): void
	{
		$this->scanner->scanSite($message->siteId, $message->triggerType, $message->scope);
	}
}
