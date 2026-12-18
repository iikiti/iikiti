<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\EditorialComments;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Enum\EnumCase;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\EditorialComments\Security\EditorialCommentAccessPolicy;
use iikiti\Extension\EditorialComments\Service\MentionParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class MentionParserTest extends TestCase
{
	public function testExtractsUniqueNormalizedUsernamesWithCap(): void
	{
		$parser = new MentionParser(
			self::createStub(UserRepository::class),
			$this->policy(),
		);

		$usernames = $parser->extractUsernames('Hey @Alice, cc @bob.smith and @alice! Email foo@example.com should be ignored.');
		self::assertSame(['alice', 'bob.smith'], $usernames);

		$many = implode(' ', array_map(static fn (int $i): string => '@user'.$i, range(1, 30)));
		self::assertCount(MentionParser::MAX_MENTIONS_PER_COMMENT, $parser->extractUsernames($many));
	}

	public function testResolveSiteUsersFiltersCrossSiteInactiveAndNonEditorialUsers(): void
	{
		$site = new Site();
		new \ReflectionProperty($site, 'id')->setValue($site, 5);

		$editor = $this->stubUser(11, 'alice', true, [5], ['ROLE_EDITOR']);
		$otherSite = $this->stubUser(12, 'mallory', true, [99], ['ROLE_EDITOR']);
		$inactive = $this->stubUser(13, 'former', false, [5], ['ROLE_EDITOR']);
		$member = $this->stubUser(14, 'reader', true, [5], ['ROLE_MEMBER']);

		$repo = self::createStub(UserRepository::class);
		$repo->method('findAll')->willReturn([$editor, $otherSite, $inactive, $member]);

		$parser = new MentionParser($repo, $this->policy());
		$resolved = $parser->resolveSiteUsers('Check @alice @mallory @former @reader @ghost', $site);

		self::assertCount(1, $resolved);
		self::assertSame(11, $resolved[0]->getId());
	}

	/**
	 * @param list<int>    $siteIds
	 * @param list<string> $roles
	 */
	private function stubUser(int $id, string $username, bool $active, array $siteIds, array $roles): User
	{
		$user = self::createStub(User::class);
		$user->method('getId')->willReturn($id);
		$user->method('getUsername')->willReturn($username);
		$user->method('isActive')->willReturn($active);
		$user->method('getRoles')->willReturn($roles);
		$user->method('getRegistrationRoles')->willReturnCallback(
			static function (int|string|null $siteId) use ($siteIds, $roles): array {
				if (!in_array((int) $siteId, $siteIds, true)) {
					return [];
				}
				$map = [];
				foreach ($roles as $role) {
					$map[$role] = new EnumCase($role, $role);
				}

				return $map;
			},
		);
		$user->method('registeredToSite')->willReturnCallback(
			static fn (int|string|null $siteId): bool => in_array((int) $siteId, $siteIds, true),
		);

		return $user;
	}

	private function policy(): EditorialCommentAccessPolicy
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
			self::createStub(EntityManagerInterface::class),
			self::createStub(PermissionChecker::class),
			new SiteAccessPolicy(self::createStub(SiteRepository::class), new RoleHierarchy(['ROLE_EDITOR' => ['ROLE_AUTHOR']])),
			new PluginActivationChecker($registry, self::createStub(SiteRegistry::class), self::createStub(ApplicationRegistry::class)),
		);
	}
}
