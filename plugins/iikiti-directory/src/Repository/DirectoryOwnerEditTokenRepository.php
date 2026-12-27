<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Directory\Entity\DirectoryOwnerEditToken;

/**
 * @extends ServiceEntityRepository<DirectoryOwnerEditToken>
 */
final class DirectoryOwnerEditTokenRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, DirectoryOwnerEditToken::class);
	}

	public function findByTokenId(string $tokenId): ?DirectoryOwnerEditToken
	{
		return $this->findOneBy(['tokenId' => $tokenId]);
	}
}
