<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Controller\Api;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\ConsentManagement\Service\ConsentService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Stateless API consent endpoints (`/api/privacy/*`) for headless/token clients.
 */
#[AsController]
#[RequiresPlugin('consent-management')]
final class ConsentController extends AbstractController
{
	public function __construct(private readonly ConsentService $service)
	{
	}

	#[Route('/api/privacy/bootstrap', name: 'api_privacy_bootstrap', methods: ['GET'])]
	public function bootstrap(Request $request): JsonResponse
	{
		return $this->noStoreJson($this->service->getBootstrapPayload($request, $this->site()));
	}

	#[Route('/api/privacy/consent', name: 'api_privacy_consent', methods: ['GET'])]
	public function get(Request $request): JsonResponse
	{
		return $this->noStoreJson($this->service->getState($request, $this->site()));
	}

	#[Route('/api/privacy/consent', name: 'api_privacy_consent_record', methods: ['POST'])]
	public function record(Request $request): JsonResponse
	{
		$ct = strtolower($request->headers->get('Content-Type') ?? '');
		if (!str_starts_with($ct, 'application/json')) {
			return $this->noStoreJson(['error' => 'Content-Type: application/json is required.'], JsonResponse::HTTP_UNSUPPORTED_MEDIA_TYPE);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON body.'], JsonResponse::HTTP_BAD_REQUEST);
		}

		// Stateless API endpoint does not set browser cookies (use /_privacy/consent for browsers).
		return $this->noStoreJson($this->service->record($data, $request, $this->site()));
	}

	#[Route('/api/privacy/consent', name: 'api_privacy_consent_delete', methods: ['DELETE'])]
	public function withdraw(Request $request): JsonResponse
	{
		return $this->noStoreJson($this->service->withdraw($request, $this->site()));
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function noStoreJson(array $data, int $status = JsonResponse::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	private function site(): Site
	{
		if (!SiteRegistry::hasCurrent()) {
			throw new NotFoundHttpException('No site.');
		}

		return SiteRegistry::getCurrent();
	}
}
