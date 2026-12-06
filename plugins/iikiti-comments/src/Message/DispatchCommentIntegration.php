<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Message;

final readonly class DispatchCommentIntegration
{
	/**
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $config
	 * @param array<string, mixed> $fieldMapping
	 */
	public function __construct(
		public int $deliveryId,
		public int $siteId,
		public int $ruleId,
		public int $commentId,
		public string $providerKey,
		public string $eventType,
		public array $payload,
		public array $config,
		public array $fieldMapping,
	) {
	}
}
