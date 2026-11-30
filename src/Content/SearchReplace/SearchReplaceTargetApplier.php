<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SearchReplace;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;

/**
 * Applies Search & Replace to a single locked target and records a new
 * `replace` revision (plus optional publish). Shared by synchronous runs and
 * {@see SearchReplaceBatchHandler} without creating a DI cycle with BatchManager.
 */
final readonly class SearchReplaceTargetApplier
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentTargetLock $lock,
		private RevisionRecorder $recorder,
		private TextMatcher $matcher,
		private TextValueWalker $walker,
		private PresenceStore $presence,
		private ?AuditRecorder $auditRecorder = null,
		private ?ContentPublishingManager $publishingManager = null,
	) {
	}

	/**
	 * @param list<string>|null                 $locales
	 * @param array<string,list<int>|true>|null $selected null means all matches in target
	 *
	 * @return array<string,mixed>
	 */
	public function apply(
		User $user,
		int $siteId,
		string $type,
		int $id,
		string $basisHash,
		string $search,
		string $replacement,
		bool $regex,
		bool $caseSensitive,
		bool $wholeWord,
		?array $locales,
		?array $selected,
		?string $note,
		bool $publish,
		string $runId,
	): array {
		$deadline = $this->matcher->deadline();

		$outcome = $this->lock->run($type, $id, function (RevisionTargetProviderInterface $provider, DbObject $target, \DateTimeImmutable $now) use ($siteId, $user, $basisHash, $search, $replacement, $regex, $caseSensitive, $wholeWord, $locales, $selected, $note, $publish, $runId, $deadline): array {
			$targetSite = (int) $target->getSiteId();
			if ($targetSite !== $siteId && !(($target instanceof Template || $target instanceof \iikiti\CMS\Entity\Object\ReusableBlock) && 0 === $targetSite)) {
				return ['targetType' => $provider->type(), 'targetId' => (int) $target->getId(), 'status' => 'not_found', 'replacedCount' => 0];
			}
			if (!$provider->authorize($user, $target, 'write') || ($publish && !$provider->authorize($user, $target, 'publish'))) {
				return ['targetType' => $provider->type(), 'targetId' => (int) $target->getId(), 'status' => 'forbidden', 'replacedCount' => 0];
			}

			$draft = $provider->snapshot($target, RevisionState::Draft);
			if ($draft->hash() !== $basisHash) {
				return ['targetType' => $provider->type(), 'targetId' => (int) $target->getId(), 'status' => 'stale', 'replacedCount' => 0];
			}

			$applied = $this->walker->apply($draft, $search, $replacement, $regex, $caseSensitive, $wholeWord, $locales, $selected, $deadline);
			if (0 === $applied['count']) {
				return ['targetType' => $provider->type(), 'targetId' => (int) $target->getId(), 'status' => 'no_match', 'replacedCount' => 0];
			}

			$this->recorder->captureDraft($provider->type(), $target, $draft, $user, $now, force: true);

			$channels = $provider->channels();
			$scope = in_array('blocks', $channels, true) ? RestoreScope::Both : RestoreScope::Settings;
			$provider->applyToDraft($target, $applied['snapshot'], $scope);

			$rawEpoch = $target->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue();
			$newEpoch = (is_numeric($rawEpoch) ? (int) $rawEpoch : 0) + 1;
			$target->setProperty(RoomChannel::EPOCH_PROPERTY, $newEpoch);

			$replaceRev = $this->recorder->record(
				$provider->type(),
				$target,
				RevisionKind::Replace,
				RevisionState::Draft,
				$applied['snapshot'],
				$now,
				$user->getId(),
				$user->getUsername(),
				$note,
				['run_id' => $runId, 'match_count' => $applied['count']],
			);
			$this->recorder->markDraftCaptured($target, $applied['snapshot'], $user, $now);

			$publishedRev = null;
			if ($publish && null === $this->publishingManager) {
				$provider->publishChannels($target, $scope);
				$publishedRev = $this->recorder->record(
					$provider->type(),
					$target,
					$scope->includesBlocks() ? RevisionKind::Publish : RevisionKind::SettingsPublish,
					RevisionState::Published,
					$provider->snapshot($target, RevisionState::Published),
					$now,
					$user->getId(),
					$user->getUsername(),
					$note,
					['run_id' => $runId, 'match_count' => $applied['count']],
				);
			}

			$this->entityManager->persist($target);
			$this->entityManager->flush();

			$revNumber = ($publishedRev ?? $replaceRev)?->getRevisionNumber() ?? 0;

			return [
				'targetType' => $provider->type(),
				'targetId' => (int) $target->getId(),
				'status' => 'applied',
				'replacedCount' => $applied['count'],
				'epoch' => $newEpoch,
				'revisionNumber' => $revNumber,
			];
		});

		if (null === $outcome) {
			return ['targetType' => $type, 'targetId' => $id, 'status' => 'not_found', 'replacedCount' => 0];
		}

		if ('applied' === $outcome['status']) {
			if ($publish && null !== $this->publishingManager) {
				$pubOutcome = $this->publishingManager->requestPublish($type, $id, $user);
				$outcome['published'] = true === $pubOutcome['ok'];
				if (!$pubOutcome['ok']) {
					$outcome['workflowRequired'] = true;
					$outcome['error'] = $pubOutcome['error'] ?? 'Approval workflow required before publishing.';
				}
			}
			$this->presence->setContentReplaced($type, $id, (int) $outcome['epoch'], (int) $outcome['revisionNumber'], $user->getUsername());
			$this->auditRecorder?->record(
				summary: sprintf('Replaced %d occurrence(s) in %s #%d', $outcome['replacedCount'], $type, $id),
				action: 'updated',
				objectType: match ($type) {
					'template' => 'Template',
					'reusable_block' => 'ReusableBlock',
					'site_home' => 'Site',
					default => 'Page',
				},
				objectId: $id,
				details: ['runId' => $runId, 'revisionNumber' => $outcome['revisionNumber'], 'publish' => $publish],
			);
		}

		return $outcome;
	}
}
