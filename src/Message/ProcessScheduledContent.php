<?php

declare(strict_types=1);

namespace iikiti\CMS\Message;

/**
 * Triggered every minute by Symfony Scheduler to process due scheduled
 * publishes (`publish_at`) and unpublishes (`unpublish_at`).
 */
final readonly class ProcessScheduledContent
{
}
