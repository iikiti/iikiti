<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

/**
 * Suggests relevant outgoing internal links (for editors) and incoming
 * internal link opportunities (for orphan/target pages).
 */
final class InternalLinkBuilderService
{
	/**
	 * @param array{objectType:string,objectId:int,text:string,existingLinks?:list<string>} $source
	 * @param list<array{
	 *     objectType: string,
	 *     objectId: int,
	 *     title: string,
	 *     path: string,
	 *     focusKeyword?: string,
	 *     secondaryKeywords?: list<string>
	 * }> $candidates
	 *
	 * @return list<array{objectType:string,objectId:int,title:string,path:string,matchedPhrase:string,score:int}>
	 */
	public function suggestOutgoingLinks(array $source, array $candidates, int $limit = 10): array
	{
		$sourceKey = $source['objectType'].':'.$source['objectId'];
		$textLower = mb_strtolower($source['text']);
		$existing = array_flip(array_map(static fn (string $p): string => '/'.trim(strtolower($p), '/'), $source['existingLinks'] ?? []));

		$suggestions = [];
		foreach ($candidates as $cand) {
			if ($cand['objectType'].':'.$cand['objectId'] === $sourceKey) {
				continue;
			}
			$normPath = '/'.trim(strtolower($cand['path']), '/');
			if (isset($existing[$normPath])) {
				continue;
			}

			$phrases = array_values(array_filter(array_unique([
				trim($cand['focusKeyword'] ?? ''),
				...array_map('trim', $cand['secondaryKeywords'] ?? []),
				trim($cand['title']),
			]), static fn (string $p): bool => mb_strlen($p) >= 3));

			$bestScore = 0;
			$bestPhrase = '';
			foreach ($phrases as $idx => $phrase) {
				if (str_contains($textLower, mb_strtolower($phrase))) {
					$score = (0 === $idx ? 30 : 15) + min(20, mb_strlen($phrase));
					if ($score > $bestScore) {
						$bestScore = $score;
						$bestPhrase = $phrase;
					}
				}
			}

			if ($bestScore > 0) {
				$suggestions[] = [
					'objectType' => $cand['objectType'],
					'objectId' => $cand['objectId'],
					'title' => $cand['title'],
					'path' => $cand['path'],
					'matchedPhrase' => $bestPhrase,
					'score' => $bestScore,
				];
			}
		}

		usort($suggestions, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

		return array_slice($suggestions, 0, max(1, $limit));
	}

	/**
	 * @param array{objectType:string,objectId:int,title:string,path:string,focusKeyword?:string}                          $target
	 * @param list<array{objectType:string,objectId:int,title:string,path:string,text:string,existingLinks?:list<string>}> $siteObjects
	 *
	 * @return list<array{sourceObjectType:string,sourceObjectId:int,sourceTitle:string,sourcePath:string,matchedPhrase:string}>
	 */
	public function suggestIncomingLinksForOrphan(array $target, array $siteObjects, int $limit = 10): array
	{
		$targetKey = $target['objectType'].':'.$target['objectId'];
		$targetPath = '/'.trim(strtolower($target['path']), '/');
		$phrases = array_values(array_filter(array_unique([
			trim($target['focusKeyword'] ?? ''),
			trim($target['title']),
		]), static fn (string $p): bool => mb_strlen($p) >= 3));

		$results = [];
		foreach ($siteObjects as $src) {
			if ($src['objectType'].':'.$src['objectId'] === $targetKey) {
				continue;
			}
			$existing = array_map(static fn (string $p): string => '/'.trim(strtolower($p), '/'), $src['existingLinks'] ?? []);
			if (in_array($targetPath, $existing, true)) {
				continue;
			}
			$textLower = mb_strtolower($src['text']);
			foreach ($phrases as $phrase) {
				if (str_contains($textLower, mb_strtolower($phrase))) {
					$results[] = [
						'sourceObjectType' => $src['objectType'],
						'sourceObjectId' => $src['objectId'],
						'sourceTitle' => $src['title'],
						'sourcePath' => $src['path'],
						'matchedPhrase' => $phrase,
					];
					break;
				}
			}
			if (count($results) >= $limit) {
				break;
			}
		}

		return $results;
	}
}
