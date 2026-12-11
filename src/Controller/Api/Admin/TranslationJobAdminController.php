<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Content\Translation\TranslationJobService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[Route('/api/admin/translation-jobs')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class TranslationJobAdminController extends AppController
{
	#[Route('', name: 'api_admin_translation_jobs_list', methods: ['GET'])]
	public function list(Request $request, TranslationJobService $service): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site) {
			return $this->json(['error' => 'A site context is required.'], Response::HTTP_BAD_REQUEST);
		}

		$status = $request->query->get('status');
		$status = is_string($status) && '' !== trim($status) ? trim($status) : null;
		$targetLocale = $request->query->get('targetLocale');
		$targetLocale = is_string($targetLocale) && '' !== trim($targetLocale) ? trim($targetLocale) : null;
		$limitRaw = $request->query->get('limit', '100');
		$offsetRaw = $request->query->get('offset', '0');
		$limit = ctype_digit($limitRaw) ? max(1, min(200, (int) $limitRaw)) : 100;
		$offset = ctype_digit($offsetRaw) ? max(0, (int) $offsetRaw) : 0;

		try {
			return $this->json($service->listJobs($site, $user, $status, $targetLocale, $limit, $offset));
		} catch (HttpExceptionInterface $e) {
			return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
		}
	}

	#[Route('/{id}/cancel', name: 'api_admin_translation_jobs_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function cancel(int $id, TranslationJobService $service): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site) {
			return $this->json(['error' => 'A site context is required.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			return $this->json($service->cancelJob($id, $site, $user));
		} catch (HttpExceptionInterface $e) {
			return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
		}
	}
}
