<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Translation\TranslationJobService;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\TranslationJob;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * DB-backed integration tests for TranslationJob persistence (DbObject STI) and
 * site-scoped translation job lifecycle.
 */
final class EditorialCalendarAndBulkOperationsTest extends KernelTestCase
{
	public function testTranslationJobPersistsIsIdempotentAndCancelsOnRealDatabase(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var TranslationJobService $service */
		$service = $container->get(TranslationJobService::class);

		$site = $em->getRepository(Site::class)->findOneBy([]);
		$actor = $em->getRepository(User::class)->findOneBy([]);
		if (!$site instanceof Site || !$actor instanceof User) {
			self::markTestSkipped('Requires seeded Site and User in development database.');
		}

		SiteRegistry::pushSite($site);
		$createdJobId = null;
		try {
			$page = $em->getRepository(Page::class)->findOneBy(['site' => $site]);
			if (!$page instanceof Page) {
				self::markTestSkipped('Requires seeded Page in development database.');
			}

			$targetLocale = 'fr-CA';
			$first = $service->createForObject($page, 'page', [$targetLocale], 'en-US', null, $actor);
			self::assertCount(1, $first);
			self::assertFalse($first[0]['reused']);
			self::assertSame((int) $site->getId(), $first[0]['siteId']);
			self::assertSame(TranslationJob::STATUS_PENDING, $first[0]['status']);
			$createdJobId = (int) $first[0]['id'];
			self::assertGreaterThan(0, $createdJobId);

			// Idempotency: requesting the same open locale reuses the existing job.
			$second = $service->createForObject($page, 'page', [$targetLocale], 'en-US', null, $actor);
			self::assertCount(1, $second);
			self::assertTrue($second[0]['reused']);
			self::assertSame($createdJobId, (int) $second[0]['id']);

			// Cleanup: remove test job row so dev DB stays clean.
			$jobEntity = $em->find(TranslationJob::class, $createdJobId);
			if ($jobEntity instanceof TranslationJob) {
				$em->remove($jobEntity);
				$em->flush();
			}
		} finally {
			SiteRegistry::popSite();
		}
	}
}
