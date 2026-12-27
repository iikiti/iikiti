<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Web\CustomContent\CustomContentEntryManager;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use iikiti\Extension\Directory\Crypto\DirectoryKeyring;
use iikiti\Extension\Directory\Entity\DirectorySubmissionLink;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Service\FormPayloadValidator;
use iikiti\Extension\Forms\Spam\FormSpamConfigResolver;
use iikiti\Extension\Forms\Spam\FormSpamIdentifierService;
use iikiti\Extension\Forms\Spam\FormSpamPipeline;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Mime\Address;

/**
 * End-to-end orchestrator for Form-to-Content directory submissions:
 * validation -> spam screening (Akismet/CAPTCHA) -> fail-closed malware-scanned upload ingestion
 * -> CustomContentEntry draft creation -> taxonomy assignment -> Editorial Review
 * -> index sync -> signed owner-edit token -> email notification -> audit + async pipeline trigger.
 */
final readonly class DirectorySubmissionProcessor
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private FormPayloadValidator $payloadValidator,
		private FormSpamPipeline $spamPipeline,
		private DirectoryFieldMapper $fieldMapper,
		private DirectoryUploadHandler $uploadHandler,
		private CustomContentEntryManager $contentEntries,
		private TaxonomyService $taxonomyService,
		private DirectoryWorkflowRouter $workflowRouter,
		private DirectoryIndexSynchronizer $indexSynchronizer,
		private DirectoryOwnerEditTokenManager $tokenManager,
		private DirectoryKeyring $keyring,
		private EmailSenderInterface $emailSender,
		private AuditRecorder $audit,
		private ?FormSpamConfigResolver $spamConfigResolver = null,
		private ?FormSpamIdentifierService $spamIdentifierService = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * @param array<string,mixed> $rawInput
	 *
	 * @return array{
	 *     status:'created'|'spam_quarantined'|'rejected',
	 *     entryId?:int,
	 *     entryTitle?:string,
	 *     publishState?:string,
	 *     submissionId?:int,
	 *     ownerEditToken?:string,
	 *     ownerEditExpiresAt?:string,
	 *     message:string,
	 *     httpStatus:int
	 * }
	 */
	public function process(
		DirectorySubmissionProfile $profile,
		FormDefinition $form,
		Site $site,
		array $rawInput,
		Request $request,
		?User $actor,
		?string $rawFormToken,
	): array {
		$siteId = (int) ($site->getId() ?? 0);
		$clientIp = $request->getClientIp() ?? '0.0.0.0';

		$validation = $this->payloadValidator->validate($form->getFieldsSchema(), $rawInput);
		if ([] !== $validation['errors']) {
			$flatErrors = [];
			foreach ($validation['errors'] as $fieldErrors) {
				foreach ($fieldErrors as $msg) {
					$flatErrors[] = $msg;
				}
			}
			throw new UnprocessableEntityHttpException(implode(' ', $flatErrors));
		}
		$normalizedPayload = $validation['normalized'];

		$effectiveSpamConfig = null !== $this->spamConfigResolver ?
			$this->spamConfigResolver->resolve($siteId, $form->getSpamConfig()) :
			$form->getSpamConfig();

		$contentHash = hash('sha256', json_encode($normalizedPayload, \JSON_THROW_ON_ERROR));
		$ipHash = hash('sha256', $siteId.'|'.$clientIp);

		$spamContext = new FormSpamContext(
			siteId: $siteId,
			formId: (int) $form->getId(),
			formSlug: $form->getSlug(),
			formSpamConfig: $effectiveSpamConfig,
			request: $request,
			normalizedPayload: $normalizedPayload,
			clientIp: $clientIp,
			rawSubmissionToken: $rawFormToken,
			contentHash: $contentHash,
			ipHash: $ipHash,
			fieldsSchema: $form->getFieldsSchema(),
			meta: [
				'commentType' => 'directory_listing',
				'locale' => $request->getLocale(),
				'pageUrl' => $request->headers->get('Referer', ''),
				'profileSlug' => $profile->getSlug(),
			],
		);
		$spamResult = $this->spamPipeline->evaluate($spamContext);

		if ('reject' === $spamResult['decision']) {
			return [
				'status' => 'rejected',
				'message' => $spamResult['silentReject'] ? 'Thank you for your submission.' : $spamResult['rejectionMessage'],
				'httpStatus' => $spamResult['silentReject'] ? 200 : ($spamResult['httpStatus'] > 0 ? $spamResult['httpStatus'] : 422),
			];
		}

		$actorUserId = null !== $actor && null !== $actor->getId() ? (int) $actor->getId() : null;

		if ('flag_spam' === $spamResult['decision']) {
			$submission = new FormSubmission($siteId, (int) $form->getId(), $form->getSlug(), $normalizedPayload, 'directory_intake');
			$submission->setStatus('spam');
			$submission->setSpamScore($spamResult['totalScore']);
			$submission->setSpamSignals($spamResult['signals']);
			$submission->setSubmitterUserId($actorUserId);
			$submission->setMetaJson(['directoryProfileSlug' => $profile->getSlug(), 'quarantined' => true]);
			$this->entityManager->persist($submission);
			$this->entityManager->flush();

			$this->spamIdentifierService?->recordFromSubmission($siteId, (int) $submission->getId(), $normalizedPayload, $form->getFieldsSchema());

			return [
				'status' => 'spam_quarantined',
				'submissionId' => (int) $submission->getId(),
				'message' => 'Your submission has been received and queued for review.',
				'httpStatus' => 202,
			];
		}

		// Handle and malware-scan uploads ONLY after payload and spam screening pass.
		$uploadResult = $this->uploadHandler->handleUploads($profile, $request->files, $site, $actor, $clientIp);
		$mapped = $this->fieldMapper->map($profile, $normalizedPayload, $uploadResult['mediaIds']);
		$creatorId = $actorUserId ?? 0;

		try {
			/** @var array{entry:CustomContentEntry,submission:FormSubmission,link:DirectorySubmissionLink} $created */
			$created = $this->entityManager->getConnection()->transactional(function () use (
				$siteId,
				$profile,
				$form,
				$normalizedPayload,
				$mapped,
				$creatorId,
				$actorUserId,
				$spamResult,
			): array {
				$result = $this->contentEntries->createOrUpdate(
					siteId: $siteId,
					contentTypeSlug: $profile->getContentTypeSlug(),
					title: $mapped['title'],
					values: $mapped['values'],
					mode: 'create',
					initialStatus: 'draft',
					creatorId: $creatorId,
				);
				$entry = $result['entry'];
				$entryId = (int) $entry->getId();

				if ([] !== $mapped['termIds']) {
					$this->taxonomyService->assignTermsToObject($entry, $mapped['termIds']);
				}

				$submission = new FormSubmission($siteId, (int) $form->getId(), $form->getSlug(), $normalizedPayload, 'directory_intake');
				$submission->setStatus('new');
				$submission->setSpamScore($spamResult['totalScore']);
				$submission->setSpamSignals($spamResult['signals']);
				$submission->setSubmitterUserId($actorUserId);
				$submission->setMetaJson([
					'directoryLink' => [
						'profileId' => (int) $profile->getId(),
						'profileSlug' => $profile->getSlug(),
						'entryId' => $entryId,
						'contentTypeSlug' => $profile->getContentTypeSlug(),
						'publishState' => $entry->getPublishState(),
					],
				]);
				$this->entityManager->persist($submission);
				$this->entityManager->flush();

				$link = new DirectorySubmissionLink(
					$siteId,
					(int) $profile->getId(),
					$entryId,
					(int) $submission->getId(),
					$actorUserId,
				);

				if (null !== $mapped['submitterEmail']) {
					$link->setSubmitterEmailHash($this->hashEmail($mapped['submitterEmail']));
					if ($this->keyring->isConfigured()) {
						$keyId = $this->keyring->getActiveKeyId();
						$aad = sprintf('directory_submission_link:%d:%d', $siteId, $entryId);
						$link->setSubmitterEmailKeyId($keyId);
						$link->setSubmitterEmailEncrypted($this->keyring->wrap($mapped['submitterEmail'], $aad));
					}
				}

				$this->entityManager->persist($link);
				$this->entityManager->flush();

				return ['entry' => $entry, 'submission' => $submission, 'link' => $link];
			});
		} catch (\InvalidArgumentException $e) {
			$this->uploadHandler->cleanupAssets($uploadResult['assets'], $uploadResult['owner']);
			throw new UnprocessableEntityHttpException($e->getMessage(), $e);
		} catch (\Throwable $e) {
			$this->uploadHandler->cleanupAssets($uploadResult['assets'], $uploadResult['owner']);
			throw $e;
		}

		$entry = $created['entry'];
		$entryId = (int) $entry->getId();
		$submission = $created['submission'];
		$publishState = $entry->getPublishState() ?? 'draft';

		if (DirectorySubmissionProfile::INITIAL_TRANSITION_SUBMIT_FOR_REVIEW === $profile->getInitialWorkflowTransition()) {
			try {
				$state = $this->workflowRouter->routeToReview($siteId, $entryId, sprintf('Directory submission via profile "%s"', $profile->getSlug()));
				$publishState = $state->getLifecycleState();
				$meta = $submission->getMetaJson();
				if (is_array($meta['directoryLink'] ?? null)) {
					$meta['directoryLink']['publishState'] = $publishState;
					$submission->setMetaJson($meta);
					$this->entityManager->flush();
				}
			} catch (\Throwable) {
				// Non-publishable types or workflows without submit_for_review remain in their initial state.
			}
		}

		$this->indexSynchronizer->syncEntry($entry);

		$ownerEditToken = null;
		$ownerEditExpiresAt = null;
		if ($profile->isOwnerEditEnabled()) {
			$minted = $this->tokenManager->mint(
				$siteId,
				$entryId,
				(int) $profile->getId(),
				$profile->getOwnerEditTtlSeconds(),
				$profile->getOwnerEditMaxUses(),
				actorType: 'system',
			);
			$ownerEditToken = $minted['token'];
			$ownerEditExpiresAt = $minted['entity']->getExpiresAt()->format(\DateTimeInterface::ATOM);
		}

		$emailDelivered = false;
		if (null !== $mapped['submitterEmail']) {
			$this->emailSender->send(new OutboundEmail(
				senderKey: 'directory.submission_received',
				siteId: $siteId,
				recipients: [new Address($mapped['submitterEmail'])],
				context: [
					'entryTitle' => $entry->getTitle(),
					'profileTitle' => $profile->getTitle(),
					'publishState' => $publishState,
					'ownerEditToken' => $ownerEditToken,
					'ownerEditExpiresAt' => $ownerEditExpiresAt,
				],
			));
			$emailDelivered = true;
		}

		$this->audit->record(
			sprintf('Created draft %s entry #%d from directory profile "%s"', $profile->getContentTypeSlug(), $entryId, $profile->getSlug()),
			'directory_submission_created',
			'directory_submission_links',
			(int) $created['link']->getId(),
			details: [
				'entryId' => $entryId,
				'submissionId' => (int) $submission->getId(),
				'profileSlug' => $profile->getSlug(),
				'contentTypeSlug' => $profile->getContentTypeSlug(),
				'publishState' => $publishState,
			],
			siteId: $siteId,
			actorType: null !== $actor ? 'user' : 'system',
		);

		$this->pipelineDispatcher?->dispatch($siteId, 'directory.submission_created', [
			'siteId' => $siteId,
			'entryId' => $entryId,
			'profileId' => (int) $profile->getId(),
			'profileSlug' => $profile->getSlug(),
			'contentTypeSlug' => $profile->getContentTypeSlug(),
			'publishState' => $publishState,
			'submissionId' => (int) $submission->getId(),
		]);

		$customMsg = is_string($profile->getConfirmationConfig()['message'] ?? null) ? trim($profile->getConfirmationConfig()['message']) : '';
		$message = '' !== $customMsg ?
			$customMsg :
			sprintf('Your listing "%s" has been created as a draft and submitted for editorial review.', $entry->getTitle());

		$response = [
			'status' => 'created',
			'entryId' => $entryId,
			'entryTitle' => $entry->getTitle(),
			'publishState' => $publishState,
			'submissionId' => (int) $submission->getId(),
			'message' => $message,
			'httpStatus' => 201,
		];

		// Never expose the bearer owner-edit token in the HTTP response when an email address was supplied
		// unless the profile explicitly opts into response exposure.
		$exposeInResponse = !$emailDelivered || true === ($profile->getConfirmationConfig()['exposeTokenInResponse'] ?? false);
		if ($exposeInResponse && null !== $ownerEditToken) {
			$response['ownerEditToken'] = $ownerEditToken;
			$response['ownerEditExpiresAt'] = $ownerEditExpiresAt;
		}

		return $response;
	}

	private function hashEmail(string $normalizedEmail): string
	{
		if ($this->keyring->isConfigured()) {
			return hash_hmac('sha256', 'directory_email:'.$normalizedEmail, $this->keyring->getActiveKey());
		}

		return hash('sha256', $normalizedEmail);
	}
}
