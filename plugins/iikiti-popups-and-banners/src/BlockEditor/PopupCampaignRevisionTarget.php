<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\BlockEditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;

final readonly class PopupCampaignRevisionTarget implements RevisionTargetProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PopupCampaignEditorTarget $editorTarget,
		private PermissionChecker $permissionChecker,
		private SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	public function type(): string
	{
		return PopupCampaignEditorTarget::CONTEXT_TYPE;
	}

	public function supports(string $type): bool
	{
		return PopupCampaignEditorTarget::CONTEXT_TYPE === $type;
	}

	/** @return list<'blocks'|'settings'> */
	public function channels(): array
	{
		return ['blocks', 'settings'];
	}

	public function load(int $id): ?DbObject
	{
		$repository = $this->entityManager->getRepository(PopupCampaign::class);
		$object = $repository->find($id, null, null, ['cache' => false, 'filterBySite' => false, 'filterByPublished' => false]);

		return $object instanceof PopupCampaign ? $object : null;
	}

	public function authorize(User $user, DbObject $target, string $action): bool
	{
		return $this->editorTarget->canAccessTarget($user, $target, $this->permissionChecker, $this->siteAccessPolicy, $action);
	}

	public function snapshot(DbObject $target, RevisionState $state): RevisionSnapshot
	{
		$keys = $this->contentKeys();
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

	/** @return array{blocks: int, settings: int} */
	public function versions(DbObject $target): array
	{
		$keys = $this->contentKeys();

		return [
			'blocks' => self::intProperty($target, $keys->versionKey),
			'settings' => self::intProperty($target, 'settings_version'),
		];
	}

	public function applyToDraft(DbObject $target, RevisionSnapshot $snapshot, RestoreScope $scope): void
	{
		$keys = $this->contentKeys();
		if ($scope->includesBlocks()) {
			$target->setProperty($keys->draftKey, $snapshot->blocks ?? []);
			$target->setProperty($keys->versionKey, self::intProperty($target, $keys->versionKey) + 1);
		}
		if ($scope->includesSettings()) {
			$target->setProperty('settings_draft', $snapshot->settings);
			$target->setProperty('settings_version', self::intProperty($target, 'settings_version') + 1);
		}
	}

	public function publishChannels(DbObject $target, RestoreScope $scope): void
	{
		$keys = $this->contentKeys();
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

	private function contentKeys(): BlockContentKeys
	{
		return $this->editorTarget->contentKeys();
	}

	/** @return array<string, mixed>|null */
	private static function arrayProperty(DbObject $target, string $name): ?array
	{
		$value = $target->getProperties()->get($name)?->getValue();

		return is_array($value) ? $value : null;
	}

	private static function intProperty(DbObject $target, string $name): int
	{
		$value = $target->getProperties()->get($name)?->getValue();

		return is_numeric($value) ? (int) $value : 0;
	}
}
