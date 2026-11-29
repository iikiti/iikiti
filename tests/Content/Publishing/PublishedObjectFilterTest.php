<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Publishing;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\Filter\PublishedObjectFilter;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use PHPUnit\Framework\TestCase;

final class PublishedObjectFilterTest extends TestCase
{
	public function testPublishedContentContextModesAndRunHelpers(): void
	{
		$context = new PublishedContentContext();
		self::assertSame(PublishedContentContext::MODE_UNFILTERED, $context->getMode());
		self::assertFalse($context->isLive());
		self::assertTrue($context->isUnfiltered());
		self::assertNull($context->getAsOf());
		self::assertSame('unfiltered', $context->cacheDiscriminator());

		$context->setLive();
		self::assertTrue($context->isLive());
		self::assertSame('live', $context->cacheDiscriminator());

		$context->setUnfiltered();
		$result = $context->runLiveOnly(static fn (): string => $context->getMode());
		self::assertSame(PublishedContentContext::MODE_LIVE, $result);
		self::assertSame(PublishedContentContext::MODE_UNFILTERED, $context->getMode());

		$future = new \DateTimeImmutable('2027-01-01T12:00:00Z');
		$asOfMode = $context->runAsOf($future, static fn (): string => $context->cacheDiscriminator());
		self::assertStringStartsWith('as_of:', $asOfMode);
		self::assertSame(PublishedContentContext::MODE_UNFILTERED, $context->getMode());
	}

	public function testFilterConstraintSkipsNonPublishableAndAppliesInLiveMode(): void
	{
		$em = $this->createStub(EntityManagerInterface::class);
		$connection = $this->createStub(\Doctrine\DBAL\Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$em->method('getConnection')->willReturn($connection);

		$filter = new PublishedObjectFilter($em);

		$siteMeta = new ClassMetadata(Site::class);
		self::assertSame('', $filter->addFilterConstraint($siteMeta, 's0'));

		$pageMeta = new ClassMetadata(Page::class);
		$pageMeta->rootEntityName = DbObject::class;
		$sql = $filter->addFilterConstraint($pageMeta, 'o0');
		self::assertSame('(o0.is_published IS NULL OR (o0.is_published = true AND (o0.unpublish_at IS NULL OR o0.unpublish_at > CURRENT_TIMESTAMP)))', $sql);
	}

	public function testFilterConstraintSupportsAsOfTimeTravelWindow(): void
	{
		$em = $this->createStub(EntityManagerInterface::class);
		$connection = $this->createStub(\Doctrine\DBAL\Connection::class);
		$connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
		$em->method('getConnection')->willReturn($connection);

		$filter = new PublishedObjectFilter($em);
		$filter->setParameter('published_at', '2026-12-01T00:00:00+00:00');

		$pageMeta = new ClassMetadata(Page::class);
		$pageMeta->rootEntityName = DbObject::class;
		$sql = $filter->addFilterConstraint($pageMeta, 'p0');
		self::assertStringContainsString('p0.publish_at <=', $sql);
		self::assertStringContainsString('p0.unpublish_at >', $sql);
	}
}
