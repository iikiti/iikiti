<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SearchReplace;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchManager;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Two-phase Search & Replace over revisionable content:
 * 1. `preview()` finds candidates in SQL, scans allow-listed fields, and stores
 *    the bounded match set for 30 minutes (owner + site scoped).
 * 2. `apply()` checks per-target authorization and draft `basisHash` (skipping
 *    any target modified since preview as stale), writes new `replace`
 *    revisions (never modifying older ones), and dispatches large runs (> 25
 *    targets) through the Batch system.
 */
final readonly class SearchReplaceService
{
	public const MAX_PREVIEW_MATCHES = 5000;
	public const SYNC_TARGET_LIMIT = 25;
	public const BATCH_MESSAGE_TYPE = 'content_search_replace';

	public function __construct(
		private RevisionTargetRegistry $targets,
		private TextMatcher $matcher,
		private TextValueWalker $walker,
		private SearchReplaceCandidateFinder $candidates,
		private SearchReplacePreviewStore $store,
		private SearchReplaceTargetApplier $applier,
		private ?BatchManager $batchManager = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @param list<string>|null $locales
	 *
	 * @return array<string,mixed>
	 */
	public function preview(
		User $user,
		int $siteId,
		string $search,
		bool $regex = false,
		bool $caseSensitive = false,
		bool $wholeWord = false,
		?array $locales = null,
		?string $targetType = null,
		?int $targetId = null,
		int $offset = 0,
		int $limit = 100,
	): array {
		$this->matcher->validate($search, $regex);
		$deadline = $this->matcher->deadline();

		$candidateList = null !== $targetType && null !== $targetId ?
			[['type' => $targetType, 'id' => $targetId]] :
			$this->candidates->findCandidates($siteId, $search, $regex);

		$allMatches = [];
		$basisHashes = [];
		$truncated = false;

		foreach ($candidateList as $candidate) {
			$provider = $this->targets->get($candidate['type']);
			$target = $provider?->load($candidate['id']);
			if (null === $provider || null === $target) {
				continue;
			}
			if (!$this->isInSiteScope($target, $siteId) || !$provider->authorize($user, $target, 'write')) {
				continue;
			}

			$draft = $provider->snapshot($target, RevisionState::Draft);
			$basisHash = $draft->hash();
			$found = $this->walker->scan($draft, $search, $regex, $caseSensitive, $wholeWord, $locales, $deadline);
			if ([] === $found) {
				continue;
			}

			$targetKey = $provider->type().':'.$candidate['id'];
			$basisHashes[$targetKey] = $basisHash;
			$targetLabel = $this->targetLabel($target, $provider->type());

			foreach ($found as $match) {
				if (count($allMatches) >= self::MAX_PREVIEW_MATCHES) {
					$truncated = true;
					break 2;
				}
				$matchId = hash('xxh128', $targetKey.'|'.$match['fieldPath'].'|'.($match['locale'] ?? '').'|'.$match['index']);
				$allMatches[] = [
					'matchId' => $matchId,
					'targetType' => $provider->type(),
					'targetId' => $candidate['id'],
					'targetLabel' => $targetLabel,
					'basisHash' => $basisHash,
					'fieldPath' => $match['fieldPath'],
					'locale' => $match['locale'],
					'index' => $match['index'],
					'matched' => $match['matched'],
					'before' => $match['before'],
					'after' => $match['after'],
				];
			}
		}

		$previewId = $this->store->savePreview([
			'userId' => (string) $user->getId(),
			'siteId' => $siteId,
			'search' => $search,
			'regex' => $regex,
			'caseSensitive' => $caseSensitive,
			'wholeWord' => $wholeWord,
			'locales' => $locales,
			'targetType' => $targetType,
			'targetId' => $targetId,
			'truncated' => $truncated,
			'basisHashes' => $basisHashes,
			'matches' => $allMatches,
		]);

		$limit = max(1, min(500, $limit));
		$offset = max(0, $offset);

		return [
			'previewId' => $previewId,
			'totalMatches' => count($allMatches),
			'targetCount' => count($basisHashes),
			'truncated' => $truncated,
			'matches' => array_slice($allMatches, $offset, $limit),
		];
	}

	/**
	 * @param list<string>|'all' $selection
	 *
	 * @return array<string,mixed>
	 */
	public function apply(
		User $user,
		int $siteId,
		string $previewId,
		array|string $selection,
		string $replacement,
		?string $note = null,
		bool $publish = false,
	): array {
		$session = $this->store->getPreview($previewId, (string) $user->getId(), $siteId);
		if (null === $session) {
			throw new NotFoundHttpException('Search & replace preview expired or not found.');
		}

		$search = (string) $session['search'];
		$regex = (bool) $session['regex'];
		$caseSensitive = (bool) $session['caseSensitive'];
		$wholeWord = (bool) $session['wholeWord'];
		/** @var list<string>|null $locales */
		$locales = is_array($session['locales'] ?? null) ? $session['locales'] : null;
		$this->matcher->validate($search, $regex, $replacement);

		$grouped = $this->groupSelectedMatches($session, $selection);
		$runId = bin2hex(random_bytes(16));

		if (count($grouped) > self::SYNC_TARGET_LIMIT && null !== $this->batchManager) {
			$messages = [];
			foreach ($grouped as $entry) {
				$itemKey = sprintf('%s:%d', $entry['type'], $entry['id']);
				$idempotencyKey = sprintf('sr:%s:%s:%s', $runId, $itemKey, substr($entry['basisHash'], 0, 12));
				$messages[] = new BatchMessage(
					$itemKey,
					self::BATCH_MESSAGE_TYPE,
					[
						'runId' => $runId,
						'siteId' => $siteId,
						'targetType' => $entry['type'],
						'targetId' => $entry['id'],
						'basisHash' => $entry['basisHash'],
						'search' => $search,
						'replacement' => $replacement,
						'regex' => $regex,
						'caseSensitive' => $caseSensitive,
						'wholeWord' => $wholeWord,
						'locales' => $locales,
						'selected' => $entry['selected'],
						'note' => $note,
						'publish' => $publish,
					],
					sprintf('Replace in %s #%d', $entry['type'], $entry['id']),
					$idempotencyKey,
				);
			}

			$job = $this->batchManager->submit(
				sprintf('Search & Replace (%d targets)', count($grouped)),
				$messages,
				null,
				$siteId,
				$user->getId(),
			);

			$summary = [
				'runId' => $runId,
				'mode' => 'batch',
				'batchJobId' => (string) $job->getId(),
				'ownerId' => (string) $user->getId(),
				'siteId' => $siteId,
				'targetCount' => count($grouped),
				'status' => 'queued',
			];
			$this->store->saveRun($runId, $summary);

			$this->auditRecorder?->record(
				summary: sprintf('Queued batch Search & Replace across %d targets', count($grouped)),
				action: 'updated',
				objectType: 'Site',
				objectId: $siteId,
				details: ['runId' => $runId, 'batchJobId' => (string) $job->getId(), 'publish' => $publish],
			);

			return $summary;
		}

		$results = [];
		$replacedTotal = 0;
		$staleCount = 0;
		$updatedTargets = 0;

		foreach ($grouped as $entry) {
			$res = $this->applier->apply(
				$user,
				$siteId,
				$entry['type'],
				$entry['id'],
				$entry['basisHash'],
				$search,
				$replacement,
				$regex,
				$caseSensitive,
				$wholeWord,
				$locales,
				$entry['selected'],
				$note,
				$publish,
				$runId,
			);
			$results[] = $res;
			if ('applied' === $res['status']) {
				++$updatedTargets;
				$replacedTotal += (int) $res['replacedCount'];
			} elseif ('stale' === $res['status']) {
				++$staleCount;
			}
		}

		$summary = [
			'runId' => $runId,
			'mode' => 'sync',
			'ownerId' => (string) $user->getId(),
			'siteId' => $siteId,
			'status' => 'completed',
			'updatedTargets' => $updatedTargets,
			'staleTargets' => $staleCount,
			'replacedCount' => $replacedTotal,
			'results' => $results,
		];
		$this->store->saveRun($runId, $summary);

		$this->auditRecorder?->record(
			summary: sprintf('Search & Replace updated %d target(s) (%d replacements, %d stale skipped)', $updatedTargets, $replacedTotal, $staleCount),
			action: 'updated',
			objectType: 'Site',
			objectId: $siteId,
			details: ['runId' => $runId, 'updatedTargets' => $updatedTargets, 'replacedCount' => $replacedTotal, 'staleTargets' => $staleCount, 'publish' => $publish],
		);

		return $summary;
	}

	/** @return array<string,mixed> */
	public function getRunStatus(string $runId, User $user, bool $isAdmin = false): array
	{
		$run = $this->store->getRun($runId);
		if (null === $run) {
			throw new NotFoundHttpException('Search & replace run not found.');
		}
		if (!$isAdmin && (string) ($run['ownerId'] ?? '') !== (string) $user->getId()) {
			throw new AccessDeniedHttpException('Forbidden.');
		}

		return $run;
	}

	/**
	 * @param array<string,mixed> $session
	 * @param list<string>|'all'  $selection
	 *
	 * @return list<array{type:string, id:int, basisHash:string, selected:array<string,list<int>|true>|null}>
	 */
	private function groupSelectedMatches(array $session, array|string $selection): array
	{
		$grouped = [];
		$isAll = 'all' === $selection;

		// When preview was truncated and user asks for 'all', re-scan candidates at apply time.
		if ($isAll && true === ($session['truncated'] ?? false)) {
			$siteId = (int) $session['siteId'];
			$search = (string) $session['search'];
			$regex = (bool) $session['regex'];
			$candidateList = null !== ($session['targetType'] ?? null) && null !== ($session['targetId'] ?? null) ?
				[['type' => (string) $session['targetType'], 'id' => (int) $session['targetId']]] :
				$this->candidates->findCandidates($siteId, $search, $regex);

			foreach ($candidateList as $candidate) {
				$provider = $this->targets->get($candidate['type']);
				$target = $provider?->load($candidate['id']);
				if (null === $provider || null === $target || !$this->isInSiteScope($target, $siteId)) {
					continue;
				}
				$key = $provider->type().':'.$candidate['id'];
				$basisHash = $session['basisHashes'][$key] ?? $provider->snapshot($target, RevisionState::Draft)->hash();
				$grouped[$key] = ['type' => $provider->type(), 'id' => $candidate['id'], 'basisHash' => $basisHash, 'selected' => null];
			}

			return array_values($grouped);
		}

		$selectedSet = $isAll ? null : array_flip($selection);
		foreach ($session['matches'] ?? [] as $match) {
			if (!is_array($match)) {
				continue;
			}
			$matchId = (string) ($match['matchId'] ?? '');
			if (null !== $selectedSet && !isset($selectedSet[$matchId])) {
				continue;
			}
			$type = (string) $match['targetType'];
			$id = (int) $match['targetId'];
			$key = $type.':'.$id;
			if (!isset($grouped[$key])) {
				$grouped[$key] = [
					'type' => $type,
					'id' => $id,
					'basisHash' => (string) $match['basisHash'],
					'selected' => $isAll ? null : [],
				];
			}
			if (!$isAll) {
				$pathKey = ((string) $match['fieldPath']).'|'.((string) ($match['locale'] ?? ''));
				$grouped[$key]['selected'][$pathKey][] = (int) $match['index'];
			}
		}

		return array_values($grouped);
	}

	private function isInSiteScope(DbObject $target, int $siteId): bool
	{
		$targetSite = (int) $target->getSiteId();

		return $targetSite === $siteId || (($target instanceof Template || $target instanceof \iikiti\CMS\Entity\Object\ReusableBlock) && 0 === $targetSite);
	}

	private function targetLabel(DbObject $target, string $type): string
	{
		$title = $target->getProperties()->get('title')?->getValue();
		if (is_string($title) && '' !== $title) {
			return $title;
		}
		if (is_array($title) && 'localized' === ($title['$type'] ?? null) && is_array($title['translations'] ?? null)) {
			$first = reset($title['translations']);
			if (is_string($first) && '' !== $first) {
				return $first;
			}
		}

		return sprintf('%s #%d', ucfirst($type), (int) $target->getId());
	}
}
