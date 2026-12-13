<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Controller;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Telemetry\Api\TelemetryAdminApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/telemetry')]
#[IsGranted('ROLE_ADMIN')]
#[RequiresPlugin('iikiti-telemetry')]
final class TelemetryAdminApiController extends AbstractController
{
	public function __construct(
		private readonly TelemetryAdminApi $api,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
		private readonly ?Security $security = null,
	) {
	}

	#[Route('/status', name: 'api_admin_telemetry_status', methods: ['GET'])]
	public function status(): JsonResponse
	{
		$this->requireGlobalAdmin();

		return new JsonResponse($this->api->getStatus());
	}

	#[Route('/settings', name: 'api_admin_telemetry_settings_get', methods: ['GET'])]
	public function getSettings(): JsonResponse
	{
		$this->requireGlobalAdmin();

		return new JsonResponse($this->api->getSettings());
	}

	#[Route('/settings', name: 'api_admin_telemetry_settings_put', methods: ['PUT'])]
	public function updateSettings(Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		try {
			$decoded = json_decode($request->getContent(), true, 16, \JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return new JsonResponse(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		if (!is_array($decoded) || array_is_list($decoded)) {
			return new JsonResponse(['error' => 'Payload must be a JSON object.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			return new JsonResponse($this->api->updateSettings($decoded));
		} catch (\InvalidArgumentException $exception) {
			return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	#[Route('/report-preview', name: 'api_admin_telemetry_report_preview', methods: ['GET'])]
	public function reportPreview(): JsonResponse
	{
		$this->requireGlobalAdmin();

		return new JsonResponse($this->api->getReportPreview());
	}

	private function requireGlobalAdmin(): void
	{
		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Only global administrators can access global telemetry settings.');
		}
	}
}
