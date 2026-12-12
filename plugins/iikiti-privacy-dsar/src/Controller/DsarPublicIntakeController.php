<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Controller;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\PrivacyDsar\Entity\DsarRequest;
use iikiti\Extension\PrivacyDsar\Mail\DsarEmailSenderProvider;
use iikiti\Extension\PrivacyDsar\PrivacyDsarBundle;
use iikiti\Extension\PrivacyDsar\Repository\DsarRequestRepository;
use iikiti\Extension\PrivacyDsar\Service\DsarEmailCipher;
use iikiti\Extension\PrivacyDsar\Service\DsarExportPackageBuilder;
use iikiti\Extension\PrivacyDsar\Service\DsarRequestManager;
use iikiti\Extension\PrivacyDsar\Service\PrivacyDsarSettings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Mime\Address;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public email-verified DSAR intake endpoints (all POST-only, fail-closed,
 * anti-enumeration, dual rate-limited, body-only bearer tokens).
 */
#[AsController]
#[Route('/api/privacy/dsar')]
final readonly class DsarPublicIntakeController
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private SiteRegistry $siteRegistry,
		private PrivacyDsarSettings $settings,
		private DsarRequestManager $requestManager,
		private DsarRequestRepository $requests,
		private DsarEmailCipher $cipher,
		private DsarExportPackageBuilder $packageBuilder,
		private AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.dsar_public_intake_ip')]
		private RateLimiterFactory $intakeIpLimiter,
		#[Autowire(service: 'limiter.dsar_public_intake_email')]
		private RateLimiterFactory $intakeEmailLimiter,
		#[Autowire(service: 'limiter.dsar_public_verify_ip')]
		private RateLimiterFactory $verifyIpLimiter,
		#[Autowire(service: 'limiter.dsar_public_download_ip')]
		private RateLimiterFactory $downloadIpLimiter,
		private ?EmailSenderInterface $emailSender = null,
	) {
	}

	#[Route('/request', name: 'api_public_privacy_dsar_request', methods: ['POST'])]
	public function submitRequest(Request $request): JsonResponse
	{
		$siteId = $this->requirePublicIntakeEnabled();
		$ip = $request->getClientIp() ?? 'unknown';
		if (!$this->intakeIpLimiter->create($ip)->consume(1)->isAccepted()) {
			throw new TooManyRequestsHttpException(60, 'Too many requests.');
		}

		$payload = $this->decodeJson($request);
		$email = trim((string) ($payload['email'] ?? ''));
		$requestType = (string) ($payload['requestType'] ?? '');
		if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new BadRequestHttpException('A valid email address is required.');
		}

		$emailHash = $this->cipher->hashEmail($email)['hash'];
		if (!$this->intakeEmailLimiter->create($siteId.':'.$emailHash)->consume(1)->isAccepted()) {
			// Return generic 202 to avoid leaking rate-limit/existence signals per email.
			return new JsonResponse([
				'accepted' => true,
				'message' => 'If your request can be processed, a verification email has been sent.',
			], Response::HTTP_ACCEPTED);
		}

		try {
			$result = $this->requestManager->createPublicEmailRequest(
				siteId: $siteId,
				requestType: $requestType,
				email: $email,
				note: isset($payload['note']) && \is_string($payload['note']) ? mb_substr($payload['note'], 0, 500) : null,
			);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		}

		if (null !== $result['plainVerificationToken'] && null !== $this->emailSender) {
			try {
				$this->emailSender->send(new OutboundEmail(
					senderKey: DsarEmailSenderProvider::VERIFICATION,
					siteId: $siteId,
					recipients: [new Address($email)],
					context: [
						'requestType' => $requestType,
						'verificationToken' => $result['plainVerificationToken'],
					],
					deliveryMode: DeliveryMode::Sync,
				));
			} catch (\Throwable) {
				// Fail silently to preserve anti-enumeration response.
			}
		}

		return new JsonResponse([
			'accepted' => true,
			'message' => 'If your request can be processed, a verification email has been sent.',
		], Response::HTTP_ACCEPTED);
	}

	#[Route('/verify', name: 'api_public_privacy_dsar_verify', methods: ['POST'])]
	public function verify(Request $request): JsonResponse
	{
		$siteId = $this->requirePublicIntakeEnabled();
		$ip = $request->getClientIp() ?? 'unknown';
		if (!$this->verifyIpLimiter->create($ip)->consume(1)->isAccepted()) {
			throw new TooManyRequestsHttpException(60, 'Too many verification attempts.');
		}

		$payload = $this->decodeJson($request);
		$token = trim((string) ($payload['token'] ?? ''));
		if ('' === $token) {
			throw new BadRequestHttpException('Verification token is required.');
		}

		$dsar = $this->requestManager->verifyPublicToken($siteId, $token);
		if (!$dsar instanceof DsarRequest) {
			throw new BadRequestHttpException('Invalid or expired verification token.');
		}

		return new JsonResponse([
			'verified' => true,
			'requestUuid' => $dsar->getRequestUuid(),
			'status' => $dsar->getStatus(),
		]);
	}

	#[Route('/download', name: 'api_public_privacy_dsar_download', methods: ['POST'])]
	public function download(Request $request): Response
	{
		$siteId = $this->requirePublicIntakeEnabled();
		$ip = $request->getClientIp() ?? 'unknown';
		if (!$this->downloadIpLimiter->create($ip)->consume(1)->isAccepted()) {
			throw new TooManyRequestsHttpException(60, 'Too many download attempts.');
		}

		$payload = $this->decodeJson($request);
		$token = trim((string) ($payload['token'] ?? ''));
		if ('' === $token) {
			throw new BadRequestHttpException('Download token is required.');
		}

		$tokenHash = $this->cipher->hashToken($token);
		$dsar = $this->requests->findByDownloadTokenHash($tokenHash);
		if (
			!$dsar instanceof DsarRequest ||
			$dsar->getSiteId() !== $siteId ||
			null === $dsar->getExportDownloadTokenHash() ||
			!hash_equals($dsar->getExportDownloadTokenHash(), $tokenHash) ||
			null === $dsar->getExportArtifactPath()
		) {
			throw new NotFoundHttpException('Export package not found or token invalid.');
		}

		$absPath = $this->packageBuilder->resolveAbsolutePath($dsar->getExportArtifactPath());
		if (!is_file($absPath)) {
			throw new NotFoundHttpException('Export package file not found.');
		}

		$maxDownloads = $this->settings->getPublicMaxExportDownloads($siteId);
		if (!$this->requestManager->consumeDownloadSlot($dsar, $maxDownloads)) {
			throw new AccessDeniedHttpException('Export download limit reached or package expired.');
		}

		$this->auditRecorder->record(
			summary: sprintf('Public download of DSAR export %s', $dsar->getRequestUuid()),
			action: 'dsar_export_downloaded',
			objectType: 'DsarRequest',
			objectId: $dsar->getId(),
			details: ['request_uuid' => $dsar->getRequestUuid(), 'site_id' => $siteId],
			siteId: $siteId,
			actorType: 'system',
		);

		$response = new BinaryFileResponse($absPath);
		$response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, sprintf('dsar-export-%s.zip', $dsar->getRequestUuid()));
		$response->headers->set('Content-Type', 'application/zip');
		$response->headers->set('X-Content-Type-Options', 'nosniff');
		$response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
		$response->headers->set('Referrer-Policy', 'no-referrer');
		$response->headers->set('X-Robots-Tag', 'noindex, nofollow');

		return $response;
	}

	private function requirePublicIntakeEnabled(): int
	{
		if (!$this->siteRegistry->hasCurrent() || null === $this->siteRegistry->getCurrent()->getId()) {
			throw new NotFoundHttpException('Not found.');
		}
		$site = $this->siteRegistry->getCurrent();
		$siteId = (int) $site->getId();
		if (
			!$this->activationChecker->isActiveForSite(PrivacyDsarBundle::PLUGIN_SLUG, $site) ||
			!$this->settings->isPublicIntakeEnabled($siteId)
		) {
			throw new NotFoundHttpException('Not found.');
		}

		return $siteId;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodeJson(Request $request): array
	{
		$raw = $request->getContent();
		if ('' === trim($raw)) {
			return [];
		}
		try {
			$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new BadRequestHttpException('Invalid JSON payload.', $e);
		}
		if (!\is_array($decoded)) {
			throw new BadRequestHttpException('JSON body must be an object.');
		}

		return $decoded;
	}
}
