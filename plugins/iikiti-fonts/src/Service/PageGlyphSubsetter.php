<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Service;

use iikiti\Extension\Fonts\Message\GeneratePageFontSubsetMessage;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Bounded coordinator for opt-in `subset_mode: page_exact` per-page glyph
 * subsetting. Extracts unique Unicode codepoints from rendered HTML text,
 * checks cached subsets, and dispatches deduplicated async Messenger jobs on
 * misses without blocking TTFB.
 */
final readonly class PageGlyphSubsetter
{
	public const int MAX_CODEPOINTS = 4_096;
	public const int MAX_SUBSETS_PER_VARIANT = 64;
	public const int MAX_ENQUEUES_PER_MINUTE = 15;
	private const int QUEUE_DEDUPE_TTL_SECONDS = 120;

	public function __construct(
		private ?MessageBusInterface $bus = null,
		#[Autowire(service: 'cache.app')]
		private ?CacheItemPoolInterface $cachePool = null,
	) {
	}

	/**
	 * Extracts sorted, deduplicated Unicode scalar values from rendered HTML.
	 * Strips `<script>`, `<style>`, `<template>`, and HTML tags before scanning.
	 *
	 * @return list<int>
	 */
	public function extractCodepointsFromHtml(string $html): array
	{
		$stripped = (string) preg_replace('#<(script|style|template)\b[^>]*>.*?</\1>#is', ' ', $html);
		$text = html_entity_decode(strip_tags($stripped), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		$seen = [0x20 => true]; // Always keep ASCII space
		$chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
		if (false !== $chars) {
			foreach ($chars as $char) {
				$cp = \IntlChar::ord($char);
				if ($cp < 0x20 || ($cp >= 0xD800 && $cp <= 0xDFFF) || $cp > 0x10FFFF) {
					continue;
				}
				$seen[$cp] = true;
				if (count($seen) >= self::MAX_CODEPOINTS) {
					break;
				}
			}
		}

		$codepoints = array_keys($seen);
		sort($codepoints);

		return $codepoints;
	}

	/**
	 * @param list<int> $codepoints
	 *
	 * @return array{token:string,codepointsHash:string}
	 */
	public static function computeToken(int $siteId, string $variantSha256, array $codepoints): array
	{
		$codepointsHash = hash('sha256', implode(',', $codepoints));
		$token = hash('sha256', sprintf('page:%d:%s:%s', $siteId, $variantSha256, $codepointsHash));

		return [
			'token' => $token,
			'codepointsHash' => $codepointsHash,
		];
	}

	/**
	 * Looks up a cached exact page subset for the variant + site.
	 * If missing, dispatches a deduplicated async generation job and returns null.
	 *
	 * @param array<string, mixed> $variant
	 * @param list<int>            $codepoints
	 */
	public function resolveOrEnqueue(
		int $siteId,
		int $familyId,
		array $variant,
		array $codepoints,
	): ?string {
		$variantSha256 = (string) ($variant['sha256'] ?? '');
		$variantId = (string) ($variant['id'] ?? '');
		if ('' === $variantSha256 || '' === $variantId || [] === $codepoints || count($codepoints) > self::MAX_CODEPOINTS) {
			return null;
		}

		['token' => $token, 'codepointsHash' => $codepointsHash] = self::computeToken($siteId, $variantSha256, $codepoints);

		$pageSubsets = is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [];
		foreach ($pageSubsets as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$entrySiteId = (int) ($entry['siteId'] ?? 0);
			if (($entry['token'] ?? '') === $token && $entrySiteId === $siteId) {
				return $token;
			}
		}

		$this->enqueueIfNotLocked(new GeneratePageFontSubsetMessage(
			siteId: $siteId,
			familyId: $familyId,
			variantId: $variantId,
			variantSha256: $variantSha256,
			token: $token,
			codepointsHash: $codepointsHash,
			codepoints: $codepoints,
		));

		return null;
	}

	private function enqueueIfNotLocked(GeneratePageFontSubsetMessage $message): void
	{
		if (null === $this->bus) {
			return;
		}

		if (null !== $this->cachePool) {
			try {
				$rateKey = sprintf('fonts.page_subset.rate.%d.%s.%d', $message->siteId, substr($message->variantSha256, 0, 16), (int) floor(time() / 60));
				$rateItem = $this->cachePool->getItem($rateKey);
				$count = $rateItem->isHit() && is_int($rateItem->get()) ? $rateItem->get() : 0;
				if ($count >= self::MAX_ENQUEUES_PER_MINUTE) {
					return;
				}
				$lockKey = 'fonts.page_subset.queued.'.$message->token;
				$item = $this->cachePool->getItem($lockKey);
				if ($item->isHit()) {
					return;
				}
				$item->set(true);
				$item->expiresAfter(self::QUEUE_DEDUPE_TTL_SECONDS);
				$this->cachePool->save($item);
				$rateItem->set($count + 1);
				$rateItem->expiresAfter(90);
				$this->cachePool->save($rateItem);
			} catch (\Throwable) {
				// Proceed without dedupe lock if cache fails.
			}
		}

		try {
			$this->bus->dispatch($message);
		} catch (\Throwable) {
			// Never break page rendering on async dispatch error.
		}
	}
}
