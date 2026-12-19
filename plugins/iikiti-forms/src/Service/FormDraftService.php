<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormDraft;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Repository\FormDraftRepository;

final readonly class FormDraftService
{
	public const int MAX_DRAFT_PAYLOAD_BYTES = 131_072;
	public const int DEFAULT_TTL_DAYS = 14;
	public const int MIN_TTL_DAYS = 1;
	public const int MAX_TTL_DAYS = 90;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private FormDraftRepository $drafts,
		private FormSubmissionTokenService $tokens,
		private AuditRecorder $auditRecorder,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * @param array<string, mixed>      $rawPayload
	 * @param array<string, mixed>|null $pipelineSnapshot
	 */
	public function saveDraft(
		FormDefinition $form,
		array $rawPayload,
		?string $recipientEmail = null,
		?array $pipelineSnapshot = null,
		?string $pipelineSlug = null,
		?string $pipelinePolicyFingerprint = null,
		?string $currentStep = null,
		?string $existingRawToken = null,
	): FormDraftSaveResult {
		$config = $form->getSaveResumeConfig();
		if (!filter_var($config['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
			throw new \DomainException('Save-and-resume is not enabled for this form.');
		}

		$siteId = $form->getSiteId();
		$formId = (int) $form->getId();
		$sanitizedPayload = $this->sanitizePayload($form, $rawPayload);
		$encoded = json_encode($sanitizedPayload, JSON_THROW_ON_ERROR);
		if (strlen($encoded) > self::MAX_DRAFT_PAYLOAD_BYTES) {
			throw new \InvalidArgumentException('Draft payload exceeds the 128 KiB limit.');
		}

		$ttlDays = (int) ($config['ttlDays'] ?? self::DEFAULT_TTL_DAYS);
		$ttlDays = max(self::MIN_TTL_DAYS, min(self::MAX_TTL_DAYS, $ttlDays));
		$expiresAt = new \DateTimeImmutable(sprintf('+%d days', $ttlDays), new \DateTimeZone('UTC'));

		$cleanEmail = null;
		$emailHash = null;
		if (null !== $recipientEmail && '' !== trim($recipientEmail)) {
			$candidate = strtolower(trim($recipientEmail));
			if (false === filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
				throw new \InvalidArgumentException('Please provide a valid email address for the resume link.');
			}
			$cleanEmail = mb_substr($candidate, 0, 320);
			$emailHash = $this->tokens->hashIdentifier($siteId, 'draft_email', $candidate);
		}

		// Always generate a fresh 256-bit token and rotate on update.
		$rawToken = bin2hex(random_bytes(32));
		$tokenHash = $this->tokens->hashDraftToken($siteId, $rawToken);

		$draft = null;
		if (null !== $existingRawToken && '' !== trim($existingRawToken)) {
			$existingHash = $this->tokens->hashDraftToken($siteId, trim($existingRawToken));
			$draft = $this->drafts->findActiveBySiteFormAndTokenHash($siteId, $formId, $existingHash);
		}

		if ($draft instanceof FormDraft) {
			$draft->setTokenHash($tokenHash)->
				setPayload($sanitizedPayload)->
				setExpiresAt($expiresAt);
		} else {
			$draft = new FormDraft($siteId, $formId, $tokenHash, $sanitizedPayload, $expiresAt);
			$this->entityManager->persist($draft);
		}

		if (null !== $cleanEmail) {
			$draft->setRecipientEmail($cleanEmail, $emailHash);
		}
		if (null !== $currentStep && '' !== trim($currentStep)) {
			$draft->setCurrentStep(mb_substr(trim($currentStep), 0, 120));
		}
		if (null !== $pipelineSnapshot) {
			unset($pipelineSnapshot['stepNonce']);
			$draft->setPipelineSnapshot($pipelineSlug, $pipelineSnapshot, $pipelinePolicyFingerprint);
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Saved draft %s for form %s', $draft->getDraftUuid(), $form->getSlug()),
			action: 'form_draft_saved',
			objectType: 'form_draft',
			objectId: $draft->getDraftUuid(),
			details: [
				'formId' => $formId,
				'formSlug' => $form->getSlug(),
				'hasPipelineSnapshot' => null !== $pipelineSnapshot,
				'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
			],
			siteId: $siteId,
			actorType: 'user',
		);

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			'forms.draft_saved',
			[
				'form_id' => $formId,
				'form_slug' => $form->getSlug(),
				'draft_uuid' => $draft->getDraftUuid(),
				'current_step' => $draft->getCurrentStep(),
				'expires_at' => $expiresAt->format(\DateTimeInterface::ATOM),
			],
		);

		return new FormDraftSaveResult($draft, $rawToken);
	}

	public function resumeDraft(FormDefinition $form, string $rawToken): ?FormDraft
	{
		$trimmed = trim($rawToken);
		if ('' === $trimmed || strlen($trimmed) > 256) {
			return null;
		}
		$siteId = $form->getSiteId();
		$formId = (int) $form->getId();
		$tokenHash = $this->tokens->hashDraftToken($siteId, $trimmed);

		$draft = $this->drafts->findActiveBySiteFormAndTokenHash($siteId, $formId, $tokenHash);
		if (!$draft instanceof FormDraft) {
			return null;
		}

		$draft->incrementResumedCount();
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Resumed draft %s for form %s', $draft->getDraftUuid(), $form->getSlug()),
			action: 'form_draft_resumed',
			objectType: 'form_draft',
			objectId: $draft->getDraftUuid(),
			details: [
				'formId' => $formId,
				'formSlug' => $form->getSlug(),
				'resumedCount' => $draft->getResumedCount(),
			],
			siteId: $siteId,
			actorType: 'user',
		);

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			'forms.draft_resumed',
			[
				'form_id' => $formId,
				'form_slug' => $form->getSlug(),
				'draft_uuid' => $draft->getDraftUuid(),
				'current_step' => $draft->getCurrentStep(),
				'resumed_count' => $draft->getResumedCount(),
			],
		);

		return $draft;
	}

	public function completeDraft(int $siteId, int $formId, string $rawToken, FormSubmission $submission): void
	{
		$this->completeOrDeleteDraft($siteId, $formId, $rawToken, $submission);
	}

	/**
	 * Marks a draft completed when a FormSubmission row is persisted, or deletes
	 * it immediately on zero-storage forms so PII and live resume tokens never linger.
	 */
	public function completeOrDeleteDraft(int $siteId, int $formId, string $rawToken, ?FormSubmission $submission): void
	{
		$trimmed = trim($rawToken);
		if ('' === $trimmed) {
			return;
		}
		$tokenHash = $this->tokens->hashDraftToken($siteId, $trimmed);
		$draft = $this->drafts->findActiveBySiteFormAndTokenHash($siteId, $formId, $tokenHash);
		if (!$draft instanceof FormDraft) {
			return;
		}

		$submissionId = $submission?->getId();
		if (null === $submissionId) {
			$this->entityManager->remove($draft);
			$this->entityManager->flush();

			return;
		}

		// Rotate token hash to an unusable value so the resume link cannot be replayed after submission.
		$invalidatedHash = $this->tokens->hashDraftToken($siteId, 'completed:'.bin2hex(random_bytes(32)));
		$draft->markCompleted($submissionId, $invalidatedHash);
		$this->entityManager->flush();
	}

	public function revokeDraft(FormDraft $draft): void
	{
		$invalidatedHash = $this->tokens->hashDraftToken($draft->getSiteId(), 'revoked:'.bin2hex(random_bytes(32)));
		$draft->setStatus(FormDraft::STATUS_REVOKED)->
			setTokenHash($invalidatedHash)->
			setPipelineSnapshot(null, null, null);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Revoked draft %s', $draft->getDraftUuid()),
			action: 'form_draft_revoked',
			objectType: 'form_draft',
			objectId: $draft->getDraftUuid(),
			siteId: $draft->getSiteId(),
			actorType: 'system',
		);
	}

	public function pruneExpired(int $siteId, ?\DateTimeImmutable $now = null): int
	{
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$deleted = $this->drafts->deleteExpiredForSite($siteId, $now);
		if ($deleted > 0) {
			$this->auditRecorder->record(
				summary: sprintf('Pruned %d expired form draft(s)', $deleted),
				action: 'form_drafts_pruned',
				objectType: 'form_draft',
				details: ['deletedCount' => $deleted],
				siteId: $siteId,
				actorType: 'system',
			);
		}

		return $deleted;
	}

	/**
	 * Recursively strips password fields, payment fields, and `_`-prefixed framework keys
	 * across top-level and nested repeater schemas.
	 *
	 * @param array<string, mixed> $rawPayload
	 *
	 * @return array<string, mixed>
	 */
	private function sanitizePayload(FormDefinition $form, array $rawPayload): array
	{
		return $this->sanitizeAgainstSchema($form->getFieldsSchema(), $rawPayload);
	}

	/**
	 * @param list<array<string, mixed>> $schema
	 * @param array<string, mixed>       $rawPayload
	 *
	 * @return array<string, mixed>
	 */
	private function sanitizeAgainstSchema(array $schema, array $rawPayload): array
	{
		$blockedFields = [];
		$allowedFields = [];
		$repeaterSchemas = [];
		foreach ($schema as $fieldDef) {
			$name = is_string($fieldDef['name'] ?? null) ? trim($fieldDef['name']) : '';
			if ('' === $name) {
				continue;
			}
			$type = is_string($fieldDef['type'] ?? null) ? $fieldDef['type'] : 'text';
			if (in_array($type, ['password', 'payment'], true)) {
				$blockedFields[$name] = true;
				continue;
			}
			$allowedFields[$name] = true;
			if ('repeater' === $type && is_array($fieldDef['fields'] ?? null)) {
				/** @var list<array<string, mixed>> $childSchema */
				$childSchema = array_values(array_filter($fieldDef['fields'], 'is_array'));
				$repeaterSchemas[$name] = $childSchema;
			}
		}

		$clean = [];
		foreach ($rawPayload as $key => $value) {
			if (str_starts_with($key, '_') || isset($blockedFields[$key])) {
				continue;
			}
			if ([] !== $allowedFields && !isset($allowedFields[$key])) {
				continue;
			}
			if (isset($repeaterSchemas[$key]) && is_array($value)) {
				$rows = [];
				foreach (array_values($value) as $row) {
					if (is_array($row)) {
						/** @var array<string, mixed> $rowMap */
						$rowMap = $row;
						$rows[] = $this->sanitizeAgainstSchema($repeaterSchemas[$key], $rowMap);
					}
				}
				$clean[$key] = $rows;
				continue;
			}
			$clean[$key] = $value;
		}

		return $clean;
	}
}
