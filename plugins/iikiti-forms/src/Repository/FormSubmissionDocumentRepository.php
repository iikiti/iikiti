<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use iikiti\Extension\Forms\Entity\FormSubmissionDocument;

/**
 * @extends ServiceEntityRepository<FormSubmissionDocument>
 */
final class FormSubmissionDocumentRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, FormSubmissionDocument::class);
	}

	public function findBySubmissionAndTemplate(int $submissionId, string $templateKey): ?FormSubmissionDocument
	{
		return $this->findOneBy([
			'submissionId' => $submissionId,
			'templateKey' => $templateKey,
		]);
	}

	public function findBySiteAndUuid(int $siteId, string $documentUuid): ?FormSubmissionDocument
	{
		return $this->findOneBy([
			'siteId' => $siteId,
			'documentUuid' => $documentUuid,
		]);
	}

	/**
	 * @return list<FormSubmissionDocument>
	 */
	public function findBySubmissionId(int $submissionId): array
	{
		return $this->findBy(['submissionId' => $submissionId], ['createdAt' => 'DESC']);
	}
}
