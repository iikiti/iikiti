<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Revision;

use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Content\Revision\CanonicalJson;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use PHPUnit\Framework\TestCase;

final class RevisionFoundationTest extends TestCase
{
	public function testCanonicalJsonIgnoresKeyOrderButKeepsListOrder(): void
	{
		$a = ['b' => 1, 'a' => ['y' => 1, 'x' => [3, 1, 2]]];
		$b = ['a' => ['x' => [3, 1, 2], 'y' => 1], 'b' => 1];

		self::assertSame(CanonicalJson::encode($a), CanonicalJson::encode($b));
		self::assertSame(CanonicalJson::hash($a), CanonicalJson::hash($b));
		self::assertNotSame(CanonicalJson::hash(['x' => [1, 2]]), CanonicalJson::hash(['x' => [2, 1]]));
	}

	public function testSnapshotHashDistinguishesBlocksSettingsAndNullBlocks(): void
	{
		$base = new RevisionSnapshot(['main' => [['type' => 'text']]], ['title' => 'A']);

		self::assertSame($base->hash(), RevisionSnapshot::fromArray($base->toArray())->hash());
		self::assertNotSame($base->hash(), (new RevisionSnapshot(['main' => [['type' => 'text']]], ['title' => 'B']))->hash());
		self::assertNotSame($base->hash(), (new RevisionSnapshot(null, ['title' => 'A']))->hash());
		self::assertNull(RevisionSnapshot::fromArray(['settings' => ['a' => 1]])->blocks);
	}

	public function testBlockContentKeysMapTemplatesAndObjects(): void
	{
		$template = BlockContentKeys::forContext('template');
		self::assertSame(['blocks_draft', 'blocks', 'draft_version'], [$template->draftKey, $template->publishedKey, $template->versionKey]);

		foreach (['object', 'anything'] as $type) {
			$keys = BlockContentKeys::forContext($type);
			self::assertSame(['dynamic_blocks_draft', 'dynamic_blocks', 'dynamic_version'], [$keys->draftKey, $keys->publishedKey, $keys->versionKey]);
		}
	}

	public function testRestoreScopeChannels(): void
	{
		self::assertTrue(RestoreScope::Both->includesBlocks() && RestoreScope::Both->includesSettings());
		self::assertTrue(RestoreScope::Blocks->includesBlocks() && !RestoreScope::Blocks->includesSettings());
		self::assertTrue(!RestoreScope::Settings->includesBlocks() && RestoreScope::Settings->includesSettings());
		/** @phpstan-ignore staticMethod.alreadyNarrowedType */
		self::assertSame(RestoreScope::Settings, RestoreScope::from('settings'));
	}

	public function testTemplateAccessAcceptsTemplateOrPageButObjectsNeedPage(): void
	{
		$user = self::createStub(User::class);
		$target = self::createStub(Page::class);
		$checker = self::createStub(PermissionChecker::class);
		$checker->method('canAccess')->willReturnCallback(
			static fn (User $u, string $type, string $action): bool => 'Page' === $type && 'write' === $action,
		);
		$roleHierarchy = self::createStub(\Symfony\Component\Security\Core\Role\RoleHierarchyInterface::class);
		$roleHierarchy->method('getReachableRoleNames')->willReturn(['ROLE_SUPER_ADMIN']);
		$siteAccess = new SiteAccessPolicy(self::createStub(\iikiti\CMS\Repository\Object\SiteRepository::class), $roleHierarchy);
		$policy = new ContentAccessPolicy($checker, $siteAccess);

		self::assertTrue($policy->canAccessContext($user, 'template', 'write'));
		self::assertTrue($policy->canAccessContext($user, 'object', 'write'));
		self::assertFalse($policy->canAccessContext($user, 'object', 'publish'));
		self::assertTrue($policy->canAccessTarget($user, 'template', 'write', $target));
		self::assertFalse($policy->canAccessTarget($user, 'template', 'publish', $target));
	}
}
