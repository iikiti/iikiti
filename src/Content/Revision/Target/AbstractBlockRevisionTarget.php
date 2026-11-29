<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Target;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\ObjectRepository;

/** Shared behaviour of targets that version a block tree plus settings. */
abstract class AbstractBlockRevisionTarget implements RevisionTargetProviderInterface
{
	public function __construct(protected readonly EntityManagerInterface $entityManager)
	{
	}

	#[\Override]
	public function supports(string $type): bool
	{
		return $type === $this->type();
	}

	/** @return list<'blocks'|'settings'> */
	#[\Override]
	public function channels(): array
	{
		return ['blocks', 'settings'];
	}

	#[\Override]
	public function snapshot(DbObject $target, RevisionState $state): RevisionSnapshot
	{
		$keys = BlockContentKeys::forContext($this->type());
		$publishedBlocks = self::arrayProperty($target, $keys->publishedKey);
		$publishedSettings = self::arrayProperty($target, 'settings') ?? [];
		if (RevisionState::Published === $state) {
			return new RevisionSnapshot($publishedBlocks ?? [], $publishedSettings);
		}

		return new RevisionSnapshot(
			self::arrayProperty($target, $keys->draftKey) ?? $publishedBlocks ?? [],
			self::arrayProperty($target, 'settings_draft') ?? $publishedSettings,
		);
	}

	/** @return array{blocks:int, settings:int} */
	#[\Override]
	public function versions(DbObject $target): array
	{
		return [
			'blocks' => self::intProperty($target, BlockContentKeys::forContext($this->type())->versionKey),
			'settings' => self::intProperty($target, 'settings_version'),
		];
	}

	#[\Override]
	public function applyToDraft(DbObject $target, RevisionSnapshot $snapshot, RestoreScope $scope): void
	{
		$keys = BlockContentKeys::forContext($this->type());
		if ($scope->includesBlocks()) {
			$target->setProperty($keys->draftKey, $snapshot->blocks ?? []);
			$target->setProperty($keys->versionKey, self::intProperty($target, $keys->versionKey) + 1);
		}
		if ($scope->includesSettings()) {
			$target->setProperty('settings_draft', $snapshot->settings);
			$target->setProperty('settings_version', self::intProperty($target, 'settings_version') + 1);
		}
	}

	#[\Override]
	public function publishChannels(DbObject $target, RestoreScope $scope): void
	{
		$keys = BlockContentKeys::forContext($this->type());
		if ($scope->includesBlocks()) {
			$draft = self::arrayProperty($target, $keys->draftKey);
			$published = self::arrayProperty($target, $keys->publishedKey) ?? [];
			$target->setProperty($keys->publishedKey, $draft ?? $published);
			$target->setProperty($keys->versionKey, self::intProperty($target, $keys->versionKey) + 1);
		}
		if ($scope->includesSettings()) {
			$settingsDraft = self::arrayProperty($target, 'settings_draft');
			if (null !== $settingsDraft) {
				$target->setProperty('settings', $settingsDraft);
				$target->getProperties()->remove('settings_draft');
				$target->setProperty('settings_version', self::intProperty($target, 'settings_version') + 1);
			}
		}
	}

	/** @param class-string<DbObject> $class */
	protected function findFresh(string $class, int $id): ?DbObject
	{
		if (DbObject::class === $class) {
			$object = $this->entityManager->find(DbObject::class, $id);

			return $object instanceof DbObject ? $object : null;
		}
		/** @var ObjectRepository<DbObject> $repository */
		$repository = $this->entityManager->getRepository($class);
		$object = $repository->find($id, null, null, ['cache' => false, 'filterBySite' => false]);

		return $object instanceof DbObject ? $object : null;
	}

	/** @return array<string,mixed>|null */
	protected static function arrayProperty(DbObject $target, string $name): ?array
	{
		$value = $target->getProperties()->get($name)?->getValue();

		return is_array($value) ? $value : null;
	}

	protected static function intProperty(DbObject $target, string $name): int
	{
		$value = $target->getProperties()->get($name)?->getValue();

		return is_numeric($value) ? (int) $value : 0;
	}
}
