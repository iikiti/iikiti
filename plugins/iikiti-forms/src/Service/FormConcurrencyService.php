<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeOverride;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\ResolvedEditingMode;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serializes read-modify-write cycles on a {@see FormDefinition} using
 * PostgreSQL `FOR UPDATE` row locks, 3-tier Editing Mode exclusive-lock
 * enforcement, epoch checks, and `If-Match` / ETag optimistic concurrency.
 */
final readonly class FormConcurrencyService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private FormDefinitionRepository $forms,
		private EditingModeResolver $editingModeResolver,
		private EditorLockManager $lockManager,
		private PresenceStore $presenceStore,
	) {
	}

	/**
	 * @template T
	 *
	 * @param callable(FormDefinition, \DateTimeImmutable): T $callback
	 *
	 * @return T|null null when the form does not exist on the given site
	 */
	public function runLocked(int $siteId, int $formId, callable $callback): mixed
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this->entityManager->wrapInTransaction(function () use ($siteId, $formId, $now, $callback): mixed {
			$row = $this->connection->fetchOne(
				sprintf('SELECT id FROM %s WHERE id = :id AND site_id = :siteId FOR UPDATE', $this->tableNames->resolve('form_definitions')),
				['id' => $formId, 'siteId' => $siteId],
			);
			if (false === $row) {
				return null;
			}

			$form = $this->forms->findOneBy(['id' => $formId, 'siteId' => $siteId]);
			if (!$form instanceof FormDefinition) {
				return null;
			}
			$this->entityManager->refresh($form);

			return $callback($form, $now);
		});
	}

	public function resolveEditingMode(FormDefinition $form, Site $site): ResolvedEditingMode
	{
		$override = EditingModeOverride::tryFromNullable($form->getEditingMode()) ?? EditingModeOverride::Inherit;

		return $this->editingModeResolver->resolveForOverride($override, $site);
	}

	public function assertWritePreconditions(
		FormDefinition $form,
		Site $site,
		User $user,
		?string $ifMatch,
		?string $lockToken,
		?string $tabId,
		?int $expectedEpoch = null,
		bool $requirePrecondition = true,
	): ?JsonResponse {
		$siteId = $form->getSiteId();
		$formId = (int) $form->getId();
		$resolvedMode = $this->resolveEditingMode($form, $site);

		if (EditingMode::Exclusive === $resolvedMode->effectiveMode) {
			$lockKey = EditorLockKey::for($siteId, 'form', $formId);
			$userId = (int) ($user->getId() ?? 0);
			if (null === $lockToken || '' === trim($lockToken) || null === $tabId || '' === trim($tabId)) {
				return new JsonResponse([
					'error' => 'Exclusive editing lock required.',
					'lockStatus' => 'missing',
					'lockHolder' => $this->lockManager->currentHolder($lockKey),
				], Response::HTTP_LOCKED);
			}
			$validation = $this->lockManager->validateWriteAccess($lockKey, $userId, $tabId, $lockToken);
			if (!$validation->allowed) {
				return new JsonResponse([
					'error' => 'Exclusive editing lock is expired or held by another editor.',
					'lockStatus' => null !== $validation->holder ? 'locked_by_other' : 'expired',
					'lockHolder' => $validation->holder,
				], Response::HTTP_LOCKED);
			}
		}

		if (null !== $expectedEpoch && $expectedEpoch !== $form->getContentEpoch()) {
			return new JsonResponse([
				'error' => 'stale_epoch',
				'currentEpoch' => $form->getContentEpoch(),
				'currentVersion' => $form->getVersion(),
				'etag' => $form->computeEtag(),
				'contentReplaced' => $this->presenceStore->getContentReplaced('form', $formId),
			], Response::HTTP_CONFLICT);
		}

		if (null === $ifMatch || '' === trim($ifMatch)) {
			if ($requirePrecondition) {
				return new JsonResponse([
					'error' => 'precondition_required',
					'currentVersion' => $form->getVersion(),
					'currentEpoch' => $form->getContentEpoch(),
					'etag' => $form->computeEtag(),
				], Response::HTTP_PRECONDITION_REQUIRED);
			}

			return null;
		}

		$expectedVersion = self::parseIfMatchVersion($ifMatch);
		$ifMatchEpoch = self::parseIfMatchEpoch($ifMatch);
		if (null !== $ifMatchEpoch && $ifMatchEpoch !== $form->getContentEpoch()) {
			return new JsonResponse([
				'error' => 'stale_epoch',
				'currentEpoch' => $form->getContentEpoch(),
				'currentVersion' => $form->getVersion(),
				'etag' => $form->computeEtag(),
				'contentReplaced' => $this->presenceStore->getContentReplaced('form', $formId),
			], Response::HTTP_CONFLICT);
		}
		if (null === $expectedVersion || $expectedVersion !== $form->getVersion()) {
			return new JsonResponse([
				'error' => 'version_conflict',
				'currentVersion' => $form->getVersion(),
				'currentEpoch' => $form->getContentEpoch(),
				'etag' => $form->computeEtag(),
				'form' => $form->toArray(),
			], Response::HTTP_CONFLICT);
		}

		return null;
	}

	public static function parseIfMatchVersion(?string $ifMatch): ?int
	{
		if (null === $ifMatch || '' === trim($ifMatch)) {
			return null;
		}
		$trimmed = trim($ifMatch);
		if (ctype_digit($trimmed)) {
			return (int) $trimmed;
		}
		if (1 === preg_match('/-v(\d+)-e\d+"?$/', $trimmed, $m)) {
			return (int) $m[1];
		}

		return null;
	}

	public static function parseIfMatchEpoch(?string $ifMatch): ?int
	{
		if (null === $ifMatch || '' === trim($ifMatch)) {
			return null;
		}
		if (1 === preg_match('/-v\d+-e(\d+)"?$/', trim($ifMatch), $m)) {
			return (int) $m[1];
		}

		return null;
	}
}
