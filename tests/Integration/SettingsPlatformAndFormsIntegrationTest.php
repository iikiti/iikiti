<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Service\FormRevisionService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SettingsPlatformAndFormsIntegrationTest extends KernelTestCase
{
	public function testSettingsPlatformConcurrencyRevisionsAndImmutabilityTrigger(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var Connection $conn */
		$conn = $container->get(Connection::class);
		/** @var DatabaseTableNameResolver $tables */
		$tables = $container->get(DatabaseTableNameResolver::class);
		/** @var SettingsManager $manager */
		$manager = $container->get(SettingsManager::class);

		$site = $em->getRepository(Site::class)->findOneBy([]);
		if (!$site instanceof Site || null === $site->getId()) {
			self::markTestSkipped('No Site row available in test database.');
		}
		$siteId = (int) $site->getId();
		$ns = 'core.site.delivery';

		$initial = $manager->read(SettingsScope::Site, $siteId, $ns);
		self::assertNotNull($initial);
		$etag = (string) $initial['etag'];

		// Missing If-Match -> 428 Precondition Required
		$missing = $manager->save(SettingsScope::Site, $siteId, $ns, ['anonymousAccess' => true], null, ifMatch: null);
		self::assertFalse($missing['ok']);
		self::assertSame(428, $missing['status']);

		// Valid If-Match -> 200 OK & bumps version
		$saved = $manager->save(SettingsScope::Site, $siteId, $ns, ['anonymousAccess' => true], null, ifMatch: $etag);
		self::assertTrue($saved['ok']);
		self::assertSame(200, $saved['status']);
		self::assertGreaterThan((int) $initial['version'], (int) $saved['body']['version']);

		// Stale If-Match -> 409 Conflict
		$stale = $manager->save(SettingsScope::Site, $siteId, $ns, ['anonymousAccess' => false], null, ifMatch: $etag);
		self::assertFalse($stale['ok']);
		self::assertSame(409, $stale['status']);

		// PostgreSQL immutability trigger blocks direct UPDATE on settings_revisions
		$revTable = $tables->resolve('settings_revisions');
		$revId = $conn->fetchOne(
			sprintf('SELECT id FROM %s WHERE scope = :s AND target_id = :t AND namespace = :n ORDER BY revision_number DESC LIMIT 1', $revTable),
			['s' => 'site', 't' => $siteId, 'n' => $ns],
		);
		self::assertNotFalse($revId);

		$blockedUpdate = false;
		try {
			$conn->executeStatement(sprintf("UPDATE %s SET change_note = 'tampered' WHERE id = :id", $revTable), ['id' => $revId]);
		} catch (DriverException) {
			$blockedUpdate = true;
		}
		self::assertTrue($blockedUpdate, 'PostgreSQL trigger must reject UPDATE on settings_revisions.');
	}

	public function testFormRevisionsImmutabilityTriggerAndCascadeDelete(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var Connection $conn */
		$conn = $container->get(Connection::class);
		/** @var DatabaseTableNameResolver $tables */
		$tables = $container->get(DatabaseTableNameResolver::class);
		/** @var FormRevisionService $revService */
		$revService = $container->get(FormRevisionService::class);

		$site = $em->getRepository(Site::class)->findOneBy([]);
		if (!$site instanceof Site || null === $site->getId()) {
			self::markTestSkipped('No Site row available in test database.');
		}
		$siteId = (int) $site->getId();
		$slug = 'rev-trigger-test-'.bin2hex(random_bytes(4));

		$form = new FormDefinition($siteId, $slug, 'Trigger Test Form');
		$em->persist($form);
		$em->flush();

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$rev = $revService->record($form, 'create', null, $now, force: true);
		$em->flush();
		self::assertNotNull($rev);

		$revTable = $tables->resolve('form_revisions');
		$blockedDelete = false;
		try {
			$conn->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $revTable), ['id' => $rev->getId()]);
		} catch (DriverException) {
			$blockedDelete = true;
		}
		self::assertTrue($blockedDelete, 'PostgreSQL trigger must block direct DELETE of non-autosave form_revisions.');

		// Deleting the parent FormDefinition cascades cleanly through the trigger
		$em->remove($form);
		$em->flush();

		$remaining = (int) $conn->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE id = :id', $revTable), ['id' => $rev->getId()]);
		self::assertSame(0, $remaining);
	}
}
