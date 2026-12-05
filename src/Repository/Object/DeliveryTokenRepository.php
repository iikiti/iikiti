<?php

declare(strict_types=1);

namespace iikiti\CMS\Repository\Object;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\DeliveryToken;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;

/**
 * @template-extends ObjectRepository<DeliveryToken>
 *
 * @method DeliveryToken|null find($id, $lockMode = null, $lockVersion = null, array<string,mixed> $options = [])
 * @method DeliveryToken|null findOneBy(array<string,mixed> $criteria, ?array<string,mixed> $orderBy = null, array<string,mixed> $options = [])
 * @method DeliveryToken[]    findAll(array<string,mixed> $options = [])
 * @method DeliveryToken[]    findBy(array<string,mixed> $criteria, ?array<string,mixed> $orderBy = null, $limit = null, $offset = null, array<string,mixed> $options = [])
 */
class DeliveryTokenRepository extends ObjectRepository
{
	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		DatabaseCacheManager $cacheManager,
	) {
		parent::__construct($registry, $siteRegistry, $cacheManager, DeliveryToken::class);
	}

	public function findActiveByHash(string $hash, int $siteId): ?DeliveryToken
	{
		if ('' === $hash || $siteId <= 0) {
			return null;
		}

		foreach ($this->findBy(['site' => (string) $siteId], null, null, null, ['filterBySite' => false]) as $token) {
			$storedHash = $token->getTokenHash();
			if (null !== $storedHash && hash_equals($storedHash, $hash) && $token->isActive()) {
				return $token;
			}
		}

		return null;
	}
}
