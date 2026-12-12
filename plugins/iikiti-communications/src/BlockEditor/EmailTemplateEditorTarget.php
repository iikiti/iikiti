<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\BlockEditor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\BlockEditorTargetProviderInterface;
use iikiti\Extension\Communications\BlockType\EmailBlockTypeProvider;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use iikiti\Extension\Communications\Mail\HubEmailSender;

final readonly class EmailTemplateEditorTarget implements BlockEditorTargetProviderInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private EntityManagerInterface $entityManager,
	) {
	}

	public function contextType(): string
	{
		return 'email_template';
	}

	public function supports(string $contextType): bool
	{
		return 'email_template' === $contextType;
	}

	public function contentKeys(): BlockContentKeys
	{
		return BlockContentKeys::custom('blocks_draft', 'blocks', 'draft_version');
	}

	public function load(EntityManagerInterface $em, int $id): ?DbObject
	{
		$repo = $em->getRepository(EmailTemplate::class);
		$object = $repo->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);

		return $object instanceof EmailTemplate ? $object : null;
	}

	public function canAccessContext(User $user, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool
	{
		return $siteAccessPolicy->isGlobalAdmin($user) ||
			in_array('ROLE_SITE_MANAGER', $user->getRoles(), true) ||
			in_array('ROLE_ADMIN', $user->getRoles(), true);
	}

	public function canAccessTarget(User $user, DbObject $target, PermissionChecker $pc, SiteAccessPolicy $siteAccessPolicy, string $action): bool
	{
		$siteId = (int) $target->getSiteId();
		if (0 === $siteId) {
			if (!$this->activationChecker->isActiveForApplication(HubEmailSender::PLUGIN_SLUG)) {
				return false;
			}

			return $siteAccessPolicy->isGlobalAdmin($user);
		}

		$targetSite = $this->entityManager->find(Site::class, $siteId);
		if (!$targetSite instanceof Site || !$this->activationChecker->isActiveForSite(HubEmailSender::PLUGIN_SLUG, $targetSite)) {
			return false;
		}

		if ($siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}

		return $siteAccessPolicy->hasSiteRole($user, $targetSite, 'ROLE_SITE_MANAGER');
	}

	public function allowedBlockTypes(): array
	{
		return EmailBlockTypeProvider::ALLOWED_EMAIL_BLOCKS;
	}

	public function allowedRootTypes(): array
	{
		return ['email_section'];
	}

	public function auditObjectType(): string
	{
		return 'EmailTemplate';
	}
}
