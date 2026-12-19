<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api;

use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Payment\FormPaymentBridge;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormPayloadValidator;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[RequiresPlugin('iikiti-forms')]
final class PublicFormPaymentController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly FormDefinitionRepository $forms,
		private readonly FormSubmissionTokenService $tokens,
		private readonly FormPayloadValidator $validator,
		private readonly FormPaymentBridge $paymentBridge,
		#[Autowire(service: 'limiter.forms_submit_ip')]
		private readonly RateLimiterFactory $ipLimiter,
		#[Autowire(service: 'limiter.forms_submit_form')]
		private readonly RateLimiterFactory $formLimiter,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/api/forms/public/{slug}/payment-intent', name: 'api_forms_public_payment_intent', methods: ['POST'], requirements: ['slug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function createIntent(string $slug, Request $request): JsonResponse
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
			return $this->noStoreJson(['error' => 'Cross-site payment intent creation is not allowed.'], Response::HTTP_FORBIDDEN);
		}
		$origin = $request->headers->get('Origin');
		if (null !== $origin && '' !== $origin && UriHelper::extractNormalizedHost($origin, stripIpv6Brackets: false) !== strtolower($request->getHost())) {
			return $this->noStoreJson(['error' => 'Cross-origin payment intent creation is not allowed.'], Response::HTTP_FORBIDDEN);
		}

		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (
			!$this->ipLimiter->create($siteId.':pay:'.$clientIp)->consume()->isAccepted() ||
			!$this->formLimiter->create($siteId.':pay-form:'.$form->getId())->consume()->isAccepted()
		) {
			return $this->noStoreJson(['error' => 'Too many payment requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$decoded = json_decode($request->getContent(), true);
		if (!is_array($decoded)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		// MUST use consumeReplay: false so the single-use jti remains valid for the final submit().
		$submissionToken = is_string($decoded['submissionToken'] ?? null) ?
			trim($decoded['submissionToken']) :
			trim($request->headers->get('X-Iikiti-Form-Token', ''));
		$bootstrapClaims = '' !== $submissionToken ?
			$this->tokens->verifyToken($siteId, $form->getSlug(), $submissionToken, 'submit', consumeReplay: false) :
			null;
		if (null === $bootstrapClaims) {
			return $this->noStoreJson(['error' => 'Invalid or expired form token.'], Response::HTTP_UNAUTHORIZED);
		}
		$bootstrapJti = is_string($bootstrapClaims['jti'] ?? null) ? $bootstrapClaims['jti'] : '';

		$rawPayload = is_array($decoded['payload'] ?? null) ? $decoded['payload'] : [];
		$validation = $this->validator->validate($form->getFieldsSchema(), $rawPayload, false);
		if ([] !== $validation['errors']) {
			return $this->noStoreJson([
				'ok' => false,
				'error' => 'Please complete all required fields before starting payment.',
				'errors' => $validation['errors'],
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$rawKey = is_string($decoded['idempotencyKey'] ?? null) ? trim($decoded['idempotencyKey']) : '';
		$cleanedKey = '' !== $rawKey ? (preg_replace('/[^a-zA-Z0-9._:-]/', '', $rawKey) ?? '') : '';
		$idempotencyKey = '' !== $cleanedKey ? substr($cleanedKey, 0, FormPaymentBridge::MAX_IDEMPOTENCY_KEY_LEN) : bin2hex(random_bytes(16));

		try {
			$intent = $this->paymentBridge->createPaymentIntent($form, $validation['normalized'], $idempotencyKey, $bootstrapJti);
		} catch (\InvalidArgumentException|\DomainException $e) {
			return $this->noStoreJson(['ok' => false, 'error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\RuntimeException $e) {
			return $this->noStoreJson(['ok' => false, 'error' => $e->getMessage()], Response::HTTP_SERVICE_UNAVAILABLE);
		}

		return $this->noStoreJson(['ok' => true] + $intent, Response::HTTP_CREATED);
	}

	/** @param array<string, mixed> $data */
	private function noStoreJson(array $data, int $status): JsonResponse
	{
		$res = new JsonResponse($data, $status);
		$res->headers->set('Cache-Control', 'private, no-store');
		$res->headers->set('Referrer-Policy', 'no-referrer');

		return $res;
	}
}
