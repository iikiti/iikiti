<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\Controller\Api\Internal;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\Firewall\RateLimit\FirewallRateLimitContext;
use iikiti\CMS\Security\Firewall\RateLimit\FirewallRateLimiterManager;
use iikiti\Extension\CspReporting\Entity\CspReport;
use iikiti\Extension\CspReporting\Service\CspOriginNormalizer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Accepts Content-Security-Policy violation reports from browsers in both legacy
 * CSP2 (`application/csp-report` / `csp-report` wrapper) and W3C Reporting API v1
 * (`application/reports+json` array) formats.
 *
 * Site scope is derived strictly from {@see SiteRegistry} (never from the client's
 * `document-uri` host) to prevent cross-tenant report spoofing.
 */
#[RequiresPlugin('iikiti-csp-reporting')]
#[Route('/api/internal/csp-reports', name: 'api_internal_csp_reports', methods: ['POST'])]
final class CspReportController extends AppController
{
	public const LIMIT = 30;
	public const WINDOW_SECONDS = 60;
	public const RATE_LIMIT_RULE_ID = 'core:csp-reports';
	public const MAX_PAYLOAD_BYTES = 32_768;
	public const MAX_BATCH_ITEMS = 20;

	public function __construct(
		protected \Symfony\Bundle\SecurityBundle\Security $security,
		protected \Psr\Container\ContainerInterface $container,
		private readonly FirewallRateLimiterManager $rateLimiter,
		private readonly EntityManagerInterface $entityManager,
	) {
		parent::__construct($security, $container);
	}

	public function __invoke(Request $request): JsonResponse
	{
		$ip = $request->getClientIp() ?? 'unknown';
		if ($this->isRateLimited($request, $ip)) {
			throw new TooManyRequestsHttpException(self::WINDOW_SECONDS, sprintf('CSP report rate limit exceeded. Retry after %d seconds.', self::WINDOW_SECONDS));
		}

		$rawContent = $request->getContent();
		if (strlen($rawContent) > self::MAX_PAYLOAD_BYTES) {
			return new JsonResponse(['error' => 'CSP report payload too large.'], 413);
		}

		$data = json_decode($rawContent, true);
		if (!is_array($data)) {
			return new JsonResponse(['error' => 'Invalid CSP report.'], 400);
		}

		$parsedReports = $this->extractReports($data);
		if (null === $parsedReports) {
			return new JsonResponse(['error' => 'Invalid CSP report.'], 400);
		}

		$siteId = SiteRegistry::hasCurrent() ? (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		$userAgent = $this->boundedString($request->headers->get('User-Agent'), 255);
		$boundedIp = $this->boundedString($ip, 64);

		$accepted = 0;
		$droppedNoise = 0;

		foreach ($parsedReports as $entry) {
			$report = $entry['body'];
			$format = $entry['format'];

			$blockedUri = $this->boundedString($report['blocked-uri'] ?? $report['blockedURL'] ?? null, 2048);
			if (CspOriginNormalizer::isNoiseBlockedUri($blockedUri)) {
				++$droppedNoise;
				continue;
			}

			$documentUri = $this->boundedString($report['document-uri'] ?? $report['documentURL'] ?? $entry['url'] ?? null, 2048);
			$effectiveDirective = $this->boundedString($report['effective-directive'] ?? $report['effectiveDirective'] ?? null, 255);
			$violatedDirective = $this->boundedString($report['violated-directive'] ?? $report['effectiveDirective'] ?? $effectiveDirective, 255);
			$blockedOrigin = CspOriginNormalizer::normalizeBlockedOrigin($blockedUri);
			$documentPath = CspOriginNormalizer::extractDocumentPath($documentUri);
			$fingerprint = CspOriginNormalizer::computeFingerprint(
				$siteId,
				$effectiveDirective ?? $violatedDirective,
				$blockedOrigin,
				$documentPath,
			);

			$entity = new CspReport();
			$entity->setSiteId($siteId);
			$entity->setClientIp($boundedIp);
			$entity->setUserAgent($userAgent);
			$entity->setDocumentUri($documentUri);
			$entity->setDocumentPath($documentPath);
			$entity->setReferrer($this->boundedString($report['referrer'] ?? null, 2048));
			$entity->setBlockedUri($blockedUri);
			$entity->setBlockedOrigin($blockedOrigin);
			$entity->setViolatedDirective($violatedDirective);
			$entity->setEffectiveDirective($effectiveDirective ?? $violatedDirective);
			$entity->setOriginalPolicy($this->boundedString($report['original-policy'] ?? $report['originalPolicy'] ?? null, 1024));
			$entity->setStatusCode($this->normalizedStatusCode($report['status-code'] ?? $report['statusCode'] ?? null));
			$entity->setReportFormat($format);
			$entity->setFingerprint($fingerprint);
			$entity->setReportBody($report);

			$this->entityManager->persist($entity);
			++$accepted;
		}

		if ($accepted > 0) {
			try {
				$this->entityManager->flush();
			} catch (\Throwable) {
				// Reports are best-effort; never break the browser's response.
			}
		}

		return new JsonResponse([
			'status' => 'ok',
			'accepted' => $accepted,
			'droppedNoise' => $droppedNoise,
		], 200);
	}

	/**
	 * @param array<mixed> $data
	 *
	 * @return list<array{format: string, url: ?string, body: array<string, mixed>}>|null
	 */
	private function extractReports(array $data): ?array
	{
		// W3C Reporting API v1 sends a JSON list of report envelopes.
		if (array_is_list($data)) {
			$reports = [];
			foreach (array_slice($data, 0, self::MAX_BATCH_ITEMS) as $item) {
				if (!is_array($item)) {
					continue;
				}
				$type = $item['type'] ?? null;
				if ('csp-violation' !== $type) {
					continue;
				}
				$body = $item['body'] ?? null;
				if (!is_array($body)) {
					continue;
				}
				$reports[] = [
					'format' => CspReport::FORMAT_REPORTING_API_V1,
					'url' => is_string($item['url'] ?? null) ? $item['url'] : null,
					'body' => $body,
				];
			}

			return $reports;
		}

		$report = $data['csp-report'] ?? $data;
		if (!is_array($report)) {
			return null;
		}

		return [
			[
				'format' => CspReport::FORMAT_CSP2,
				'url' => null,
				'body' => $report,
			],
		];
	}

	private function boundedString(mixed $value, int $maxLength): ?string
	{
		if (!is_string($value)) {
			return null;
		}

		$trimmed = trim($value);
		if ('' === $trimmed) {
			return null;
		}

		return mb_substr($trimmed, 0, $maxLength);
	}

	private function normalizedStatusCode(mixed $value): ?int
	{
		if (is_int($value)) {
			return $value >= 0 && $value <= 999 ? $value : null;
		}
		if (is_string($value) && ctype_digit($value)) {
			$code = (int) $value;

			return $code >= 0 && $code <= 999 ? $code : null;
		}

		return null;
	}

	/**
	 * Evaluates the shared `core:csp-reports` rule for this client. Fails open: a limiter
	 * outage must never drop browser reports.
	 */
	private function isRateLimited(Request $request, string $ip): bool
	{
		try {
			$decisions = $this->rateLimiter->evaluate(
				[self::cspRateLimitRule()],
				'pre_auth',
				new FirewallRateLimitContext(
					clientIp: $ip,
					method: $request->getMethod(),
					path: $request->getPathInfo(),
					routeGroup: 'api',
					authenticated: false,
				),
			);
		} catch (\Throwable) {
			return false;
		}

		foreach ($decisions as $decision) {
			if (!$decision->accepted) {
				return true;
			}
		}

		return false;
	}

	/** @return array<string,mixed> */
	private static function cspRateLimitRule(): array
	{
		return [
			'id' => self::RATE_LIMIT_RULE_ID,
			'name' => 'CSP report submissions',
			'enabled' => true,
			'priority' => 0,
			'inheritance' => 'required',
			'action' => 'throttle',
			'algorithm' => 'sliding_window',
			'limit' => self::LIMIT,
			'interval' => self::WINDOW_SECONDS,
			'keyBy' => 'ip',
			'match' => ['methods' => ['POST'], 'pathPrefix' => '', 'pathRegex' => null, 'routeGroup' => 'custom', 'authenticated' => 'any'],
		];
	}
}
