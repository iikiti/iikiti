<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\EditorialComments\Entity\EditorialCommentMention;

/**
 * @extends ServiceEntityRepository<EditorialCommentMention>
 */
final class EditorialCommentMentionRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, EditorialCommentMention::class);
	}
}
