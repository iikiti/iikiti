<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Service\Configuration;
use iikiti\CMS\Service\LocalizedPropertyIndexUpdater;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\CMS\Value\LocalizedValue;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Verifies that incremental postFlush updates to `object_property_locale_index`
 * produce the exact same rows as a full `LocalizedPropertyIndexUpdater::rebuildAll()`.
 */
final class LocalizedPropertyIndexEquivalenceTest extends KernelTestCase
{
	use ContainerServiceTrait;

	private EntityManagerInterface $em;
	private Connection $connection;
	private DatabaseTableNameResolver $tables;

	protected function setUp(): void
	{
		self::bootKernel();
		$this->em = self::getService(EntityManagerInterface::class);
		$this->connection = $this->em->getConnection();
		$this->tables = self::getService(DatabaseTableNameResolver::class);
		$this->connection->beginTransaction();
	}

	protected function tearDown(): void
	{
		if ($this->connection->isTransactionActive()) {
			$this->connection->rollBack();
		}
		parent::tearDown();
	}

	public function testIncrementalUpdatesMatchFullRebuildAllAcrossSitesAppsAndLocales(): void
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$updater = self::getService(LocalizedPropertyIndexUpdater::class);

		// 1. Two applications with different default locales.
		$app1 = new Application();
		$app1->setSiteId(0);
		$app1->setCreatorId(0);
		$app1->setCreatedDate($now);
		$app1->setProperties(new ArrayCollection());
		$app1->setProperty('name', 'it-eq-app-1');
		$app1->setConfiguration(new Configuration(['locales' => ['default' => 'en-CA', 'content' => ['en-CA', 'fr-CA']]]));
		$this->em->persist($app1);

		$app2 = new Application();
		$app2->setSiteId(0);
		$app2->setCreatorId(0);
		$app2->setCreatedDate($now);
		$app2->setProperties(new ArrayCollection());
		$app2->setProperty('name', 'it-eq-app-2');
		$app2->setConfiguration(new Configuration(['locales' => ['default' => 'de-DE', 'content' => ['de-DE', 'en-US']]]));
		$this->em->persist($app2);
		$this->em->flush();

		// 2. Two sites linked to app1 and app2.
		$site1 = new Site();
		$site1->setSiteId(0);
		$site1->setCreatorId(0);
		$site1->setCreatedDate($now);
		$site1->setProperties(new ArrayCollection());
		$site1->setProperty('domain', 'eq-s1-'.bin2hex(random_bytes(3)).'.example.test');
		$site1->setProperty('application', $app1->getId());
		$this->em->persist($site1);

		$site2 = new Site();
		$site2->setSiteId(0);
		$site2->setCreatorId(0);
		$site2->setCreatedDate($now);
		$site2->setProperties(new ArrayCollection());
		$site2->setProperty('domain', 'eq-s2-'.bin2hex(random_bytes(3)).'.example.test');
		$site2->setProperty('application', $app2->getId());
		$this->em->persist($site2);
		$this->em->flush();

		// 3. Global page (site_id = 0) with localized value + site-local page with segmented value.
		$globalPage = new Page();
		$globalPage->setSiteId(0);
		$globalPage->setCreatorId(0);
		$globalPage->setCreatedDate($now);
		$globalPage->setProperties(new ArrayCollection());
		$globalPage->setProperty('title', LocalizedValue::fromTranslations(['en-CA' => 'Global EN', 'fr-CA' => 'Global FR', 'de-DE' => 'Global DE']));
		$this->em->persist($globalPage);

		$localPage = new Page();
		$localPage->setSite($site1);
		$localPage->setCreatorId(0);
		$localPage->setCreatedDate($now);
		$localPage->setProperties(new ArrayCollection());
		$localPage->setProperty('title', LocalizedValue::fromSegments([
			['text' => 'Hello ', 'locale' => 'en-CA'],
			['text' => 'Bonjour', 'locale' => 'fr-CA'],
		]));
		$this->em->persist($localPage);
		$this->em->flush();

		$trackedObjectIds = [(int) $globalPage->getId(), (int) $localPage->getId()];
		$incrementalAfterCreate = $this->snapshotProjections($trackedObjectIds);
		$updater->rebuildAll();
		$fullAfterCreate = $this->snapshotProjections($trackedObjectIds);
		self::assertSame($fullAfterCreate, $incrementalAfterCreate, 'Incremental projections after initial creation must match rebuildAll().');

		// 4. Change app1 locales -> incremental must match rebuildAll().
		$app1->setConfiguration(new Configuration(['locales' => ['default' => 'fr-CA', 'content' => ['fr-CA', 'en-CA']]]));
		$this->em->flush();

		$incrementalAfterAppLocale = $this->snapshotProjections($trackedObjectIds);
		$updater->rebuildAll();
		$fullAfterAppLocale = $this->snapshotProjections($trackedObjectIds);
		self::assertSame($fullAfterAppLocale, $incrementalAfterAppLocale, 'Incremental projections after Application locales change must match rebuildAll().');

		// 5. Re-link site2 from app2 to app1 -> incremental must match rebuildAll().
		$site2->setProperty('application', $app1->getId());
		$this->em->flush();

		$incrementalAfterLink = $this->snapshotProjections($trackedObjectIds);
		$updater->rebuildAll();
		$fullAfterLink = $this->snapshotProjections($trackedObjectIds);
		self::assertSame($fullAfterLink, $incrementalAfterLink, 'Incremental projections after Site->Application link change must match rebuildAll().');
	}

	/**
	 * @param list<int> $objectIds
	 *
	 * @return list<array<string,mixed>>
	 */
	private function snapshotProjections(array $objectIds): array
	{
		$idList = implode(',', array_map('intval', $objectIds));

		return $this->connection->fetchAllAssociative(sprintf(
			'SELECT object_property_id, object_id, object_site_id, site_id, object_type, property_name, query_locale, source_locale, value, is_searchable, is_sortable FROM %s WHERE object_id IN (%s) ORDER BY object_property_id, site_id, query_locale, source_locale',
			$this->tables->resolve('object_property_locale_index'),
			$idList,
		));
	}
}
