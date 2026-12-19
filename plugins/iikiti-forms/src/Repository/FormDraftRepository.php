<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Forms\Entity\FormDraft;

/**
 * @extends ServiceEntityRepository<FormDraft>
 */
final class FormDraftRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, FormDraft::class);
	}

	public function findActiveBySiteFormAndTokenHash(int $siteId, int $formId, string $tokenHash): ?FormDraft
	{
		$draft = $this->findOneBy([
			'siteId' => $siteId,
			'formId' => $formId,
			'tokenHash' => $tokenHash,
			'status' => FormDraft::STATUS_ACTIVE,
		]);
		if (!$draft instanceof FormDraft) {
			return null;
		}
		if ($draft->isExpired()) {
			return null;
		}

		return $draft;
	}

	/**
	 * @return list<FormDraft>
	 */
	public function findBySiteAndEmailHash(int $siteId, string $emailHash): array
	{
		return $this->findBy(['siteId' => $siteId, 'recipientEmailHash' => $emailHash]);
	}

	public function deleteExpiredForSite(int $siteId, \DateTimeImmutable $now): int
	{
		$qb = $this->createQueryBuilder('d')->
			delete()->
			where('d.siteId = :siteId')->
			andWhere('d.expiresAt <= :now')->
			setParameter('siteId', $siteId)->
			setParameter('now', $now);

		return $qb->getQuery()->execute();
	}
}
