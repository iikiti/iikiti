<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Plugin\DesignTokens;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Service\DesignTokenManager;
use iikiti\Extension\DesignTokens\Service\DesignTokenResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DesignTokensIntegrationTest extends KernelTestCase
{
	public function testSiteGroupMembershipChangeAndParentWcagEnforcement(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var DesignTokenManager $manager */
		$manager = $container->get(DesignTokenManager::class);
		/** @var DesignTokenResolver $resolver */
		$resolver = $container->get(DesignTokenResolver::class);

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$site = new Site();
		$site->setCreatedDate($now);
		$site->setCreatorId(0);
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, 'dt-test-'.bin2hex(random_bytes(4)).'.example.test');
		$em->persist($site);

		$group = new SiteGroup();
		$group->setCreatedDate($now);
		$group->setCreatorId(0);
		$group->setName('dt-group-'.bin2hex(random_bytes(4)))->setLabel('DT Test Group');
		$em->persist($group);
		$em->flush();

		$siteId = (int) $site->getId();
		$groupId = (int) $group->getId();

		try {
			// Assign site to group and create a WCAG-enforcing group token set.
			$group->setSiteIds([$siteId]);
			$em->flush();

			$manager->upsertScope(DesignTokenSet::SCOPE_SITE_GROUP, $groupId, [
				'name' => 'Strict Group',
				'enforceWcagAa' => true,
				'tokens' => [
					'semantic' => [
						'light' => ['accent' => '#0b44a8'],
					],
				],
			]);

			$resolved = $resolver->resolveForSite($site);
			self::assertSame('#0b44a8', $resolved->tokens['semantic']['light']['accent']);
			self::assertTrue($resolved->enforceWcagAa);

			// Child site attempting to publish failing contrast with enforceWcagAa=false must be blocked!
			$blocked = false;
			try {
				$manager->upsertScope(DesignTokenSet::SCOPE_SITE, $siteId, [
					'name' => 'Bad Site Override',
					'enforceWcagAa' => false,
					'tokens' => [
						'semantic' => [
							'light' => ['text' => '#eeeeee', 'bg' => '#ffffff'],
						],
					],
				]);
			} catch (\DomainException) {
				$blocked = true;
			}
			self::assertTrue($blocked, 'Parent SiteGroup enforceWcagAa=true must block failing child Site save.');
		} finally {
			$manager->deleteScope(DesignTokenSet::SCOPE_SITE, $siteId);
			$manager->deleteScope(DesignTokenSet::SCOPE_SITE_GROUP, $groupId);
			$em->remove($group);
			$em->remove($site);
			$em->flush();
		}
	}
}
