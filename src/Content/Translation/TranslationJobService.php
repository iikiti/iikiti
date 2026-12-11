<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Translation;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Bulk\BulkOperationContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\TranslationJob;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Message\TranslationJobCreatedMessage;
use iikiti\CMS\Repository\Object\TranslationJobRepository;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class TranslationJobService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private TranslationJobRepository $jobs,
		private WorkflowAccessPolicy $accessPolicy,
		private ?MessageBusInterface $messageBus = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?BulkOperationContext $bulkContext = null,
		private ?TranslationJobProviderRegistry $providers = null,
	) {
	}

	/**
	 * Creates (or reuses existing open) translation jobs for a content object.
	 * Copies `site_id` from `$source` to enforce multi-tenant isolation.
	 *
	 * @param list<string> $targetLocales
	 *
	 * @return list<array<string,mixed>>
	 */
	public function createForObject(
		DbObject $source,
		string $objectType,
		array $targetLocales,
		?string $sourceLocale,
		?string $providerKey,
		User $actor,
		bool $deferDispatch = false,
	): array {
		$sourceId = null !== $source->getId() ? (int) $source->getId() : 0;
		if ($sourceId <= 0) {
			throw new BadRequestHttpException('Source object must be persisted before creating translation jobs.');
		}

		$normalizedSourceLocale = null;
		if (null !== $sourceLocale && '' !== trim($sourceLocale)) {
			$parsedSource = LocaleTag::tryFromString(trim($sourceLocale));
			if (null === $parsedSource) {
				throw new BadRequestHttpException('Invalid sourceLocale BCP 47 tag.');
			}
			$normalizedSourceLocale = $parsedSource->getTag();
		} else {
			$normalizedSourceLocale = $source->getDefaultLocale()?->getTag();
		}

		$normalizedProvider = null !== $providerKey && '' !== trim($providerKey) ? trim($providerKey) : null;
		if (null !== $normalizedProvider && null !== $this->providers && null === $this->providers->get($normalizedProvider)) {
			throw new BadRequestHttpException(sprintf('Unknown translation provider "%s".', $normalizedProvider));
		}

		$cleanTargets = [];
		foreach ($targetLocales as $raw) {
			$parsed = LocaleTag::tryFromString(trim($raw));
			if (null === $parsed) {
				throw new BadRequestHttpException(sprintf('Invalid target locale "%s".', $raw));
			}
			$cleanTargets[$parsed->getTag()] = $parsed->getTag();
		}
		if ([] === $cleanTargets) {
			throw new BadRequestHttpException('At least one valid target locale is required.');
		}

		$siteId = (int) $source->getSiteId();
		$actorId = null !== $actor->getId() ? (int) $actor->getId() : null;
		$results = [];
		$toDispatch = [];

		foreach ($cleanTargets as $targetLocale) {
			$existing = $this->jobs->findOpenJob($siteId, $objectType, $sourceId, $targetLocale);
			if ($existing instanceof TranslationJob) {
				$results[] = $this->serialize($existing, true);
				continue;
			}

			$job = new TranslationJob();
			$job->setSiteId($siteId);
			$job->setSourceObjectId($sourceId);
			$job->setSourceObjectType($objectType);
			$job->setSourceLocale($normalizedSourceLocale);
			$job->setTargetLocale($targetLocale);
			$job->setStatus(TranslationJob::STATUS_PENDING);
			$job->setProviderKey($normalizedProvider);
			$job->setRequestedById($actorId);
			$job->setCreatorId($actorId ?? 0);
			$this->entityManager->persist($job);

			$toDispatch[] = $job;
			$results[] = $this->serialize($job, false);
		}

		if ([] !== $toDispatch) {
			$this->entityManager->flush();
			// Refresh serialized IDs now that identities have been assigned by flush().
			$byTarget = [];
			foreach ($toDispatch as $job) {
				$byTarget[(string) $job->getTargetLocale()] = $this->serialize($job, false);
			}
			foreach ($results as $idx => $row) {
				$t = (string) ($row['targetLocale'] ?? '');
				if (false === ($row['reused'] ?? false) && isset($byTarget[$t])) {
					$results[$idx] = $byTarget[$t];
				}
			}
		}

		if ([] !== $toDispatch && null !== $this->messageBus) {
			$bus = $this->messageBus;
			foreach ($toDispatch as $job) {
				$jobId = (int) $job->getId();
				$message = new TranslationJobCreatedMessage(
					jobId: $jobId,
					siteId: $siteId,
					sourceObjectType: $objectType,
					sourceObjectId: $sourceId,
					targetLocale: (string) $job->getTargetLocale(),
					providerKey: $job->getProviderKey(),
				);
				$dispatch = static function () use ($bus, $message): void {
					$bus->dispatch($message);
				};
				if ($deferDispatch || (null !== $this->bulkContext && $this->bulkContext->isActive())) {
					$this->bulkContext?->deferPostCommit($dispatch);
					if (null === $this->bulkContext) {
						$dispatch();
					}
				} else {
					$dispatch();
				}
			}
		}

		return $results;
	}

	/**
	 * @return array{items:list<array<string,mixed>>, providers:list<array{key:string,label:string}>}
	 */
	public function listJobs(
		Site $site,
		User $actor,
		?string $status = null,
		?string $targetLocale = null,
		int $limit = 100,
		int $offset = 0,
	): array {
		if (!$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site)) {
			throw new AccessDeniedHttpException('You cannot view translation jobs for this site.');
		}
		if (null !== $status && '' !== $status && !in_array($status, TranslationJob::VALID_STATUSES, true)) {
			throw new BadRequestHttpException('Invalid translation job status filter.');
		}
		$normalizedTargetLocale = null;
		if (null !== $targetLocale && '' !== trim($targetLocale)) {
			$parsed = LocaleTag::tryFromString(trim($targetLocale));
			if (null === $parsed) {
				throw new BadRequestHttpException('Invalid targetLocale BCP 47 tag.');
			}
			$normalizedTargetLocale = $parsed->getTag();
		}

		$rows = $this->jobs->findForSite((int) $site->getId(), $status, $normalizedTargetLocale, $limit, $offset);

		return [
			'items' => array_map(fn (TranslationJob $job): array => $this->serialize($job, false), $rows),
			'providers' => $this->providers?->listMetadata() ?? [],
		];
	}

	/** @return array<string,mixed> */
	public function cancelJob(int $jobId, Site $site, User $actor): array
	{
		if (!$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site)) {
			throw new AccessDeniedHttpException('You cannot manage translation jobs for this site.');
		}

		$job = $this->jobs->find($jobId);
		if (!$job instanceof TranslationJob || (int) $job->getSiteId() !== (int) $site->getId()) {
			throw new NotFoundHttpException('Translation job not found.');
		}
		if (!$job->isOpen()) {
			throw new ConflictHttpException(sprintf('Translation job #%d is already "%s".', $jobId, $job->getStatus()));
		}

		$beforeStatus = $job->getStatus();
		$job->setStatus(TranslationJob::STATUS_CANCELLED);
		$job->setCompletedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Cancelled translation job #%d (%s:%d -> %s)', $jobId, (string) $job->getSourceObjectType(), (int) $job->getSourceObjectId(), (string) $job->getTargetLocale()),
			action: 'updated',
			objectType: 'translationjob',
			objectId: $jobId,
			beforeState: ['status' => $beforeStatus],
			afterState: ['status' => TranslationJob::STATUS_CANCELLED],
			siteId: (int) $site->getId(),
		);

		return $this->serialize($job, false);
	}

	/** @return array<string,mixed> */
	public function serialize(TranslationJob $job, bool $reused): array
	{
		return [
			'id' => null !== $job->getId() ? (int) $job->getId() : null,
			'siteId' => (int) $job->getSiteId(),
			'sourceObjectType' => $job->getSourceObjectType(),
			'sourceObjectId' => $job->getSourceObjectId(),
			'sourceLocale' => $job->getSourceLocale(),
			'targetLocale' => $job->getTargetLocale(),
			'status' => $job->getStatus(),
			'providerKey' => $job->getProviderKey(),
			'requestedById' => $job->getRequestedById(),
			'error' => $job->getError(),
			'createdAt' => $job->getCreatedDate()?->format(\DateTimeInterface::ATOM),
			'completedAt' => $job->getCompletedAt()?->format(\DateTimeInterface::ATOM),
			'reused' => $reused,
		];
	}
}
