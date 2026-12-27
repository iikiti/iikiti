<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Plugin;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Plugin\ExternalPluginSource;

/**
 * @extends ServiceEntityRepository<ExternalPluginSource>
 */
class ExternalPluginSourceRepository extends ServiceEntityRepository
{
	public function __construct(
		ManagerRegistry $registry,
		string $entityClass = ExternalPluginSource::class,
	) {
		parent::__construct($registry, $entityClass);
	}

	public function findBySlug(string $slug): ?ExternalPluginSource
	{
		return $this->findOneBy(['pluginSlug' => $slug]);
	}

	/**
	 * @return list<ExternalPluginSource>
	 */
	public function findAllWithUpdateChecking(): array
	{
		/** @var list<ExternalPluginSource> $rows */
		$rows = $this->createQueryBuilder('s')->
			where('s.trackingMode != :manual')->
			setParameter('manual', 'manual')->
			orderBy('s.pluginSlug', 'ASC')->
			getQuery()->
			getResult();

		return $rows;
	}

	/**
	 * @return array<string, ExternalPluginSource>
	 */
	public function findAllIndexedBySlug(): array
	{
		$map = [];
		foreach ($this->findAll() as $source) {
			$map[$source->getPluginSlug()] = $source;
		}

		return $map;
	}
}
