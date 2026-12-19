<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api;

use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Registry\PipelineTriggerRegistry;
use iikiti\CMS\Pipeline\Runtime\InteractivePipelineRunner;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Pipeline\PipelineRepository;
use iikiti\CMS\Repository\Pipeline\PipelineVersionRepository;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Message\SendFormDraftLink;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormDraftService;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[RequiresPlugin('iikiti-forms')]
final class PublicFormDraftController extends AppController
{
	private const int MAX_BODY_BYTES = 131_072;

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly FormDefinitionRepository $forms,
		private readonly FormSubmissionTokenService $tokens,
		private readonly FormDraftService $draftService,
		private readonly MessageBusInterface $messageBus,
		#[Autowire(service: 'limiter.forms_draft_save_ip')]
		private readonly RateLimiterFactory $saveIpLimiter,
		#[Autowire(service: 'limiter.forms_draft_resume_ip')]
		private readonly RateLimiterFactory $resumeIpLimiter,
		#[Autowire(service: 'limiter.forms_draft_email')]
		private readonly RateLimiterFactory $emailLimiter,
		private readonly ?InteractivePipelineRunner $interactiveRunner = null,
		private readonly ?PipelineRepository $pipelineRepository = null,
		private readonly ?PipelineVersionRepository $pipelineVersionRepository = null,
		private readonly ?PipelineTriggerRegistry $triggerRegistry = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/api/forms/public/{slug}/drafts', name: 'api_forms_public_draft_save', methods: ['POST'], requirements: ['slug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function save(string $slug, Request $request): JsonResponse
	{
		if (!SiteRegistry::hasCurrent()) {
			return $this->noStoreJson(['error' => 'Site context required.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$form = $this->forms->findActiveBySiteAndSlug($siteId, $slug);
		if (!$form instanceof FormDefinition) {
			return $this->noStoreJson(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}

		$config = $form->getSaveResumeConfig();
		if (!filter_var($config['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
			return $this->noStoreJson(['error' => 'Save-and-resume is not enabled for this form.'], Response::HTTP_FORBIDDEN);
		}

		if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
			return $this->noStoreJson(['error' => 'Draft payload exceeds maximum size (128 KiB).'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}

		if ('cross-site' === strtolower($request->headers->get('Sec-Fetch-Site', ''))) {
			return $this->noStoreJson(['error' => 'Cross-site draft save is not allowed.'], Response::HTTP_FORBIDDEN);
		}
		$origin = $request->headers->get('Origin');
		if (null !== $origin && '' !== $origin && UriHelper::extractNormalizedHost($origin, stripIpv6Brackets: false) !== strtolower($request->getHost())) {
			return $this->noStoreJson(['error' => 'Cross-origin draft save is not allowed.'], Response::HTTP_FORBIDDEN);
		}

		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->saveIpLimiter->create($siteId.':draft-save:'.$clientIp)->consume()->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many draft save requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$decoded = json_decode($request->getContent(), true);
		if (!is_array($decoded)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		// Verify bootstrap token WITHOUT consuming replay jti so the user can later submit the form.
		$submissionToken = is_string($decoded['submissionToken'] ?? null) ?
			trim($decoded['submissionToken']) :
			trim($request->headers->get('X-Iikiti-Form-Token', ''));
		if ('' === $submissionToken || null === $this->tokens->verifyToken($siteId, $form->getSlug(), $submissionToken, 'submit', consumeReplay: false)) {
			return $this->noStoreJson(['error' => 'Invalid or expired form token.'], Response::HTTP_UNAUTHORIZED);
		}

		$rawPayload = is_array($decoded['payload'] ?? null) ? $decoded['payload'] : [];
		$recipientEmail = is_string($decoded['email'] ?? null) ? trim($decoded['email']) : null;
		$existingRawToken = is_string($decoded['draftToken'] ?? null) ? trim($decoded['draftToken']) : null;
		$currentStep = is_string($decoded['currentStep'] ?? null) ? trim($decoded['currentStep']) : null;
		$pagePath = $this->sanitizePagePath(is_string($decoded['pageUrl'] ?? null) ? $decoded['pageUrl'] : null, $form->getSlug());

		// Optionally snapshot a bound PUBLIC InteractivePipelineRunner session.
		$pipelineSnapshot = null;
		$pipelineSlug = is_string($decoded['pipelineSlug'] ?? null) ? trim($decoded['pipelineSlug']) : null;
		$flowToken = is_string($decoded['flowToken'] ?? null) ? trim($decoded['flowToken']) : null;
		$policyFingerprint = null;
		if (null !== $pipelineSlug && '' !== $pipelineSlug && null !== $flowToken && '' !== $flowToken) {
			$snapshotInfo = $this->capturePublicPipelineSnapshot($form, $siteId, $pipelineSlug, $flowToken);
			if (null !== $snapshotInfo) {
				$pipelineSnapshot = $snapshotInfo['snapshot'];
				$policyFingerprint = $snapshotInfo['fingerprint'];
			} else {
				$pipelineSlug = null;
			}
		} else {
			$pipelineSlug = null;
		}

		try {
			$result = $this->draftService->saveDraft(
				form: $form,
				rawPayload: $rawPayload,
				recipientEmail: $recipientEmail,
				pipelineSnapshot: $pipelineSnapshot,
				pipelineSlug: $pipelineSlug,
				pipelinePolicyFingerprint: $policyFingerprint,
				currentStep: $currentStep,
				existingRawToken: $existingRawToken,
			);
		} catch (\InvalidArgumentException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\DomainException $e) {
			return $this->noStoreJson(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
		}

		// Include form slug in URL fragment so multi-form pages never clobber another form's draft token.
		$scheme = $request->getScheme();
		$host = $request->getHttpHost();
		$resumeUrl = sprintf('%s://%s%s#iikiti_draft=%s:%s', $scheme, $host, $pagePath, rawurlencode($form->getSlug()), rawurlencode($result->rawToken));

		if (null !== $recipientEmail && '' !== $recipientEmail) {
			$emailHash = $this->tokens->hashIdentifier($siteId, 'draft_email', strtolower($recipientEmail));
			if ($this->emailLimiter->create($siteId.':draft-email:'.$emailHash)->consume()->isAccepted()) {
				$this->messageBus->dispatch(new SendFormDraftLink(
					siteId: $siteId,
					recipientEmail: strtolower($recipientEmail),
					formTitle: $form->getTitle(),
					formSlug: $form->getSlug(),
					resumeUrl: $resumeUrl,
					expiresAtIso: $result->draft->getExpiresAt()->format(\DateTimeInterface::ATOM),
					idempotencyKey: 'draft:'.$result->draft->getDraftUuid().':'.substr($result->draft->getTokenHash(), 0, 12),
				));
			}
		}

		$returnLink = filter_var($config['returnLinkInResponse'] ?? (null === $recipientEmail || '' === $recipientEmail), FILTER_VALIDATE_BOOLEAN);
		$response = [
			'ok' => true,
			'draftUuid' => $result->draft->getDraftUuid(),
			'expiresAt' => $result->draft->getExpiresAt()->format(\DateTimeInterface::ATOM),
			'message' => (null !== $recipientEmail && '' !== $recipientEmail) ?
				'If a valid email address was provided, a resume link has been sent.' :
				'Draft saved.',
		];
		if ($returnLink) {
			$response['resumeUrl'] = $resumeUrl;
			$response['draftToken'] = $result->rawToken;
		}

		return $this->noStoreJson($response, Response::HTTP_ACCEPTED);
	}

	#[Route('/api/forms/public/{slug}/drafts/resume', name: 'api_forms_public_draft_resume', methods: ['POST'], requirements: ['slug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function resume(string $slug, Request $request): JsonResponse
	{
		if (!SiteRegistry::hasCurrent()) {
			return $this->noStoreJson(['error' => 'Site context required.'], Response::HTTP_NOT_FOUND);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$form = $this->forms->findActiveBySiteAndSlug($siteId, $slug);
		if (!$form instanceof FormDefinition) {
			return $this->noStoreJson(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}

		if ('cross-site' === strtolower($request->headers->get('Sec-Fetch-Site', ''))) {
			return $this->noStoreJson(['error' => 'Cross-site draft resume is not allowed.'], Response::HTTP_FORBIDDEN);
		}

		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->resumeIpLimiter->create($siteId.':draft-resume:'.$clientIp)->consume()->isAccepted()) {
			return $this->noStoreJson(['error' => 'Too many resume attempts.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$decoded = json_decode($request->getContent(), true);
		$rawToken = is_array($decoded) && is_string($decoded['token'] ?? null) ? trim($decoded['token']) : '';
		if ('' === $rawToken) {
			return $this->noStoreJson(['error' => 'Draft token is required.'], Response::HTTP_BAD_REQUEST);
		}

		$draft = $this->draftService->resumeDraft($form, $rawToken);
		if (null === $draft) {
			return $this->noStoreJson(['error' => 'Draft not found or expired.'], Response::HTTP_NOT_FOUND);
		}

		$response = [
			'ok' => true,
			'draftUuid' => $draft->getDraftUuid(),
			'payload' => $draft->getPayload(),
			'currentStep' => $draft->getCurrentStep(),
			'expiresAt' => $draft->getExpiresAt()->format(\DateTimeInterface::ATOM),
			'pipelineResumed' => false,
		];

		$pipelineSlug = $draft->getPipelineSlug();
		$pipelineState = $draft->getPipelineState();
		if (null !== $pipelineSlug && null !== $pipelineState) {
			$resumed = $this->restorePublicPipelineSnapshot($form, $siteId, $pipelineSlug, $pipelineState);
			if (null !== $resumed) {
				$response['pipelineResumed'] = true;
				$response['flowToken'] = $resumed['flowToken'];
				$response['stepResponse'] = $resumed['stepResponse'];
			}
		}

		return $this->noStoreJson($response, Response::HTTP_OK);
	}

	/**
	 * @return array{snapshot: array<string, mixed>, fingerprint: string}|null
	 */
	private function capturePublicPipelineSnapshot(FormDefinition $form, int $siteId, string $pipelineSlug, string $flowToken): ?array
	{
		if (
			null === $this->interactiveRunner ||
			null === $this->pipelineRepository ||
			null === $this->pipelineVersionRepository ||
			null === $this->triggerRegistry ||
			!$this->isPipelineBoundToForm($form, $pipelineSlug)
		) {
			return null;
		}
		$resolved = $this->resolveInteractivePipeline($siteId, $pipelineSlug);
		if (null === $resolved) {
			return null;
		}
		[$pipeline, $version, $graph] = $resolved;
		if (!$this->isPublicGraph($graph)) {
			return null;
		}

		// Canonical flowKey matching PublicPipelineController::interactive().
		$flowKey = sprintf('interactive.%d.%s.%s', $siteId, $pipeline->getSlug(), $flowToken);
		$snapshot = $this->interactiveRunner->snapshotState($flowKey);
		if (null === $snapshot) {
			return null;
		}

		return [
			'snapshot' => $snapshot,
			'fingerprint' => hash('sha256', $version->getGraphHash().':'.$siteId),
		];
	}

	/**
	 * @param array<string, mixed> $snapshot
	 *
	 * @return array{flowToken: string, stepResponse: array<string, mixed>}|null
	 */
	private function restorePublicPipelineSnapshot(FormDefinition $form, int $siteId, string $pipelineSlug, array $snapshot): ?array
	{
		if (
			null === $this->interactiveRunner ||
			null === $this->pipelineRepository ||
			null === $this->pipelineVersionRepository ||
			null === $this->triggerRegistry ||
			!$this->isPipelineBoundToForm($form, $pipelineSlug)
		) {
			return null;
		}
		$resolved = $this->resolveInteractivePipeline($siteId, $pipelineSlug);
		if (null === $resolved) {
			return null;
		}
		[$pipeline, $version, $graph] = $resolved;
		if (!$this->isPublicGraph($graph)) {
			return null;
		}

		// Always recompute the CURRENT published version's fingerprint so policy_changed detects drift.
		$currentFingerprint = hash('sha256', $version->getGraphHash().':'.$siteId);
		$flowToken = bin2hex(random_bytes(16));
		$flowKey = sprintf('interactive.%d.%s.%s', $siteId, $pipeline->getSlug(), $flowToken);
		$step = $this->interactiveRunner->resumeFromSnapshot(
			flowKey: $flowKey,
			siteId: $siteId,
			graph: $graph,
			policyFingerprint: $currentFingerprint,
			snapshot: $snapshot,
			allowInternalOnly: false,
			isAuthenticated: null !== $this->getUser(),
		);

		return [
			'flowToken' => $flowToken,
			'stepResponse' => [
				'type' => $step->type,
				'nodeId' => $step->nodeId,
				'stepNonce' => $step->stepNonce,
				'payload' => $step->payload,
				'redirectUrl' => $step->redirectUrl,
				'errorCode' => $step->errorCode,
				'errorMessage' => $step->errorMessage,
			],
		];
	}

	private function isPipelineBoundToForm(FormDefinition $form, string $pipelineSlug): bool
	{
		$bound = $form->getSaveResumeConfig()['pipelineSlug'] ?? $form->getCaptureWorkflowKey();

		return is_string($bound) && '' !== trim($bound) && hash_equals(trim($bound), $pipelineSlug);
	}

	/**
	 * Resolves an enabled INTERACTIVE pipeline with site-over-global shadowing.
	 *
	 * @return array{0: \iikiti\CMS\Entity\Pipeline\Pipeline, 1: \iikiti\CMS\Entity\Pipeline\PipelineVersion, 2: PipelineGraph}|null
	 */
	private function resolveInteractivePipeline(int $siteId, string $slug): ?array
	{
		if (null === $this->pipelineRepository || null === $this->pipelineVersionRepository) {
			return null;
		}
		$pipeline = $this->pipelineRepository->findOneBy([
			'siteId' => $siteId,
			'slug' => $slug,
			'executionMode' => PipelineExecutionMode::INTERACTIVE->value,
			'enabled' => true,
		]);
		if (null === $pipeline) {
			$pipeline = $this->pipelineRepository->findOneBy([
				'siteId' => 0,
				'slug' => $slug,
				'executionMode' => PipelineExecutionMode::INTERACTIVE->value,
				'enabled' => true,
			]);
		}
		if (null === $pipeline || null === $pipeline->getCurrentVersionId()) {
			return null;
		}
		$version = $this->pipelineVersionRepository->find($pipeline->getCurrentVersionId());
		if (null === $version) {
			return null;
		}

		return [$pipeline, $version, PipelineGraph::fromArray($version->getGraphJson())];
	}

	private function isPublicGraph(PipelineGraph $graph): bool
	{
		foreach ($graph->nodes as $node) {
			if (PipelineNodeKind::TRIGGER === $node->kind) {
				$desc = $this->triggerRegistry?->get($node->key);

				return null !== $desc && PipelineAccessPolicy::PUBLIC === $desc->accessPolicy;
			}
		}

		return false;
	}

	private function sanitizePagePath(?string $pageUrl, string $slug): string
	{
		if (null === $pageUrl || '' === trim($pageUrl)) {
			return '/forms/'.rawurlencode($slug);
		}
		$trimmed = trim($pageUrl);
		if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//')) {
			$qPos = strpos($trimmed, '?');
			$hPos = strpos($trimmed, '#');
			$end = false !== $qPos ? $qPos : strlen($trimmed);
			if (false !== $hPos && $hPos < $end) {
				$end = $hPos;
			}
			$path = substr($trimmed, 0, $end);

			return '' !== $path ? $path : '/forms/'.rawurlencode($slug);
		}
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['http', 'https']);
		$path = null !== $parsed ? $parsed->getPath() : '';
		if ('' === $path || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
			return '/forms/'.rawurlencode($slug);
		}

		return $path;
	}

	/** @param array<string, mixed> $data */
	private function noStoreJson(array $data, int $status): JsonResponse
	{
		$res = new JsonResponse($data, $status);
		$res->headers->set('Cache-Control', 'private, no-store');
		$res->headers->set('Referrer-Policy', 'no-referrer');
		$res->headers->set('X-Robots-Tag', 'noindex, nofollow');

		return $res;
	}
}
