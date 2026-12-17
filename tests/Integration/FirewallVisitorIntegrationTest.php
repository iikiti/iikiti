<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Api\SortParamParser;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\FirewallVisitor;
use iikiti\CMS\Privacy\Contributor\FirewallVisitorDataSubjectContributor;
use iikiti\CMS\Repository\FirewallVisitorRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FirewallVisitorIntegrationTest extends KernelTestCase
{
	private EntityManagerInterface $em;
	private FirewallVisitorRepository $repo;
	private string $table;

	protected function setUp(): void
	{
		self::bootKernel();
		$this->em = self::getContainer()->get(EntityManagerInterface::class);
		$this->repo = self::getContainer()->get(FirewallVisitorRepository::class);
		$this->table = self::getContainer()->get(DatabaseTableNameResolver::class)->resolve('firewall_visitors');
		$this->em->getConnection()->executeStatement(sprintf("DELETE FROM %s WHERE ip_address LIKE '93.184.216.%%'", $this->table));
	}

	protected function tearDown(): void
	{
		$this->em->getConnection()->executeStatement(sprintf("DELETE FROM %s WHERE ip_address LIKE '93.184.216.%%'", $this->table));
		parent::tearDown();
	}

	public function testRecordVisitUpsertHostnameUpdatePaginationAndRetention(): void
	{
		$older = new \DateTimeImmutable('-45 days', new \DateTimeZone('UTC'));
		$recent = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$this->repo->recordVisit(0, '93.184.216.34', ['93.184.216.34', '10.0.0.1'], 'GET', '/home', 'allow', 1, FirewallVisitor::STATUS_PENDING, $recent);
		$this->repo->recordVisit(0, '93.184.216.34', null, 'POST', '/contact', 'allow', 2, FirewallVisitor::STATUS_PENDING, $recent);
		$this->repo->recordVisit(0, '93.184.216.35', null, 'GET', '/old', 'deny', 1, FirewallVisitor::STATUS_UNRESOLVED, $older);

		$updated = $this->repo->updateHostnameResolution('93.184.216.34', 'example.org', true, FirewallVisitor::STATUS_RESOLVED, $recent);
		self::assertSame(1, $updated);

		$sorts = SortParamParser::parse(
			'hitCount:desc,ipAddress:asc',
			['hitCount' => 'v.hitCount', 'ipAddress' => 'v.ipAddress', 'id' => 'v.id'],
			[['field' => 'id', 'column' => 'v.id', 'direction' => 'ASC']],
			['field' => 'id', 'column' => 'v.id', 'direction' => 'ASC'],
		);

		$page = $this->repo->findPaginated(0, 1, 10, $sorts, '93.184.216.');
		self::assertSame(2, $page['total']);
		self::assertSame('93.184.216.34', $page['items'][0]->getIpAddress());
		self::assertSame(3, $page['items'][0]->getHitCount());
		self::assertSame('example.org', $page['items'][0]->getHostname());
		self::assertTrue($page['items'][0]->isHostnameVerified());

		/** @var FirewallVisitorDataSubjectContributor $contributor */
		$contributor = self::getContainer()->get(FirewallVisitorDataSubjectContributor::class);
		$pruneResult = $contributor->pruneExpiredData('firewall_visitors', new \DateTimeImmutable('-30 days', new \DateTimeZone('UTC')), null, false);
		self::assertGreaterThanOrEqual(1, $pruneResult->deletedCount);

		$afterPrune = $this->repo->findPaginated(0, 1, 10, $sorts, '93.184.216.');
		self::assertSame(1, $afterPrune['total']);

		// Wildcard characters in search must be escaped literally.
		$wildcardSearch = $this->repo->findPaginated(0, 1, 10, $sorts, '%_%');
		self::assertSame(0, $wildcardSearch['total']);
	}
}
