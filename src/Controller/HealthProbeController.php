<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller;

use iikiti\CMS\Maintenance\Health\HealthProbeService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class HealthProbeController
{
	public function __construct(
		private HealthProbeService $probes,
	) {
	}

	#[Route('/healthz', name: 'ops_healthz', methods: ['GET'])]
	public function liveness(): JsonResponse
	{
		return new JsonResponse(
			$this->probes->liveness(),
			Response::HTTP_OK,
			['Cache-Control' => 'no-store'],
		);
	}

	#[Route('/readyz', name: 'ops_readyz', methods: ['GET'])]
	public function readiness(Request $request): JsonResponse
	{
		$rawVerbose = $request->query->getString('verbose');
		$wantsVerbose = '1' === $rawVerbose || 'true' === strtolower($rawVerbose);
		$verbose = $wantsVerbose && $this->probes->isVerboseAuthorized($request);

		$result = $this->probes->readiness($verbose);

		return new JsonResponse(
			$result['payload'],
			$result['healthy'] ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
			['Cache-Control' => 'no-store'],
		);
	}
}
