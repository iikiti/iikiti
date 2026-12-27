<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\CMS\Forms\Frontend\FormFrontendConfigProviderInterface;
use iikiti\CMS\Forms\Spam\FormSpamChallengeProviderInterface;
use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Forms\Document\FormDocumentService;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Payment\FormPaymentBridge;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormConfirmationResolver;
use iikiti\Extension\Forms\Service\FormDraftService;
use iikiti\Extension\Forms\Service\FormIntegrationDispatcher;
use iikiti\Extension\Forms\Service\FormNotificationDispatcher;
use iikiti\Extension\Forms\Service\FormObjectMapper;
use iikiti\Extension\Forms\Service\FormPayloadValidator;
use iikiti\Extension\Forms\Service\FormQuizGrader;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use iikiti\Extension\Forms\Service\FormWebhookDispatcher;
use iikiti\Extension\Forms\Spam\FormFirewallBridge;
use iikiti\Extension\Forms\Spam\FormSpamConfigResolver;
use iikiti\Extension\Forms\Spam\FormSpamIdentifierService;
use iikiti\Extension\Forms\Spam\FormSpamPipeline;
use iikiti\Extension\Forms\Webhook\FormWebhookEventProvider;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Stateless public form bootstrap, submission, and poll-results endpoints.
 */
#[AsController]
#[RequiresPlugin('iikiti-forms')]
final class PublicFormSubmissionController extends AppController
{
	/**
	 * @param iterable<FormSpamChallengeProviderInterface>  $challengeProviders
	 * @param iterable<FormFrontendConfigProviderInterface> $frontendConfigProviders
	 */
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly FormDefinitionRepository $forms,
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly FormSubmissionTokenService $tokens,
		private readonly FormPayloadValidator $validator,
		private readonly FormQuizGrader $quizGrader,
		private readonly FormObjectMapper $objectMapper,
		private readonly FormSpamPipeline $spamPipeline,
		private readonly FormFirewallBridge $firewallBridge,
		private readonly FormNotificationDispatcher $notificationDispatcher,
		private readonly FormWebhookDispatcher $webhookDispatcher,
		private readonly FormIntegrationDispatcher $integrationDispatcher,
		private readonly FormConfirmationResolver $confirmationResolver,
		private readonly EventDispatcherInterface $eventDispatcher,
		#[Autowire(service: 'limiter.forms_submit_ip')]
		private readonly RateLimiterFactory $ipLimiter,
		#[Autowire(service: 'limiter.forms_submit_form')]
		private readonly RateLimiterFactory $formLimiter,
		#[AutowireIterator('iikiti.forms.spam_challenge_provider')]
		private readonly iterable $challengeProviders = [],
		#[AutowireIterator('iikiti.forms.frontend_config_provider')]
		private readonly iterable $frontendConfigProviders = [],
		private readonly ?FormSpamConfigResolver $spamConfigResolver = null,
		private readonly ?FormSpamIdentifierService $spamIdentifierService = null,
		private readonly ?FormDraftService $draftService = null,
		private readonly ?FormPaymentBridge $paymentBridge = null,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private readonly ?FormDocumentService $documentService = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/api/forms/public/{slug}/bootstrap', name: 'api_forms_public_bootstrap', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function bootstrap(string $slug): JsonResponse
	{
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		$form = $this->forms->findActiveBySiteAndSlug($siteId, $slug);
		if (!$form instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}
		if ($form->isContentIntake()) {
			return $this->json([
				'error' => 'content_intake_form_requires_directory_endpoint',
				'submissionMode' => $form->getSubmissionMode(),
				'message' => 'This form is configured for Content Intake and must be loaded through its Directory Submission Profile endpoint.',
			], Response::HTTP_CONFLICT);
		}

		$effectiveSpamConfig = null !== $this->spamConfigResolver ?
			$this->spamConfigResolver->resolve($siteId, $form->getSpamConfig()) :
			$form->getSpamConfig();

		$challenges = [];
		foreach ($this->challengeProviders as $provider) {
			$desc = $provider->getClientDescriptor($siteId, $effectiveSpamConfig);
			if (null !== $desc) {
				$challenges[] = $desc;
			}
		}

		$extensions = [];
		foreach ($this->frontendConfigProviders as $ext) {
			$cfg = $ext->getFrontendConfig($siteId, (int) $form->getId(), $form->getSlug());
			if (null !== $cfg) {
				$extensions[$ext->getExtensionKey()] = $cfg;
			}
		}

		$response = $this->json([
			'formSlug' => $form->getSlug(),
			'formType' => $form->getFormType(),
			'ajaxEnabled' => $form->isAjaxEnabled(),
			'submissionToken' => $this->tokens->issueToken($siteId, $form->getSlug(), 'submit'),
			'a11y' => $form->getA11yConfig(),
			'fields' => $this->quizGrader->stripAnswerKeys($form->getFieldsSchema()),
			'challenges' => $challenges,
			'extensions' => $extensions,
		]);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');

		return $response;
	}

	#[Route('/api/forms/submit/{slug}', name: 'api_forms_public_submit', methods: ['POST'], requirements: ['slug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function submit(string $slug, Request $request): Response
	{
		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		$form = $this->forms->findActiveBySiteAndSlug($siteId, $slug);
		if (!$form instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}
		if ($form->isContentIntake()) {
			return $this->json([
				'error' => 'content_intake_form_requires_directory_endpoint',
				'submissionMode' => $form->getSubmissionMode(),
				'message' => 'This form is configured for Content Intake and must be submitted through its Directory Submission Profile endpoint.',
			], Response::HTTP_CONFLICT);
		}

		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->ipLimiter->create($siteId.':'.$clientIp)->consume()->isAccepted() ||
			!$this->formLimiter->create($siteId.':'.$form->getSlug())->consume()->isAccepted()) {
			$this->firewallBridge->recordSpamStrike($siteId, $clientIp, 'rate_limit', 'Form submission rate limit exceeded.', 1, $request, $form->getSlug());

			return $this->json(['error' => 'Too many submissions. Please try again shortly.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$rawInput = $this->extractInput($request);
		$rawToken = is_string($rawInput['_iikiti_form_token'] ?? null) ? $rawInput['_iikiti_form_token'] : $request->headers->get('X-Iikiti-Form-Token');
		$partialToken = is_string($rawInput['_iikiti_partial_token'] ?? null) ? $rawInput['_iikiti_partial_token'] : null;
		$rawAttribution = $rawInput['_iikiti_attribution'] ?? null;
		if (is_string($rawAttribution)) {
			$decodedAttr = json_decode($rawAttribution, true);
			$rawAttribution = is_array($decodedAttr) ? $decodedAttr : null;
		} elseif (!is_array($rawAttribution)) {
			$rawAttribution = null;
		}

		$validation = $this->validator->validate($form->getFieldsSchema(), $rawInput, allowUnknownFields: [] === $form->getFieldsSchema());
		if ([] !== $validation['errors']) {
			$this->eventDispatcher->dispatch(
				new FormSubmissionEvent($siteId, (int) $form->getId(), $form->getSlug(), $validation['normalized'], ['reason' => 'validation_failed', 'errors' => $validation['errors']]),
				FormSubmissionEvent::SUBMISSION_FAILED_AFTER,
			);

			return $this->json(['ok' => false, 'errors' => $validation['errors']], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$beforeEvent = new FormSubmissionEvent($siteId, (int) $form->getId(), $form->getSlug(), $validation['normalized'], ['partialToken' => $partialToken, 'attribution' => $rawAttribution]);
		$this->eventDispatcher->dispatch($beforeEvent, FormSubmissionEvent::SUBMISSION_BEFORE);
		if ($beforeEvent->isCancelled()) {
			$this->eventDispatcher->dispatch($beforeEvent, FormSubmissionEvent::SUBMISSION_FAILED_AFTER);

			return $this->json(['ok' => false, 'error' => $beforeEvent->getRejectionReason() ?? 'Submission rejected.'], $beforeEvent->getRejectionStatus());
		}

		$normalized = $beforeEvent->payload;
		$contentHash = hash('sha256', $form->getId().'|'.json_encode($normalized, JSON_UNESCAPED_SLASHES));
		$ipHash = $this->tokens->hashIp($siteId, $clientIp);

		$effectiveSpamConfig = null !== $this->spamConfigResolver ?
			$this->spamConfigResolver->resolve($siteId, $form->getSpamConfig()) :
			$form->getSpamConfig();

		$rawPageUrl = is_string($rawInput['_iikiti_page_url'] ?? null) ? $rawInput['_iikiti_page_url'] : ($request->headers->get('Referer') ?? '');
		$safePageUrl = '' !== trim($rawPageUrl) ?
			UriHelper::parseAbsoluteAuthorityUrl($rawPageUrl, ['http', 'https'], allowCredentials: false)?->toAsciiString() :
			null;

		$spam = $this->spamPipeline->evaluate(new FormSpamContext(
			siteId: $siteId,
			formId: (int) $form->getId(),
			formSlug: $form->getSlug(),
			formSpamConfig: $effectiveSpamConfig,
			request: $request,
			normalizedPayload: $normalized,
			clientIp: $clientIp,
			rawSubmissionToken: $rawToken,
			contentHash: $contentHash,
			ipHash: $ipHash,
			fieldsSchema: $form->getFieldsSchema(),
			meta: [
				'commentType' => 'contact-form',
				'locale' => $request->getLocale(),
				'pageUrl' => $safePageUrl,
			],
		));

		if (FormSpamLayerResult::ACTION_REJECT === $spam['decision']) {
			$this->eventDispatcher->dispatch(
				new FormSubmissionEvent($siteId, (int) $form->getId(), $form->getSlug(), $normalized, ['reason' => 'spam_rejected', 'signals' => $spam['signals']]),
				FormSubmissionEvent::SUBMISSION_FAILED_AFTER,
			);
			if ($spam['silentReject']) {
				return $this->json(['ok' => true, 'confirmation' => $this->confirmationResolver->resolve($form, $normalized)]);
			}

			return $this->json(['ok' => false, 'error' => $spam['rejectionMessage']], $spam['httpStatus']);
		}

		$isSpam = FormSpamLayerResult::ACTION_FLAG_SPAM === $spam['decision'];
		$meta = [];
		if (FormDefinition::TYPE_QUIZ === $form->getFormType()) {
			$meta['quiz'] = $this->quizGrader->grade($form->getFieldsSchema(), $normalized, $form->getTypeConfig());
		}

		// Disallow zero-storage when a payment field is present/attached so payment reconciliation always has a submission row.
		$paymentField = !$isSpam ? $this->paymentBridge?->findPaymentField($form) : null;
		$paymentRequired = null !== $paymentField && (bool) ($paymentField['required'] ?? false);
		$rawPaymentTxId = $rawInput['_iikiti_payment_transaction_id'] ?? null;
		$paymentTxId = is_numeric($rawPaymentTxId) ? (int) $rawPaymentTxId : 0;
		$ownershipToken = is_string($rawInput['_iikiti_payment_ownership_token'] ?? null) ? trim($rawInput['_iikiti_payment_ownership_token']) : '';
		$hasPayment = null !== $paymentField && ($paymentRequired || $paymentTxId > 0);
		$preGeneratedUuid = 'sub_'.\Symfony\Component\Uid\Uuid::v7()->toRfc4122();

		$retentionMode = (string) ($form->getRetentionConfig()['mode'] ?? 'inherit');
		$zeroStorage = !$isSpam && !$hasPayment && 'purge_immediately_after_dispatch' === $retentionMode;
		$submissionId = null;
		$submissionUuid = null;

		$user = $this->getUser();
		$creatorId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : 0;

		$submission = null;
		if (!$zeroStorage) {
			$submission = new FormSubmission($siteId, (int) $form->getId(), $form->getSlug(), $normalized, 'block', $preGeneratedUuid)->
				setStatus($isSpam ? FormSubmission::STATUS_SPAM : FormSubmission::STATUS_NEW)->
				setSearchText($validation['searchText'])->
				setSpamScore($spam['totalScore'])->
				setSpamSignals($spam['signals'])->
				setContentHash($contentHash)->
				setIpHash($ipHash)->
				setUserAgent($request->headers->get('User-Agent'))->
				setRefererUrl($request->headers->get('Referer'))->
				setPageUrl($safePageUrl)->
				setLocale($request->getLocale())->
				setSubmitterUserId($creatorId > 0 ? $creatorId : null)->
				setMetaJson($meta);
		}

		if ($hasPayment) {
			if ($paymentTxId <= 0 || '' === $ownershipToken) {
				return $this->json(['ok' => false, 'error' => 'Payment confirmation and ownership token are required to submit this form.'], Response::HTTP_PAYMENT_REQUIRED);
			}
			try {
				$meta['payment'] = $this->paymentBridge->verifyAndAttachPayment(
					form: $form,
					transactionId: $paymentTxId,
					normalizedPayload: $normalized,
					submissionUuid: $preGeneratedUuid,
					ownershipToken: $ownershipToken,
					bootstrapJti: null,
					submissionToPersist: $submission,
				);
			} catch (\InvalidArgumentException|\DomainException $e) {
				return $this->json(['ok' => false, 'error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
			} catch (\RuntimeException $e) {
				return $this->json(['ok' => false, 'error' => $e->getMessage()], Response::HTTP_SERVICE_UNAVAILABLE);
			}
			$submission->setMetaJson($meta);
			$this->entityManager->flush();
			$submissionId = (int) $submission->getId();
			$submissionUuid = $submission->getSubmissionUuid();
		} elseif (!$zeroStorage) {
			$this->entityManager->persist($submission);
			$this->entityManager->flush();
			$submissionId = (int) $submission->getId();
			$submissionUuid = $submission->getSubmissionUuid();
		}

		if ($isSpam) {
			if (null !== $this->spamIdentifierService && $submissionId > 0) {
				$this->spamIdentifierService->recordFromSubmission($siteId, $submissionId, $normalized, $form->getFieldsSchema(), strictFieldsOnly: true);
			}
			$this->webhookDispatcher->dispatch($form, FormWebhookEventProvider::SUBMISSION_MARKED_SPAM, [
				'submission_id' => $submissionId,
				'submission_uuid' => $submissionUuid,
				'form_id' => $form->getId(),
				'form_slug' => $form->getSlug(),
				'spam_score' => $spam['totalScore'],
				'spam_signals' => $spam['signals'],
			], $submissionId);
			$this->pipelineDispatcher?->dispatch($siteId, 'forms.marked_spam', [
				'submission_id' => $submissionId,
				'submission_uuid' => $submissionUuid,
				'form_id' => (int) $form->getId(),
				'form_slug' => $form->getSlug(),
				'spam_score' => $spam['totalScore'],
			]);
		} else {
			$draftToken = is_string($rawInput['_iikiti_draft_token'] ?? null) ? trim($rawInput['_iikiti_draft_token']) : '';
			if ('' !== $draftToken && null !== $this->draftService) {
				$this->draftService->completeOrDeleteDraft($siteId, (int) $form->getId(), $draftToken, $submission ?? null);
			}

			$mappedObjects = $this->objectMapper->mapSubmission($form, $normalized, $submissionId, $creatorId);
			if ([] !== $mappedObjects && isset($submission)) {
				$meta['mappedObjects'] = $mappedObjects;
				$submission->setMetaJson($meta);
				$this->entityManager->flush();
			}

			$documentIds = [];
			$pdfConfig = $form->getPdfConfig();
			if (
				!$zeroStorage &&
				null !== $this->documentService &&
				filter_var($pdfConfig['attachToNotifications'] ?? false, FILTER_VALIDATE_BOOLEAN)
			) {
				try {
					$tplKey = is_string($pdfConfig['defaultTemplate'] ?? null) ? $pdfConfig['defaultTemplate'] : 'receipt';
					$paperSize = is_string($pdfConfig['paperSize'] ?? null) ? $pdfConfig['paperSize'] : 'A4';
					$orientation = is_string($pdfConfig['orientation'] ?? null) ? $pdfConfig['orientation'] : 'portrait';
					$docResult = $this->documentService->generateForSubmission($form, $submission, $tplKey, false, false, $paperSize, $orientation);
					$docId = $docResult->document->getId();
					if (null !== $docId) {
						$documentIds[] = $docId;
					}
				} catch (\Throwable) {
					// Fail open on PDF attachment generation so notification email still dispatches.
				}
			}

			$this->notificationDispatcher->dispatchForForm($form, $normalized, $submissionId, 'submitted', persistDeliveryLog: !$zeroStorage, documentIds: $documentIds);
			$this->webhookDispatcher->dispatch($form, FormWebhookEventProvider::SUBMISSION_CREATED, [
				'submission_id' => $submissionId,
				'submission_uuid' => $submissionUuid,
				'form_id' => $form->getId(),
				'form_slug' => $form->getSlug(),
				'source' => 'block',
				'status' => FormSubmission::STATUS_NEW,
				'payload' => $normalized,
				'meta' => $meta,
			], $submissionId);
			$this->integrationDispatcher->dispatchForForm($form, $normalized, $submissionId, 'submitted');
			$this->pipelineDispatcher?->dispatch($siteId, 'forms.submitted', [
				'submission_id' => $submissionId,
				'submission_uuid' => $submissionUuid,
				'form_id' => (int) $form->getId(),
				'form_slug' => $form->getSlug(),
			]);

			$this->eventDispatcher->dispatch(
				new FormSubmissionEvent($siteId, (int) $form->getId(), $form->getSlug(), $normalized, ['partialToken' => $partialToken, 'meta' => $meta], $submissionId),
				FormSubmissionEvent::SUBMISSION_SUCCEEDED_AFTER,
			);
		}

		$confirmation = $this->confirmationResolver->resolve($form, $normalized);
		$safeRedirect = 'redirect' === $confirmation['mode'] && is_string($confirmation['redirectUrl']) ?
			$this->confirmationResolver->sanitizeRedirectUrl($confirmation['redirectUrl']) :
			null;
		if (null !== $safeRedirect && !str_contains($request->headers->get('Accept', ''), 'application/json')) {
			return new RedirectResponse($safeRedirect, Response::HTTP_SEE_OTHER);
		}

		return $this->json([
			'ok' => true,
			'submissionId' => $submissionId,
			'confirmation' => $confirmation,
			'quiz' => (FormDefinition::TYPE_QUIZ === $form->getFormType() && true === ($form->getTypeConfig()['showScoreOnComplete'] ?? false)) ? ($meta['quiz'] ?? null) : null,
		]);
	}

	#[Route('/api/forms/public/{slug}/results', name: 'api_forms_public_poll_results', methods: ['GET'], requirements: ['slug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function pollResults(string $slug, Request $request): JsonResponse
	{
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->ipLimiter->create($siteId.':poll:'.$clientIp)->consume()->isAccepted()) {
			return $this->json(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}
		$form = $this->forms->findActiveBySiteAndSlug($siteId, $slug);
		if (!$form instanceof FormDefinition || FormDefinition::TYPE_POLL !== $form->getFormType() || true !== ($form->getTypeConfig()['publicResultsEnabled'] ?? false)) {
			return $this->json(['error' => 'Poll results are not available.'], Response::HTTP_NOT_FOUND);
		}

		$allowedChoiceFields = [];
		foreach ($form->getFieldsSchema() as $fieldDef) {
			if (is_string($fieldDef['name'] ?? null) && in_array($fieldDef['type'] ?? '', ['radio', 'select', 'checkbox_group', 'multi_select'], true)) {
				$allowedChoiceFields[$fieldDef['name']] = true;
			}
		}

		$table = $this->tableNames->resolve('form_submissions');
		$rows = $this->connection->fetchFirstColumn(
			sprintf("SELECT payload FROM %s WHERE site_id = :siteId AND form_id = :formId AND status != 'spam' ORDER BY id DESC LIMIT 10000", $table),
			['siteId' => $siteId, 'formId' => (int) $form->getId()],
		);

		$counts = [];
		$total = 0;
		foreach ($rows as $raw) {
			$decoded = is_string($raw) ? json_decode($raw, true) : $raw;
			if (!is_array($decoded)) {
				continue;
			}
			++$total;
			foreach ($decoded as $field => $val) {
				if (!isset($allowedChoiceFields[$field])) {
					continue;
				}
				$values = is_array($val) ? $val : [$val];
				foreach ($values as $v) {
					if (is_scalar($v) && '' !== (string) $v) {
						$k = (string) $v;
						$counts[$field][$k] = ($counts[$field][$k] ?? 0) + 1;
					}
				}
			}
		}

		return $this->json(['formSlug' => $form->getSlug(), 'totalVotes' => $total, 'results' => $counts]);
	}

	/** @return array<string,mixed> */
	private function extractInput(Request $request): array
	{
		if (str_contains($request->headers->get('Content-Type', ''), 'application/json')) {
			$decoded = json_decode($request->getContent(), true);

			return is_array($decoded) ? $decoded : [];
		}

		return $request->request->all();
	}
}
