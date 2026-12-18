<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\EditorialComments;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Enum\EnumCase;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\EditorialComments\Entity\EditorialComment;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentThread;
use iikiti\Extension\EditorialComments\Security\EditorialCommentAccessPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class EditorialCommentAccessPolicyTest extends TestCase
{
	public function testRejectsContextTypeSpoofingOnPage(): void
	{
		$site = $this->site(1);
		$page = new Page();
		new \ReflectionProperty($page, 'id')->setValue($page, 42);
		$page->setSiteId(1);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('find')->willReturnCallback(static fn (string $class, mixed $id): ?object => DbObject::class === $class && 42 === $id ? $page : null);

		$policy = $this->policy($em);

		$this->expectException(NotFoundHttpException::class);
		$policy->resolveTargetForSite('reusable_block', 42, $site);
	}

	public function testRevokedSiteUserCannotMutateOwnComment(): void
	{
		$site = $this->site(1);
		$thread = new EditorialCommentThread(1, 'object', 42, 7);
		$comment = new EditorialComment($thread, 1, 7, 'Former Editor', 'Old note');

		$revoked = self::createStub(User::class);
		$revoked->method('getId')->willReturn(7);
		$revoked->method('isActive')->willReturn(true);
		$revoked->method('getRoles')->willReturn(['ROLE_USER']);
		$revoked->method('registeredToSite')->willReturn(false);

		$policy = $this->policy(self::createStub(EntityManagerInterface::class));

		self::assertFalse($policy->canMutateComment($revoked, $comment, $site));
	}

	public function testDeniesCrossSiteAndLowPrivilegeMentionableUserSearch(): void
	{
		$site = $this->site(1);

		$taskRepo = self::createStub(EntityRepository::class);
		$taskRepo->method('findBy')->willReturn([]);
		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturnCallback(static fn (string $class): EntityRepository => WorkflowTask::class === $class ? $taskRepo : self::createStub(EntityRepository::class));

		$member = self::createStub(User::class);
		$member->method('getId')->willReturn(9);
		$member->method('isActive')->willReturn(true);
		$member->method('getRoles')->willReturn(['ROLE_MEMBER']);
		$member->method('registeredToSite')->willReturn(true);
		$member->method('getRegistrationRoles')->willReturn(['ROLE_MEMBER' => new EnumCase('ROLE_MEMBER', 'ROLE_MEMBER')]);

		$policy = $this->policy($em);

		$this->expectException(AccessDeniedHttpException::class);
		$policy->assertCanSearchMentionableUsers($member, $site);
	}

	private function site(int $id): Site
	{
		$site = new Site();
		new \ReflectionProperty($site, 'id')->setValue($site, $id);

		return $site;
	}

	private function policy(EntityManagerInterface $em): EditorialCommentAccessPolicy
	{
		$registry = new PluginRegistry();
		$registry->add(PluginManifest::fromArray([
			'name' => 'Editorial Comments',
			'slug' => 'iikiti-editorial-comments',
			'namespace' => 'iikiti\\Extension\\EditorialComments',
			'bundle_class' => 'iikiti\\Extension\\EditorialComments\\EditorialCommentsBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'activation_mode' => 'default_on',
			'scope' => 'site',
			'primary_category' => 'content.collaboration',
		]));

		return new EditorialCommentAccessPolicy(
			$em,
			self::createStub(PermissionChecker::class),
			new SiteAccessPolicy(self::createStub(SiteRepository::class), new RoleHierarchy(['ROLE_EDITOR' => ['ROLE_AUTHOR']])),
			new PluginActivationChecker($registry, self::createStub(SiteRegistry::class), self::createStub(ApplicationRegistry::class)),
		);
	}
}
