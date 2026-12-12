<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Tracking;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.communications.open_tracking_strategy')]
interface OpenTrackingStrategyInterface
{
	public function getKey(): string;

	public function injectOpenPixel(
		string $html,
		int $commMessageId,
		int $siteId,
		bool $trackingConsented,
		string $baseUrl,
	): string;
}
