<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Tests\Support\ContainerServiceTrait;
use iikiti\Extension\ConsentManagement\Entity\ConsentRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Verifies PluginBundle::prependExtension() auto-registers plugin Doctrine
 * mappings for standalone ConsentRecord entity.
 */
final class PluginDoctrineMappingTest extends KernelTestCase
{
	use ContainerServiceTrait;

	public function testConsentRecordIsMappedInDoctrineAsStandaloneEntity(): void
	{
		self::bootKernel();
		/** @var EntityManagerInterface $em */
		$em = self::getService(EntityManagerInterface::class);

		$allClasses = array_map(
			static fn ($meta): string => $meta->getName(),
			$em->getMetadataFactory()->getAllMetadata(),
		);

		self::assertContains(ConsentRecord::class, $allClasses);

		$meta = $em->getClassMetadata(ConsentRecord::class);
		self::assertSame('consent_records', $meta->getTableName());
	}
}
