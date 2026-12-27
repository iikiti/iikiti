<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Controller\Api\Member;

use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\Extension\Directory\Entity\DirectorySubmissionLink;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use iikiti\Extension\Directory\Repository\DirectorySubmissionLinkRepository;
use iikiti\Extension\Directory\Repository\DirectorySubmissionProfileRepository;
use iikiti\Extension\Directory\Service\DirectoryOwnerEditService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-directory')]
#[Route('/api/directory/member/entries')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class DirectoryMemberController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly CustomContentEntryRepository $entries,
		private readonly DirectorySubmissionLinkRepository $links,
		private readonly DirectorySubmissionProfileRepository $profiles,
		private readonly DirectoryOwnerEditService $editService,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_directory_member_entries_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->privateJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) SiteRegistry::getCurrent()->getId();

		// DbObject maps `created_date` (not `createdDate`).
		$rows = $this->entries->findBy(
			['site' => $siteId, 'creator_id' => (int) $user->getId()],
			['created_date' => 'DESC'],
			100,
		);
		if ([] === $rows) {
			return $this->privateJson(['entries' => []]);
		}

		// Batch-load directory submission links in a single query to avoid N+1s
		// and restrict the response strictly to directory-linked entries.
		$entryIds = array_map(static fn (CustomContentEntry $e): int => (int) $e->getId(), $rows);
		$linkRows = $this->links->findBy(['siteId' => $siteId, 'entryId' => $entryIds]);
		$linksByEntryId = [];
		foreach ($linkRows as $link) {
			$linksByEntryId[$link->getEntryId()] = $link;
		}

		$items = [];
		foreach ($rows as $entry) {
			$entryId = (int) $entry->getId();
			$link = $linksByEntryId[$entryId] ?? null;
			if (!$link instanceof DirectorySubmissionLink) {
				continue;
			}
			$items[] = [
				'id' => $entryId,
				'title' => $entry->getTitle(),
				'contentTypeSlug' => $entry->getContentTypeSlug(),
				'publishState' => $entry->getPublishState() ?? 'draft',
				'hasPendingEdit' => $link->hasPendingEdit(),
			];
		}

		return $this->privateJson(['entries' => $items]);
	}

	#[Route('/{id}', name: 'api_directory_member_entries_patch', methods: ['PATCH'], requirements: ['id' => '\d+'])]
	public function patch(int $id, Request $request): JsonResponse
	{
		if ('cross-site' === strtolower($request->headers->get('Sec-Fetch-Site', ''))) {
			return $this->privateJson(['error' => 'Cross-site requests are forbidden.'], Response::HTTP_FORBIDDEN);
		}
		if (!str_contains(strtolower($request->headers->get('Content-Type', '')), 'application/json')) {
			return $this->privateJson(['error' => 'Content-Type must be application/json.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
		}
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->privateJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) SiteRegistry::getCurrent()->getId();
		$entry = $this->entries->find($id);
		if (!$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId || (int) $entry->getCreatorId() !== (int) $user->getId()) {
			return $this->privateJson(['error' => 'Entry not found.'], Response::HTTP_NOT_FOUND);
		}

		$link = $this->links->findBySiteAndEntryId($siteId, $id);
		$profile = $link instanceof DirectorySubmissionLink ?
			$this->profiles->findOneBy(['id' => $link->getProfileId(), 'siteId' => $siteId]) :
			null;
		if (!$profile instanceof DirectorySubmissionProfile) {
			return $this->privateJson(['error' => 'Submission profile not found for this entry.'], Response::HTTP_NOT_FOUND);
		}

		$decoded = json_decode($request->getContent(), true);
		if (!is_array($decoded)) {
			return $this->privateJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$result = $this->editService->applyOwnerEdit($profile, $siteId, $id, $decoded, actorType: 'user');

		return $this->privateJson($result);
	}

	/** @param array<string,mixed> $data */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');

		return $response;
	}
}
