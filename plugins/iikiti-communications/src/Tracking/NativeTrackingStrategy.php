<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Tracking;

use iikiti\Extension\Communications\Service\TokenSigner;

final readonly class NativeTrackingStrategy implements ClickTrackingStrategyInterface, OpenTrackingStrategyInterface
{
	private const int TRACKING_TTL_SECONDS = 7_776_000; // 90 days

	public function __construct(
		private TokenSigner $tokenSigner,
	) {
	}

	public function getKey(): string
	{
		return 'native';
	}

	public function rewriteLinks(string $html, int $commMessageId, int $siteId, array $links, string $baseUrl): string
	{
		if ([] === $links || '' === $baseUrl) {
			return $html;
		}

		$base = rtrim($baseUrl, '/');
		foreach ($links as $idx => $destination) {
			$token = $this->tokenSigner->sign('click', [
				'mid' => $commMessageId,
				'sid' => $siteId,
				'idx' => $idx,
			], self::TRACKING_TTL_SECONDS);
			$trackedUrl = $base.'/communications/t/c/'.rawurlencode($token);
			$escapedDest = htmlspecialchars($destination, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$html = str_replace('href="'.$escapedDest.'"', 'href="'.$trackedUrl.'"', $html);
		}

		return $html;
	}

	public function injectOpenPixel(string $html, int $commMessageId, int $siteId, bool $trackingConsented, string $baseUrl): string
	{
		if (!$trackingConsented || '' === $baseUrl) {
			return $html;
		}

		$token = $this->tokenSigner->sign('open', [
			'mid' => $commMessageId,
			'sid' => $siteId,
		], self::TRACKING_TTL_SECONDS);
		$pixelUrl = rtrim($baseUrl, '/').'/communications/t/o/'.rawurlencode($token);
		$pixelTag = sprintf('<img src="%s" width="1" height="1" alt="" style="display:none;width:1px;height:1px;">', $pixelUrl);

		if (str_contains($html, '</body>')) {
			return str_replace('</body>', $pixelTag.'</body>', $html);
		}

		return $html.$pixelTag;
	}
}
