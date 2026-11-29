<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Target;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Web\BlockEditor\EditorSettingsHandlerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Settings-only target for the current site's home settings. Core cannot know
 * who may edit them, so authorization is delegated to the plugin that owns the
 * `site_home` editor settings target; with no such handler the type is unavailable.
 */
final class SiteHomeRevisionTarget implements RevisionTargetProviderInterface
{
	public const TYPE = 'site_home';

	/**
	 * Handlers are iterated lazily: the owning plugin's handler depends on EditorSettingsManager, which depends
	 * (through the target lock) on the revision target registry that holds this provider.
	 *
	 * @param iterable<EditorSettingsHandlerInterface> $handlers
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		#[AutowireIterator('iikiti.cms.editor_settings_handler')]
		private readonly iterable $handlers = [],
	) {
	}

	#[\Override]
	public function type(): string
	{
		return self::TYPE;
	}

	#[\Override]
	public function supports(string $type): bool
	{
		return self::TYPE === $type && null !== $this->handler();
	}

	/** @return list<'blocks'|'settings'> */
	#[\Override]
	public function channels(): array
	{
		return ['settings'];
	}

	#[\Override]
	public function load(int $id): ?DbObject
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent() || (int) SiteRegistry::getCurrent()->getId() !== $id) {
			return null;
		}

		/** @var ObjectRepository<Site> $repository */
		$repository = $this->entityManager->getRepository(Site::class);
		$site = $repository->find($id, null, null, ['cache' => false, 'filterBySite' => false]);

		return $site instanceof Site ? $site : null;
	}

	#[\Override]
	public function authorize(User $user, DbObject $target, string $action): bool
	{
		$handler = $this->handler();
		if (null === $handler || null === $target->getId()) {
			return false;
		}

		[$authorized, $denied] = $handler->authorizeAndLoadTarget(self::TYPE, $target->getId(), $user, 'read' === $action ? 'write' : $action);

		return null === $denied && null !== $authorized;
	}

	#[\Override]
	public function snapshot(DbObject $target, RevisionState $state): RevisionSnapshot
	{
		$published = self::arrayProperty($target, 'settings') ?? [];
		if (RevisionState::Published === $state) {
			return new RevisionSnapshot(null, $published);
		}

		return new RevisionSnapshot(null, self::arrayProperty($target, 'settings_draft') ?? $published);
	}

	/** @return array{settings:int} */
	#[\Override]
	public function versions(DbObject $target): array
	{
		$value = $target->getProperties()->get('settings_version')?->getValue();

		return ['settings' => is_numeric($value) ? (int) $value : 0];
	}

	#[\Override]
	public function applyToDraft(DbObject $target, RevisionSnapshot $snapshot, RestoreScope $scope): void
	{
		if (!$scope->includesSettings()) {
			return;
		}
		$target->setProperty('settings_draft', $snapshot->settings);
		$target->setProperty('settings_version', $this->versions($target)['settings'] + 1);
	}

	#[\Override]
	public function publishChannels(DbObject $target, RestoreScope $scope): void
	{
		if (!$scope->includesSettings()) {
			return;
		}
		$draft = self::arrayProperty($target, 'settings_draft');
		if (null === $draft) {
			return;
		}
		$target->setProperty('settings', $draft);
		$target->getProperties()->remove('settings_draft');
		$target->setProperty('settings_version', $this->versions($target)['settings'] + 1);
	}

	private function handler(): ?EditorSettingsHandlerInterface
	{
		foreach ($this->handlers as $handler) {
			if ($handler->supportsTarget(self::TYPE)) {
				return $handler;
			}
		}

		return null;
	}

	/** @return array<string,mixed>|null */
	private static function arrayProperty(DbObject $target, string $name): ?array
	{
		$value = $target->getProperties()->get($name)?->getValue();

		return is_array($value) ? $value : null;
	}
}
