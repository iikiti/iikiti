<?php

declare(strict_types=1);

namespace iikiti\CMS\MessageHandler;

use iikiti\CMS\Content\Release\ScheduledReleaseProcessor;
use iikiti\CMS\Message\ProcessScheduledReleases;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessScheduledReleasesHandler
{
	public function __construct(private ScheduledReleaseProcessor $processor)
	{
	}

	public function __invoke(ProcessScheduledReleases $message): void
	{
		$this->processor->processDue(limit: $message->limit);
	}
}
