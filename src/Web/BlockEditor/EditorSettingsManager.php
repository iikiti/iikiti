<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\ContentTargetLock;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionRecorder;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\SiteHomeRevisionTarget;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;

/**
 * Draft and published settings stored on Page and Template object properties.
 *
 * When the revision services are available every save/publish runs under the
 * target lock and records content history (see docs/content-revisions.md).
 */
final class EditorSettingsManager
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ?ContentTargetLock $lock = null,
		private readonly ?RevisionRecorder $recorder = null,
	) {
	}

	/**
	 * @return array{values:array<string,mixed>,version:int,hasDraft:bool}
	 */
	public function state(DbObject $object): array
	{
		$properties = $object->getProperties();
		$published = $properties->get('settings')?->getValue();
		$draft = $properties->get('settings_draft')?->getValue();
		$version = $properties->get('settings_version')?->getValue();
		$values = is_array($draft) ? $draft : (is_array($published) ? $published : []);
		$storedMode = $properties->get('editing_mode')?->getValue();
		if (is_string($storedMode) && '' !== $storedMode) {
			$values['editingMode'] = $storedMode;
		}

		return [
			'values' => $values,
			'version' => is_numeric($version) ? (int) $version : 0,
			'hasDraft' => is_array($draft),
		];
	}

	/** @return array<string,mixed> */
	public function publishedSettings(DbObject $object): array
	{
		$value = $object->getProperties()->get('settings')?->getValue();

		return is_array($value) ? $value : [];
	}

	public function findTarget(string $targetType, int $targetId, ?Site $currentSite = null): ?DbObject
	{
		if ('site_home' === $targetType) {
			if (null === $currentSite || (int) $currentSite->getId() !== $targetId) {
				return null;
			}

			return $currentSite;
		}

		$class = match ($targetType) {
			'page' => Page::class,
			'template' => Template::class,
			'reusable_block' => ReusableBlock::class,
			default => null,
		};
		if (null === $class) {
			return null;
		}

		$repo = $this->entityManager->getRepository($class);
		/** @psalm-suppress TooManyArguments */
		$target = 'reusable_block' === $targetType ?
			$repo->find($targetId, null, null, ['filterBySite' => false, 'filterByPublished' => false]) :
			$repo->find($targetId);
		if (!$target instanceof $class) {
			return null;
		}

		$targetSiteId = (int) $target->getSiteId();
		$currentSiteId = null !== $currentSite ? (int) ($currentSite->getId() ?? 0) : 0;
		if ($targetSiteId > 0 && $currentSiteId > 0 && $targetSiteId !== $currentSiteId) {
			return null;
		}

		return $target;
	}

	/**
	 * @param array<string,mixed> $values
	 *
	 * @return array{ok:bool,version:int,conflict:bool}
	 */
	public function save(DbObject $target, array $values, ?string $ifMatchVersion, ?User $author = null): array
	{
		$type = $this->revisionType($target);
		if (null === $type || null === $this->lock || null === $this->recorder) {
			return $this->writeDraft($target, $values, $ifMatchVersion);
		}

		// Persist any pre-lock handler normalization before reloading under the lock (small pre-lock window).
		$this->entityManager->flush();
		$result = $this->lock->run($type, (int) $target->getId(), function ($provider, DbObject $fresh, \DateTimeImmutable $now) use ($type, $values, $ifMatchVersion, $author): array {
			$before = $provider->snapshot($fresh, RevisionState::Draft);
			$result = $this->writeDraft($fresh, $values, $ifMatchVersion);
			if ($result['ok']) {
				$this->recorder->captureDraft($type, $fresh, $before, $author, $now);
				$this->recorder->noteDraftSaved($fresh, $author, $now);
			}

			return $result;
		});

		return $result ?? $this->writeDraft($target, $values, $ifMatchVersion);
	}

	/**
	 * @return array{ok:bool,version:int,conflict:bool,hasDraft:bool}
	 */
	public function publish(DbObject $target, ?string $ifMatchVersion, ?User $author = null): array
	{
		$type = $this->revisionType($target);
		if (null === $type || null === $this->lock || null === $this->recorder) {
			return $this->promoteDraft($target, $ifMatchVersion);
		}

		// Persist any pre-lock validator normalization before reloading under the lock (small pre-lock window).
		$this->entityManager->flush();
		$result = $this->lock->run($type, (int) $target->getId(), function ($provider, DbObject $fresh, \DateTimeImmutable $now) use ($type, $ifMatchVersion, $author): array {
			$draft = $provider->snapshot($fresh, RevisionState::Draft);
			$result = $this->promoteDraft($fresh, $ifMatchVersion);
			// A no-op publish (no settings draft) yields an unchanged snapshot, which the recorder deduplicates.
			if ($result['ok'] && !$result['conflict']) {
				$this->recorder->captureDraft($type, $fresh, $draft, $author, $now, force: true);
				$this->recorder->record(
					$type,
					$fresh,
					RevisionKind::SettingsPublish,
					RevisionState::Published,
					$provider->snapshot($fresh, RevisionState::Published),
					$now,
					$author?->getId(),
					$author?->getUsername(),
				);
			}

			return $result;
		});

		return $result ?? $this->promoteDraft($target, $ifMatchVersion);
	}

	/**
	 * @param array<string,mixed> $values
	 *
	 * @return array{ok:bool,version:int,conflict:bool}
	 */
	private function writeDraft(DbObject $target, array $values, ?string $ifMatchVersion): array
	{
		$version = $this->version($target);
		if (null !== $ifMatchVersion && (string) $version !== $ifMatchVersion) {
			return ['ok' => false, 'version' => $version, 'conflict' => true];
		}

		$target->setProperty('settings_draft', $values);
		$newVersion = $version + 1;
		$target->setProperty('settings_version', $newVersion);
		$this->entityManager->persist($target);
		$this->entityManager->flush();

		return ['ok' => true, 'version' => $newVersion, 'conflict' => false];
	}

	/**
	 * @return array{ok:bool,version:int,conflict:bool,hasDraft:bool}
	 */
	private function promoteDraft(DbObject $target, ?string $ifMatchVersion): array
	{
		$version = $this->version($target);
		if (null !== $ifMatchVersion && (string) $version !== $ifMatchVersion) {
			return ['ok' => false, 'version' => $version, 'conflict' => true, 'hasDraft' => is_array($target->getProperties()->get('settings_draft')?->getValue())];
		}

		$draft = $target->getProperties()->get('settings_draft')?->getValue();
		if (!is_array($draft)) {
			return ['ok' => true, 'version' => $version, 'conflict' => false, 'hasDraft' => false];
		}

		$target->setProperty('settings', $draft);
		$target->getProperties()->remove('settings_draft');
		$newVersion = $version + 1;
		$target->setProperty('settings_version', $newVersion);
		$this->entityManager->persist($target);
		$this->entityManager->flush();

		return ['ok' => true, 'version' => $newVersion, 'conflict' => false, 'hasDraft' => false];
	}

	private function version(DbObject $target): int
	{
		$value = $target->getProperties()->get('settings_version')?->getValue();

		return is_numeric($value) ? (int) $value : 0;
	}

	/** Maps a settings target to its revision target type; null when it cannot be versioned. */
	private function revisionType(DbObject $target): ?string
	{
		if (null === $target->getId()) {
			return null;
		}

		return match (true) {
			$target instanceof Template => 'template',
			$target instanceof ReusableBlock => 'reusable_block',
			$target instanceof Site => SiteHomeRevisionTarget::TYPE,
			default => 'object',
		};
	}
}
