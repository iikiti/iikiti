<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\UnknownDbObject;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\BlockEditorTargetRegistry;
use iikiti\CMS\Web\BlockEditor\Render\BlockTreeValidatorInterface;
use iikiti\CMS\Web\BlockEditor\Render\ContextAwareBlockTreeValidatorInterface;
use iikiti\CMS\Web\BlockEditor\Render\RenderedFragmentCache;
use iikiti\CMS\Web\BlockEditor\Render\RootContainerRule;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Default workflow: autosave writes a draft + bumps a draft version; publish
 * copies draft -> published and bumps it. Uses the object's JSON properties
 * (`blocks`/`blocks_draft` for templates; `dynamic_blocks`/`dynamic_blocks_draft`
 * for objects).
 */
#[AutoconfigureTag('iikiti.cms.save_workflow')]
final class DraftPublishWorkflow implements LocaleAwareSaveWorkflowInterface
{
	/** @var list<BlockTreeValidatorInterface> */
	private readonly array $treeValidators;

	/** @var list<ContextAwareBlockTreeValidatorInterface> */
	private readonly array $contextValidators;

	/**
	 * @param iterable<BlockTreeValidatorInterface>             $treeValidators
	 * @param iterable<ContextAwareBlockTreeValidatorInterface> $contextValidators
	 */
	public function __construct(
		private readonly EntityManagerInterface $em,
		#[AutowireIterator('iikiti.cms.block_tree_validator')]
		iterable $treeValidators = [],
		#[AutowireIterator('iikiti.cms.context_block_tree_validator')]
		iterable $contextValidators = [],
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
		private readonly ?RenderedFragmentCache $renderedFragmentCache = null,
		private readonly ?BlockTreeSanitizer $treeSanitizer = null,
		private readonly ?BlockEditorTargetRegistry $targetRegistry = null,
	) {
		$validators = [];
		foreach ($treeValidators as $validator) {
			$validators[] = $validator;
		}
		$this->treeValidators = $validators;

		$ctxValidators = [];
		foreach ($contextValidators as $validator) {
			$ctxValidators[] = $validator;
		}
		$this->contextValidators = $ctxValidators;
	}

	public function getName(): string
	{
		return 'draft';
	}

	#[\Override]
	public function save(string $contextType, int $contextId, array $tree, ?string $ifMatchVersion, User $user): array
	{
		return $this->saveForLocale($contextType, $contextId, $tree, $ifMatchVersion, $user, null);
	}

	/**
	 * @param array<string, list<array<string, mixed>>> $tree
	 *
	 * @return array{ok:bool, version:int, conflict:bool}|array{ok:false, status?:int, conflict:false, error:string, violations:non-empty-list<array{region:string, index:int, type:string}>}
	 */
	public function saveForLocale(
		string $contextType,
		int $contextId,
		array $tree,
		?string $ifMatchVersion,
		User $user,
		?string $contentLocale = null,
	): array {
		$targetProvider = $this->targetRegistry?->get($contextType);
		$allowedRoots = $targetProvider?->allowedRootTypes();
		if (null !== $allowedRoots) {
			$rootViolations = [];
			foreach ($tree as $regionId => $nodes) {
				foreach ($nodes as $index => $node) {
					$type = (string) ($node['type'] ?? '');
					if (!in_array($type, $allowedRoots, true)) {
						$rootViolations[] = ['region' => $regionId, 'index' => $index, 'type' => $type];
					}
				}
			}
			if ([] !== $rootViolations) {
				return [
					'ok' => false,
					'status' => 422,
					'conflict' => false,
					'error' => sprintf('Only [%s] blocks may be placed at the root of a region.', implode(', ', $allowedRoots)),
					'violations' => $rootViolations,
				];
			}
		} else {
			$violations = RootContainerRule::violations($tree);
			if ([] !== $violations) {
				return [
					'ok' => false,
					'conflict' => false,
					'error' => 'Only container blocks may be placed at the root of a region.',
					'violations' => $violations,
				];
			}
		}

		foreach ($this->treeValidators as $validator) {
			$violation = $validator->validate($tree);
			if (null !== $violation) {
				return [
					'ok' => false,
					'status' => 422,
					'conflict' => false,
					'error' => $violation->message,
					'violations' => [$violation->toArray()],
				];
			}
		}

		if (null !== $contentLocale && '' !== $contentLocale) {
			try {
				$parsedLocale = LocaleTag::tryFromString($contentLocale);
			} catch (\InvalidArgumentException) {
				$parsedLocale = null;
			}
			if (null === $parsedLocale) {
				return ['ok' => false, 'version' => 0, 'conflict' => false, 'error' => sprintf('Invalid content locale "%s".', $contentLocale)];
			}
			$contentLocale = $parsedLocale->getTag();
		}

		$object = $this->load($this->em, $contextType, $contextId);
		if (!$object instanceof DbObject) {
			return ['ok' => false, 'version' => 0, 'conflict' => false];
		}

		$objectSiteId = (int) $object->getSiteId();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if ($objectSiteId > 0 && $currentSiteId > 0 && $objectSiteId !== $currentSiteId && (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user))) {
			return ['ok' => false, 'version' => 0, 'conflict' => false, 'error' => 'Cross-site modification is forbidden.'];
		}
		if (0 === $objectSiteId) {
			if (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
				return ['ok' => false, 'version' => 0, 'conflict' => false, 'error' => 'Global objects can only be modified by a global administrator.'];
			}
		}

		if (null !== $contentLocale && '' !== $contentLocale && !$object instanceof Page) {
			return ['ok' => false, 'version' => 0, 'conflict' => false, 'error' => 'Localized block editing is only supported on Page objects.'];
		}

		foreach ($this->contextValidators as $validator) {
			$violation = $validator->validateForContext($tree, $contextType, $contextId, $objectSiteId);
			if (null !== $violation) {
				return [
					'ok' => false,
					'status' => 422,
					'conflict' => false,
					'error' => $violation->message,
					'violations' => [$violation->toArray()],
				];
			}
		}

		$version = $this->currentVersion($object, $contextType);
		if (null !== $ifMatchVersion && (string) $version !== $ifMatchVersion) {
			return ['ok' => false, 'version' => $version, 'conflict' => true];
		}

		if (null !== $this->treeSanitizer) {
			$tree = $this->treeSanitizer->sanitizeTree($tree);
		}

		[$draftKey, $publishedKey] = $this->propertyKeys($contextType);
		if (null !== $contentLocale && '' !== $contentLocale) {
			$localesMap = $object->getProperties()->get('dynamic_blocks_draft_locales')?->getValue();
			$localesMap = is_array($localesMap) ? $localesMap : [];
			$localesMap[$contentLocale] = $tree;
			$object->setProperty('dynamic_blocks_draft_locales', $localesMap);
		} else {
			$object->setProperty($draftKey, $tree);
		}
		$newVersion = $version + 1;
		$object->setProperty($this->versionKey($contextType), $newVersion);
		$this->em->persist($object);
		$this->em->flush();

		return ['ok' => true, 'version' => $newVersion, 'conflict' => false];
	}

	#[\Override]
	public function publish(string $contextType, int $contextId, User $user): array
	{
		return $this->publishForLocale($contextType, $contextId, $user, null);
	}

	/**
	 * @return array{ok:bool, version?:int}
	 */
	public function publishForLocale(string $contextType, int $contextId, User $user, ?string $contentLocale = null): array
	{
		if (null !== $contentLocale && '' !== $contentLocale) {
			try {
				$parsedLocale = LocaleTag::tryFromString($contentLocale);
			} catch (\InvalidArgumentException) {
				$parsedLocale = null;
			}
			if (null === $parsedLocale) {
				return ['ok' => false, 'error' => sprintf('Invalid content locale "%s".', $contentLocale)];
			}
			$contentLocale = $parsedLocale->getTag();
		}

		$object = $this->load($this->em, $contextType, $contextId);
		if (!$object instanceof DbObject) {
			return ['ok' => false];
		}

		$objectSiteId = (int) $object->getSiteId();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if ($objectSiteId > 0 && $currentSiteId > 0 && $objectSiteId !== $currentSiteId && (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user))) {
			return ['ok' => false, 'error' => 'Cross-site publication is forbidden.'];
		}
		if (0 === $objectSiteId) {
			if (null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
				return ['ok' => false, 'error' => 'Global objects can only be published by a global administrator.'];
			}
		}

		if (null !== $contentLocale && '' !== $contentLocale && !$object instanceof Page) {
			return ['ok' => false, 'error' => 'Localized block publishing is only supported on Page objects.'];
		}

		[$draftKey, $publishedKey] = $this->propertyKeys($contextType);
		if (null !== $contentLocale && '' !== $contentLocale) {
			$draftLocales = $object->getProperties()->get('dynamic_blocks_draft_locales')?->getValue();
			$liveLocales = $object->getProperties()->get('dynamic_blocks_locales')?->getValue();
			$liveLocales = is_array($liveLocales) ? $liveLocales : [];
			if (is_array($draftLocales) && is_array($draftLocales[$contentLocale] ?? null)) {
				$liveLocales[$contentLocale] = $draftLocales[$contentLocale];
				$object->setProperty('dynamic_blocks_locales', $liveLocales);
			}
		} else {
			$draft = $object->getProperties()->get($draftKey)?->getValue();
			$object->setProperty($publishedKey, is_array($draft) ? $draft : ($object->getProperties()->get($publishedKey)?->getValue() ?? []));
		}
		$version = $this->currentVersion($object, $contextType) + 1;
		$object->setProperty($this->versionKey($contextType), $version);
		$this->em->persist($object);
		$this->em->flush();

		if ($object instanceof ReusableBlock && null !== $object->getId()) {
			$objectId = $object->getId();
			$this->renderedFragmentCache?->invalidateTags([new CacheTag('')->object($objectId), CacheTag::legacyReusableBlock($objectId)]);
		}

		return ['ok' => true, 'version' => $version];
	}

	private function load(EntityManagerInterface $em, string $contextType, int $contextId): ?DbObject
	{
		$provider = $this->targetRegistry?->get($contextType);
		if (null !== $provider) {
			return $provider->load($em, $contextId);
		}

		$class = match ($contextType) {
			'template' => Template::class,
			'reusable_block' => ReusableBlock::class,
			'object' => DbObject::class,
			default => null,
		};
		if (null === $class) {
			return null;
		}

		if ('object' === $contextType) {
			$object = $em->find($class, $contextId);
		} else {
			/** @var \iikiti\CMS\Repository\ObjectRepository<DbObject> $repo */
			$repo = $em->getRepository($class);
			$object = $repo->find($contextId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		}
		if (!$object instanceof DbObject || $object instanceof UnknownDbObject) {
			return null;
		}
		if ('object' === $contextType && !$object instanceof Page && !$object instanceof CustomContentEntry) {
			return null;
		}

		return $object;
	}

	private function currentVersion(DbObject $object, string $contextType): int
	{
		$value = $object->getProperties()->get($this->versionKey($contextType))?->getValue();

		return is_numeric($value) ? (int) $value : 0;
	}

	/**
	 * @return array{0:string,1:string} [draft, published] property keys
	 */
	private function propertyKeys(string $contextType): array
	{
		$keys = $this->targetRegistry?->get($contextType)?->contentKeys() ?? BlockContentKeys::forContext($contextType);

		return [$keys->draftKey, $keys->publishedKey];
	}

	private function versionKey(string $contextType): string
	{
		return ($this->targetRegistry?->get($contextType)?->contentKeys() ?? BlockContentKeys::forContext($contextType))->versionKey;
	}
}
