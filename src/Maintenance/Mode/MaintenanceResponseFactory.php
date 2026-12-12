<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Mode;

use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Builds branded HTML or JSON 503 Service Unavailable responses for Maintenance / Read-Only Mode.
 */
final readonly class MaintenanceResponseFactory
{
	public function __construct(
		private Environment $twig,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
	) {
	}

	public function create(Request $request, MaintenanceDecision $decision, ?\DateTimeImmutable $now = null): Response
	{
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$policy = $decision->policy;
		$retryAfter = $policy->computeRetryAfterSeconds($now);

		$headers = [
			'Retry-After' => (string) $retryAfter,
			'Cache-Control' => 'no-store, no-cache, must-revalidate',
			'X-Robots-Tag' => 'noindex, nofollow',
			'X-Iikiti-Maintenance' => $decision->mode->value,
		];

		if ($this->wantsJson($request)) {
			return new JsonResponse([
				'error' => 'service_unavailable',
				'mode' => $decision->mode->value,
				'scope' => $decision->scope,
				'title' => $policy->effectiveTitle(),
				'message' => $policy->effectiveMessage(),
				'retryAfter' => $retryAfter,
				'estimatedEndAt' => $policy->estimatedEndAt?->format(\DateTimeInterface::ATOM),
			], Response::HTTP_SERVICE_UNAVAILABLE, $headers);
		}

		$allowedSchemes = 'prod' === $this->environment ? ['https'] : ['https', 'http'];
		$logoUrl = null !== $policy->logoUrl ?
			UriHelper::sanitizeWebUrl($policy->logoUrl, $allowedSchemes, allowRootRelative: true) :
			null;

		$futureEndAt = (null !== $policy->estimatedEndAt && $policy->estimatedEndAt > $now) ? $policy->estimatedEndAt : null;

		$html = $this->twig->render('maintenance/503.html.twig', [
			'mode' => $decision->mode->value,
			'scope' => $decision->scope,
			'brandName' => $decision->brandName ?? 'System',
			'title' => $policy->effectiveTitle(),
			'message' => $policy->effectiveMessage(),
			'retryAfterSeconds' => $retryAfter,
			'estimatedEndAt' => $futureEndAt,
			'logoUrl' => $logoUrl,
		]);

		return new Response($html, Response::HTTP_SERVICE_UNAVAILABLE, array_merge($headers, [
			'Content-Type' => 'text/html; charset=UTF-8',
		]));
	}

	private function wantsJson(Request $request): bool
	{
		$path = $request->getPathInfo();
		if ('/api' === $path || str_starts_with($path, '/api/')) {
			return true;
		}

		$accept = strtolower($request->headers->get('Accept', ''));
		if (str_contains($accept, 'application/json') || str_contains($accept, 'application/ld+json') || str_contains($accept, 'application/problem+json')) {
			return true;
		}

		return 'json' === $request->getRequestFormat('');
	}
}
