<?php

declare(strict_types=1);

namespace iikiti\CMS\Message;

final readonly class ProcessScheduledReleases
{
	public function __construct(public int $limit = 20)
	{
	}
}
