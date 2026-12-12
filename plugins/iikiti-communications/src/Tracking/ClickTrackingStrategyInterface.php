<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Tracking;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.communications.click_tracking_strategy')]
interface ClickTrackingStrategyInterface
{
	public function getKey(): string;

	/**
	 * @param list<string> $links
	 */
	public function rewriteLinks(
		string $html,
		int $commMessageId,
		int $siteId,
		array $links,
		string $baseUrl,
	): string;
}
