<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ContentHealth;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;
use iikiti\Extension\ContentHealth\Service\InternalLinkChecker;
use iikiti\Extension\ContentHealth\Service\InternalNotFoundMonitorService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class InternalNotFoundMonitorServiceTest extends TestCase
{
	public function testFailsClosedWhenCacheIsNullAndWhenCircuitBreakerIsOpenWithoutTouchingDb(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$tableNames = new DatabaseTableNameResolver(self::createStub(\Doctrine\DBAL\Connection::class));
		$sites = $this->createMock(SiteRepository::class);
		$sites->expects(self::never())->method('find');
		$settings = new ContentHealthSettings();
		$internalChecker = new InternalLinkChecker($em, $tableNames);
		$audit = self::createStub(AuditRecorder::class);

		// 1. Null cache fails closed without touching SiteRepository
		$noCacheService = new InternalNotFoundMonitorService($em, $tableNames, $sites, $settings, $internalChecker, $audit, null);
		self::assertFalse($noCacheService->recordIfValid(1, '/missing', '/valid', 'iphash'));

		// 2. Open circuit breaker fails closed without touching SiteRepository
		$cache = new ArrayAdapter();
		$cbItem = $cache->getItem('ch_404_cb_1');
		$cbItem->set(true)->expiresAfter(300);
		$cache->save($cbItem);

		$cbService = new InternalNotFoundMonitorService($em, $tableNames, $sites, $settings, $internalChecker, $audit, $cache);
		self::assertFalse($cbService->recordIfValid(1, '/missing', '/valid', 'iphash'));
	}
}
