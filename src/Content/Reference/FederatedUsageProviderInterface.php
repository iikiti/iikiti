<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Bridges existing specialized usage indexes (`reusable_block_usages`,
 * `digital_asset_usages`) into unified impact reports without duplicating storage.
 */
#[AutoconfigureTag('iikiti.content.federated_usage_provider')]
interface FederatedUsageProviderInterface
{
	public function getKey(): string;

	/**
	 * @return list<string>
	 */
	public function getSupportedTargetTypes(): array;

	/**
	 * @return list<array<string, mixed>>
	 */
	public function findInbound(string $targetType, string $targetId, ?int $siteId, int $limit, int $offset): array;

	/**
	 * @return array{total: int, live: int, draft: int}
	 */
	public function countInbound(string $targetType, string $targetId, ?int $siteId): array;
}
