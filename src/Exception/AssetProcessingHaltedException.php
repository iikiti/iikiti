<?php

declare(strict_types=1);

namespace iikiti\CMS\Exception;

/**
 * Thrown by a pre-scan security asset processor (e.g. malware scanning) to
 * cleanly stop downstream media/AI processors without marking the asset
 * workflow as failed or triggering unwanted Messenger retries.
 */
final class AssetProcessingHaltedException extends \RuntimeException
{
	public function __construct(
		public readonly string $reason,
		public readonly string $outcome = 'halted',
		?\Throwable $previous = null,
	) {
		parent::__construct($reason, 0, $previous);
	}
}
