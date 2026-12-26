<?php

declare(strict_types=1);

namespace iikiti\CMS\ServiceWorker;

final readonly class ServiceWorkerCompositionResult
{
	public const string STATE_ACTIVE = 'active';
	public const string STATE_TOMBSTONE = 'tombstone';
	public const string STATE_ERROR = 'error';

	public function __construct(
		public string $state,
		public string $script,
		public string $etag,
	) {
	}
}
