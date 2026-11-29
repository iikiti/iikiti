<?php

declare(strict_types=1);

namespace iikiti\CMS\MessageHandler;

use iikiti\CMS\Content\Publishing\ScheduledContentProcessor;
use iikiti\CMS\Message\ProcessScheduledContent;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessScheduledContentHandler
{
	public function __construct(private ScheduledContentProcessor $processor)
	{
	}

	public function __invoke(ProcessScheduledContent $message): void
	{
		$this->processor->processDue();
	}
}
