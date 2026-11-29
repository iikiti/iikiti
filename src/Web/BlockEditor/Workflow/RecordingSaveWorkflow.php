<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Workflow;

use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Wraps every save workflow (core or plugin) so content history is recorded no
 * matter which workflow is active. It owns the lock + transaction, snapshots
 * the draft that is about to be overwritten, runs the inner workflow, and
 * records the publish revision.
 */
#[Exclude]
final class RecordingSaveWorkflow implements LocaleAwareSaveWorkflowInterface
{
	private const TARGET_TYPES = ['template', 'object', 'reusable_block'];

	public function __construct(
		private readonly SaveWorkflowInterface $inner,
		private readonly ContentTargetLock $lock,
		private readonly RevisionRecorder $recorder,
	) {
	}

	#[\Override]
	public function getName(): string
	{
		return $this->inner->getName();
	}

	#[\Override]
	public function save(string $contextType, int $contextId, array $tree, ?string $ifMatchVersion, User $user): array
	{
		return $this->saveForLocale($contextType, $contextId, $tree, $ifMatchVersion, $user, null);
	}

	#[\Override]
	public function saveForLocale(
		string $contextType,
		int $contextId,
		array $tree,
		?string $ifMatchVersion,
		User $user,
		?string $contentLocale = null,
	): array {
		$dispatch = fn (): array => null !== $contentLocale && $this->inner instanceof LocaleAwareSaveWorkflowInterface
			? $this->inner->saveForLocale($contextType, $contextId, $tree, $ifMatchVersion, $user, $contentLocale)
			: $this->inner->save($contextType, $contextId, $tree, $ifMatchVersion, $user);

		if (!in_array($contextType, self::TARGET_TYPES, true)) {
			return $dispatch();
		}

		$result = $this->lock->run($contextType, $contextId, function ($provider, $target, $now) use ($contextType, $user, $dispatch): array {
			$before = $provider->snapshot($target, RevisionState::Draft);
			$result = $dispatch();
			if (true === ($result['ok'] ?? false)) {
				$this->recorder->captureDraft($contextType, $target, $before, $user, $now);
				$this->recorder->noteDraftSaved($target, $user, $now);
			}

			return $result;
		});

		// Unknown target: let the inner workflow produce its own "not found" result.
		return $result ?? $dispatch();
	}

	#[\Override]
	public function publish(string $contextType, int $contextId, User $user): array
	{
		return $this->publishForLocale($contextType, $contextId, $user, null);
	}

	#[\Override]
	public function publishForLocale(
		string $contextType,
		int $contextId,
		User $user,
		?string $contentLocale = null,
	): array {
		$dispatch = fn (): array => null !== $contentLocale && $this->inner instanceof LocaleAwareSaveWorkflowInterface
			? $this->inner->publishForLocale($contextType, $contextId, $user, $contentLocale)
			: $this->inner->publish($contextType, $contextId, $user);

		if (!in_array($contextType, self::TARGET_TYPES, true)) {
			return $dispatch();
		}

		$result = $this->lock->run($contextType, $contextId, function ($provider, $target, $now) use ($contextType, $user, $dispatch): array {
			$draft = $provider->snapshot($target, RevisionState::Draft);
			$result = $dispatch();
			if (true === ($result['ok'] ?? false)) {
				$this->recorder->captureDraft($contextType, $target, $draft, $user, $now, force: true);
				$this->recorder->record(
					$contextType,
					$target,
					RevisionKind::Publish,
					RevisionState::Published,
					$provider->snapshot($target, RevisionState::Published),
					$now,
					$user->getId(),
					$user->getUsername(),
				);
			}

			return $result;
		});

		return $result ?? $dispatch();
	}
}
