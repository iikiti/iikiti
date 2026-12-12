<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Tracking;

final class NoneTrackingStrategy implements ClickTrackingStrategyInterface, OpenTrackingStrategyInterface
{
	public function getKey(): string
	{
		return 'none';
	}

	public function rewriteLinks(string $html, int $commMessageId, int $siteId, array $links, string $baseUrl): string
	{
		return $html;
	}

	public function injectOpenPixel(string $html, int $commMessageId, int $siteId, bool $trackingConsented, string $baseUrl): string
	{
		return $html;
	}
}
