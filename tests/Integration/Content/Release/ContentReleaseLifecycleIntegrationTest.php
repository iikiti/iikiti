<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Content\Release;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemDraftInput;
use iikiti\CMS\Content\Release\ContentReleaseManager;
use iikiti\CMS\Content\Release\Preview\ReleasePreviewLinkManager;
use iikiti\CMS\Content\Release\ScheduledReleaseProcessor;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Content\ContentReleaseExecutionRepository;
use iikiti\CMS\Tests\Support\TestPartitionManager;
use iikiti\Extension\EcommercePromotions\Entity\Promotion;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ContentReleaseLifecycleIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private ContentReleaseManager $manager;
	private ReleasePreviewLinkManager $previewLinks;
	private ScheduledReleaseProcessor $scheduler;
	private ContentReleaseExecutionRepository $executions;

	/** @var list<int> */
	private array $cleanupObjectIds = [];
	/** @var list<int> */
	private array $cleanupSiteIds = [];
	/** @var list<int> */
	private array $cleanupRedirectIds = [];
	/** @var list<int> */
	private array $cleanupPromotionIds = [];

	protected function setUp(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		$em = $container->get(EntityManagerInterface::class);
		assert($em instanceof EntityManagerInterface);
		$this->em = $em;
		$manager = $container->get(ContentReleaseManager::class);
		assert($manager instanceof ContentReleaseManager);
		$this->manager = $manager;
		$previewLinks = $container->get(ReleasePreviewLinkManager::class);
		assert($previewLinks instanceof ReleasePreviewLinkManager);
		$this->previewLinks = $previewLinks;
		$scheduler = $container->get(ScheduledReleaseProcessor::class);
		assert($scheduler instanceof ScheduledReleaseProcessor);
		$this->scheduler = $scheduler;
		$executions = $container->get(ContentReleaseExecutionRepository::class);
		assert($executions instanceof ContentReleaseExecutionRepository);
		$this->executions = $executions;
	}

	protected function tearDown(): void
	{
		if ($this->em->isOpen()) {
			foreach ($this->cleanupRedirectIds as $rid) {
				$r = $this->em->find(RedirectRule::class, $rid);
				if (null !== $r) {
					$this->em->remove($r);
				}
			}
			foreach ($this->cleanupPromotionIds as $pid) {
				$p = $this->em->find(Promotion::class, $pid);
				if (null !== $p) {
					$this->em->remove($p);
				}
			}
			foreach (array_reverse($this->cleanupObjectIds) as $oid) {
				$o = $this->em->find(\iikiti\CMS\Entity\DbObject::class, $oid);
				if (null !== $o) {
					$this->em->remove($o);
				}
			}
			$this->em->flush();
			if ([] !== $this->cleanupSiteIds) {
				$conn = $this->em->getConnection();
				TestPartitionManager::dropSitePartitions($conn, new DatabaseTableNameResolver($conn, 'iikiti_iikiti'), $this->cleanupSiteIds);
			}
		}
		parent::tearDown();
	}

	public function testEndToEndReleaseLifecycleSoDExclusiveMembershipAtomicPublishAndRollback(): void
	{
		$suffix = bin2hex(random_bytes(4));
		$site = $this->createTestSite($suffix);
		$author = $this->createTestUser('rel_author_'.$suffix, ['ROLE_ADMIN']);
		$approver = $this->createTestUser('rel_approver_'.$suffix, ['ROLE_ADMIN']);

		// Create a disabled RedirectRule and disabled Promotion to be enabled atomically by the release.
		$redirect = new RedirectRule((int) $site->getId(), RedirectRule::MATCH_EXACT, '/old-'.$suffix, '/new-'.$suffix, 301);
		$redirect->setEnabled(false);
		$this->em->persist($redirect);

		$promo = new Promotion((int) $site->getId(), 'Launch Promo '.$suffix, 10, false);
		$promo->setEnabled(false);
		$this->em->persist($promo);
		$this->em->flush();

		$this->cleanupRedirectIds[] = (int) $redirect->getId();
		$this->cleanupPromotionIds[] = (int) $promo->getId();

		// 1. Create Release A and stage both items.
		$relA = $this->manager->createRelease($site, $author, 'Launch A '.$suffix, 'Integration test release');
		$relAId = (int) $relA['id'];
		$this->cleanupObjectIds[] = $relAId;

		$this->manager->addItem($relAId, $site, $author, new ReleaseItemDraftInput('redirect_rule', (int) $redirect->getId(), ContentReleaseItem::OP_ENABLE), 'redirect_rule');
		$this->manager->addItem($relAId, $site, $author, new ReleaseItemDraftInput('ecommerce_promotion', (int) $promo->getId(), ContentReleaseItem::OP_ENABLE), 'ecommerce_promotion');

		// 2. Exclusive membership: Release B cannot stage the same RedirectRule while Release A is active.
		$relB = $this->manager->createRelease($site, $author, 'Launch B '.$suffix);
		$relBId = (int) $relB['id'];
		$this->cleanupObjectIds[] = $relBId;

		try {
			$this->manager->addItem($relBId, $site, $author, new ReleaseItemDraftInput('redirect_rule', (int) $redirect->getId(), ContentReleaseItem::OP_ENABLE), 'redirect_rule');
			self::fail('Expected ConflictHttpException for exclusive active-release membership.');
		} catch (ConflictHttpException $e) {
			self::assertNotEmpty($e->getMessage());
		}

		// 3. Submit for review & verify Separation of Duties blocks self-approval.
		$this->manager->applyTransition($relAId, $site, $author, 'submit_for_review');
		try {
			$this->manager->applyTransition($relAId, $site, $author, 'approve');
			self::fail('Expected AccessDeniedHttpException on self-approval.');
		} catch (AccessDeniedHttpException $e) {
			self::assertNotEmpty($e->getMessage());
		}

		// 4. Different approver approves & creates a shareable preview link.
		$this->manager->applyTransition($relAId, $site, $approver, 'approve');
		$link = $this->previewLinks->createLink($relAId, $site, $approver, 'QA Preview', 3600, 5, '/');
		self::assertStringContainsString('/_release-preview/', (string) $link['url']);
		$this->previewLinks->revokeLink((string) $link['tokenId'], $site, $approver);

		// 5. Atomic publish: both RedirectRule and Promotion become enabled.
		$published = $this->manager->applyTransition($relAId, $site, $approver, 'publish_now');
		self::assertSame(ContentRelease::STATUS_PUBLISHED, $published['status']);
		self::assertTrue($published['rollbackAvailable']);

		$this->em->refresh($redirect);
		$this->em->refresh($promo);
		self::assertTrue($redirect->isEnabled());
		self::assertTrue($promo->isEnabled());

		// 6. Grouped rollback: both RedirectRule and Promotion revert to disabled.
		$rolledBack = $this->manager->rollbackRelease($relAId, $site, $approver, false, 'Verify grouped rollback');
		self::assertSame(ContentRelease::STATUS_ROLLED_BACK, $rolledBack['release']['status']);

		$this->em->refresh($redirect);
		$this->em->refresh($promo);
		self::assertFalse($redirect->isEnabled());
		self::assertFalse($promo->isEnabled());
	}

	public function testScheduledReleaseProcessorPublishesDueReleaseWithoutDuplicateExecutionRows(): void
	{
		$suffix = bin2hex(random_bytes(4));
		$site = $this->createTestSite($suffix);
		$author = $this->createTestUser('rel_sched_a_'.$suffix, ['ROLE_ADMIN']);
		$approver = $this->createTestUser('rel_sched_b_'.$suffix, ['ROLE_ADMIN']);

		$promo = new Promotion((int) $site->getId(), 'Scheduled Promo '.$suffix, 5, false);
		$promo->setEnabled(false);
		$this->em->persist($promo);
		$this->em->flush();
		$this->cleanupPromotionIds[] = (int) $promo->getId();

		$rel = $this->manager->createRelease($site, $author, 'Scheduled Release '.$suffix);
		$relId = (int) $rel['id'];
		$this->cleanupObjectIds[] = $relId;

		$this->manager->addItem($relId, $site, $author, new ReleaseItemDraftInput('ecommerce_promotion', (int) $promo->getId(), ContentReleaseItem::OP_ENABLE), 'ecommerce_promotion');
		$this->manager->applyTransition($relId, $site, $author, 'submit_for_review');
		$this->manager->applyTransition($relId, $site, $approver, 'approve');
		$this->manager->applyTransition($relId, $site, $approver, 'schedule', [
			'scheduledAt' => new \DateTimeImmutable('+10 minutes', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
		]);

		// Process as-of 15 minutes in the future.
		$result = $this->scheduler->processDue(new \DateTimeImmutable('+15 minutes', new \DateTimeZone('UTC')), 10);
		self::assertGreaterThanOrEqual(1, $result['published']);
		self::assertSame(0, $result['failed']);

		$this->em->refresh($promo);
		self::assertTrue($promo->isEnabled());

		// Lease row was cleaned up; only ReleasePublisher's single detailed execution row remains.
		$execs = $this->executions->findForRelease($relId);
		self::assertCount(1, $execs);
		self::assertSame('succeeded', $execs[0]->getStatus());
	}

	private function createTestSite(string $suffix): Site
	{
		$site = new Site();
		$site->setProperties(new ArrayCollection());
		$site->setCreatorId(0);
		$site->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$site->setProperty('domain', 'rel-'.$suffix.'.example.test');
		$site->setProperty('name', 'Release Test Site '.$suffix);
		$site->setProperty('configuration', [
			'plugins' => [
				'active' => ['iikiti-ecommerce-core', 'iikiti-ecommerce-catalog', 'iikiti-ecommerce-promotions'],
			],
		]);
		$this->em->persist($site);
		$this->em->flush();
		$siteId = (int) $site->getId();
		$this->cleanupObjectIds[] = $siteId;
		$this->cleanupSiteIds[] = $siteId;

		return $site;
	}

	/** @param list<string> $roles */
	private function createTestUser(string $username, array $roles): User
	{
		$user = new User();
		$user->setProperties(new ArrayCollection());
		$user->setSiteId(0);
		$user->setCreatorId(0);
		$user->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$user->setProperty('username', $username);
		$user->setProperty('email', $username.'@example.test');
		$user->setProperty('password', 'unused');
		$user->setProperty('roles', [0 => $roles]);
		$this->em->persist($user);
		$this->em->flush();
		$this->cleanupObjectIds[] = (int) $user->getId();

		return $user;
	}
}
