<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\BlockEditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\BlockEditorTargetProviderInterface;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\PopupsAndBannersBundle;

final readonly class PopupCampaignEditorTarget implements BlockEditorTargetProviderInterface
{
	public const string CONTEXT_TYPE = 'popup_campaign';

	public function __construct(
		private PluginActivationChecker $activationChecker,
		private EntityManagerInterface $entityManager,
	) {
	}

	public function contextType(): string
	{
		return self::CONTEXT_TYPE;
	}

	public function supports(string $contextType): bool
	{
		return self::CONTEXT_TYPE === $contextType;
	}

	public function contentKeys(): BlockContentKeys
	{
		return BlockContentKeys::custom('blocks_draft', 'blocks', 'draft_version');
	}

	public function load(EntityManagerInterface $em, int $id): ?DbObject
	{
		$repo = $em->getRepository(PopupCampaign::class);
		$object = $repo->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);

		return $object instanceof PopupCampaign ? $object : null;
	}

	public function canAccessContext(User $user, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site) {
			return false;
		}
		if (!$this->activationChecker->isActiveForSite(PopupsAndBannersBundle::PLUGIN_SLUG, $site)) {
			return false;
		}

		return $siteAccessPolicy->isGlobalAdmin($user) ||
			$siteAccessPolicy->hasSiteRole($user, $site, 'ROLE_SITE_MANAGER');
	}

	public function canAccessTarget(User $user, DbObject $target, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool
	{
		$siteId = (int) $target->getSiteId();
		if (0 === $siteId) {
			if (!$this->activationChecker->isActiveForApplication(PopupsAndBannersBundle::PLUGIN_SLUG)) {
				return false;
			}

			return $siteAccessPolicy->isGlobalAdmin($user);
		}

		$targetSite = $this->entityManager->find(Site::class, $siteId);
		if (!$targetSite instanceof Site || !$this->activationChecker->isActiveForSite(PopupsAndBannersBundle::PLUGIN_SLUG, $targetSite)) {
			return false;
		}

		if ($siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}

		return $siteAccessPolicy->hasSiteRole($user, $targetSite, 'ROLE_SITE_MANAGER');
	}

	public function allowedBlockTypes(): ?array
	{
		return null;
	}

	public function allowedRootTypes(): ?array
	{
		return null;
	}

	public function auditObjectType(): string
	{
		return 'PopupCampaign';
	}
}
