<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use iikiti\CMS\Forms\Programmatic\FormScreenResult;
use iikiti\CMS\Forms\Programmatic\FormSpec;
use iikiti\CMS\Forms\Spam\FormSpamChallengeProviderInterface;
use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\Extension\Forms\Spam\DuplicateBurstSpamLayer;
use iikiti\Extension\Forms\Spam\FormFirewallBridge;
use iikiti\Extension\Forms\Spam\FormSpamPipeline;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Reusable runtime for programmatic/ephemeral forms (such as comments) that
 * leverage iikiti-forms' validation, signed time-trap tokens, CAPTCHA challenge
 * descriptors, rate limiting, and spam pipeline without requiring a persisted
 * FormDefinition or FormSubmission row.
 */
final readonly class FormRuntimeService
{
	/** @var list<FormSpamChallengeProviderInterface> */
	private array $challengeProviders;

	/**
	 * @param iterable<FormSpamChallengeProviderInterface> $challengeProviders
	 */
	public function __construct(
		private FormPayloadValidator $payloadValidator,
		private FormSubmissionTokenService $tokenService,
		private FormSpamPipeline $spamPipeline,
		private FormFirewallBridge $firewallBridge,
		#[AutowireIterator('iikiti.forms.spam_challenge_provider')]
		iterable $challengeProviders,
		#[Autowire(service: 'limiter.forms_submit_ip')]
		private RateLimiterFactory $ipLimiter,
		#[Autowire(service: 'limiter.forms_submit_form')]
		private RateLimiterFactory $formLimiter,
		#[Autowire(service: 'cache.app')]
		private CacheItemPoolInterface $cache,
	) {
		$providers = [];
		foreach ($challengeProviders as $provider) {
			$providers[] = $provider;
		}
		$this->challengeProviders = $providers;
	}

	/**
	 * Builds the uncached bootstrap payload for a programmatic form.
	 *
	 * @return array{
	 *     formSlug: string,
	 *     ajaxEnabled: bool,
	 *     submissionToken: string,
	 *     honeypotEnabled: bool,
	 *     honeypotField: string,
	 *     timeTrapEnabled: bool,
	 *     challenges: list<array<string, mixed>>,
	 *     fieldsSchema: list<array<string, mixed>>
	 * }
	 */
	public function buildBootstrap(FormSpec $spec): array
	{
		$timeTrapEnabled = false !== ($spec->spamConfig['timeTrapEnabled'] ?? true);
		$honeypotEnabled = false !== ($spec->spamConfig['honeypotEnabled'] ?? true);
		$honeypotField = is_string($spec->spamConfig['honeypotField'] ?? null) && '' !== $spec->spamConfig['honeypotField'] ?
			$spec->spamConfig['honeypotField'] :
			'_hp_website';

		$token = $timeTrapEnabled ?
			$this->tokenService->issueToken($spec->siteId, $spec->slug, 'submit') :
			'';

		$challenges = [];
		foreach ($this->challengeProviders as $provider) {
			$descriptor = $provider->getClientDescriptor($spec->siteId, $spec->spamConfig);
			if (null !== $descriptor) {
				$challenges[] = $descriptor;
			}
		}

		return [
			'formSlug' => $spec->slug,
			'ajaxEnabled' => $spec->ajaxEnabled,
			'submissionToken' => $token,
			'honeypotEnabled' => $honeypotEnabled,
			'honeypotField' => $honeypotField,
			'timeTrapEnabled' => $timeTrapEnabled,
			'challenges' => $challenges,
			'fieldsSchema' => $spec->fieldsSchema,
		];
	}

	/**
	 * Validates raw input against the FormSpec schema and evaluates all enabled
	 * spam protection layers (rate limit, honeypot, signed time trap, read-only
	 * duplicate burst, CAPTCHA, content heuristics, and firewall strikes).
	 *
	 * @param array<string, mixed> $rawInput
	 */
	public function validateAndScreen(
		FormSpec $spec,
		Request $request,
		array $rawInput,
		?string $contentHash = null,
		bool $allowUnknownFields = false,
	): FormScreenResult {
		$clientIp = $request->getClientIp() ?? '127.0.0.1';
		$firewallEnabled = false !== ($spec->spamConfig['firewallStrikesEnabled'] ?? true);

		if (false !== ($spec->spamConfig['rateLimitEnabled'] ?? true)) {
			$ipLimit = $this->ipLimiter->create($spec->siteId.':'.$clientIp)->consume();
			$formLimit = $this->formLimiter->create($spec->siteId.':'.$spec->slug)->consume();
			if (!$ipLimit->isAccepted() || !$formLimit->isAccepted()) {
				if ($firewallEnabled) {
					$this->firewallBridge->recordSpamStrike(
						$spec->siteId,
						$clientIp,
						'rate_limit',
						'Programmatic form submission rate limit exceeded.',
						1,
						$request,
						$spec->slug,
					);
				}

				return new FormScreenResult(
					valid: false,
					normalizedPayload: [],
					validationErrors: [],
					searchText: '',
					spamDecision: FormSpamLayerResult::ACTION_REJECT,
					spamScore: 100,
					spamSignals: [['layer' => 'rate_limit', 'action' => FormSpamLayerResult::ACTION_REJECT, 'code' => 'rate_limit']],
					silentReject: false,
					httpStatus: 429,
					rejectionMessage: 'Too many submissions. Please wait a moment and try again.',
				);
			}
		}

		$validated = $this->payloadValidator->validate($spec->fieldsSchema, $rawInput, $allowUnknownFields);
		if ([] !== $validated['errors']) {
			return new FormScreenResult(
				valid: false,
				normalizedPayload: $validated['normalized'],
				validationErrors: $validated['errors'],
				searchText: $validated['searchText'],
				spamDecision: FormSpamLayerResult::ACTION_PASS,
				spamScore: 0,
				spamSignals: [],
				silentReject: false,
				httpStatus: 422,
				rejectionMessage: 'Validation failed.',
			);
		}

		$rawToken = null;
		if (is_string($rawInput['_iikiti_form_token'] ?? null) && '' !== $rawInput['_iikiti_form_token']) {
			$rawToken = $rawInput['_iikiti_form_token'];
		} elseif ($request->request->has('_iikiti_form_token')) {
			$rawToken = $request->request->getString('_iikiti_form_token');
		} elseif ($request->headers->has('X-Iikiti-Form-Token')) {
			$rawToken = (string) $request->headers->get('X-Iikiti-Form-Token');
		}

		$resolvedHash = $contentHash;
		if (null === $resolvedHash || '' === $resolvedHash) {
			$resolvedHash = hash('sha256', (string) json_encode($validated['normalized']));
		}

		$ipHash = $this->tokenService->hashIp($spec->siteId, $clientIp);

		$context = new FormSpamContext(
			siteId: $spec->siteId,
			formId: 0,
			formSlug: $spec->slug,
			formSpamConfig: $spec->spamConfig,
			request: $request,
			normalizedPayload: $validated['normalized'],
			clientIp: $clientIp,
			rawSubmissionToken: $rawToken,
			contentHash: $resolvedHash,
			ipHash: $ipHash,
		);

		$spamResult = $this->spamPipeline->evaluate($context);

		return new FormScreenResult(
			valid: true,
			normalizedPayload: $validated['normalized'],
			validationErrors: [],
			searchText: $validated['searchText'],
			spamDecision: $spamResult['decision'],
			spamScore: $spamResult['totalScore'],
			spamSignals: $spamResult['signals'],
			silentReject: $spamResult['silentReject'],
			httpStatus: $spamResult['httpStatus'],
			rejectionMessage: $spamResult['rejectionMessage'],
		);
	}

	/**
	 * Records the duplicate-burst fingerprint in cache.app ONLY after spam
	 * screening and caller persistence succeed so rejected retries are never poisoned.
	 */
	public function recordDuplicateFingerprint(FormSpec $spec, string $contentHash): void
	{
		if (false === ($spec->spamConfig['duplicateCheckEnabled'] ?? true) || '' === $contentHash) {
			return;
		}

		$window = is_numeric($spec->spamConfig['duplicateWindowSeconds'] ?? null) ?
			max(1, (int) $spec->spamConfig['duplicateWindowSeconds']) :
			600;

		$cacheKey = DuplicateBurstSpamLayer::buildEphemeralCacheKey($spec->siteId, $spec->slug, $contentHash);
		$item = $this->cache->getItem($cacheKey);
		$item->set(true);
		$item->expiresAfter($window);
		$this->cache->save($item);
	}

	public function hashClientIp(int $siteId, string $clientIp): string
	{
		return $this->tokenService->hashIp($siteId, $clientIp);
	}
}
