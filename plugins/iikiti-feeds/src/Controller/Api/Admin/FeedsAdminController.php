<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Feeds\Entity\FeedDefinition;
use iikiti\Extension\Feeds\Entity\PodcastShow;
use iikiti\Extension\Feeds\Repository\FeedDefinitionRepository;
use iikiti\Extension\Feeds\Repository\PodcastShowRepository;
use iikiti\Extension\Feeds\Service\PodcastFeedGenerator;
use iikiti\Extension\Feeds\Web\FeedsPageRenderContributor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(FeedsPageRenderContributor::PLUGIN_SLUG)]
#[IsGranted('ROLE_EDITOR')]
#[Route('/api/admin/feeds')]
final readonly class FeedsAdminController
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private FeedDefinitionRepository $feeds,
		private PodcastShowRepository $podcasts,
		private PodcastFeedGenerator $podcastGenerator,
		private AuditRecorder $audit,
	) {
	}

	#[Route('', name: 'api_admin_feeds_index', methods: ['GET'])]
	public function index(): JsonResponse
	{
		$site = $this->currentSite();
		if (null === $site) {
			return new JsonResponse(['error' => 'No active site context.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		return new JsonResponse([
			'feeds' => array_map(static fn (FeedDefinition $f): array => $f->toArray(), $this->feeds->findForSite($siteId)),
			'podcasts' => array_map(fn (PodcastShow $s): array => [
				...$s->toArray(),
				'validationIssues' => $this->podcastGenerator->validateShow($s, []),
			], $this->podcasts->findForSite($siteId)),
		]);
	}

	#[Route('/feeds', name: 'api_admin_feeds_create', methods: ['POST'])]
	public function createFeed(Request $request): JsonResponse
	{
		$site = $this->currentSite();
		if (null === $site) {
			return new JsonResponse(['error' => 'No active site context.'], Response::HTTP_BAD_REQUEST);
		}
		$data = $this->decodeJson($request);
		$slug = strtolower(trim((string) ($data['slug'] ?? '')));
		$title = trim((string) ($data['title'] ?? ''));
		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug) || '' === $title) {
			return new JsonResponse(['error' => 'Valid slug and title are required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		if (null !== $this->feeds->findBySlugForSite((int) $site->getId(), $slug)) {
			return new JsonResponse(['error' => 'A feed with that slug already exists.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$feed = new FeedDefinition();
		$feed->setSiteId((int) $site->getId());
		$feed->setSlug($slug);
		$feed->setFeedTitle($title);
		$feed->setDescription(trim((string) ($data['description'] ?? '')));
		$feed->setFormat((string) ($data['format'] ?? 'rss2'));
		$feed->setMaxItems((int) ($data['maxItems'] ?? 25));
		$lang = trim((string) ($data['language'] ?? 'en'));
		$feed->setLanguage('' !== $lang ? $lang : 'en');
		$feed->setAutodiscover((bool) ($data['autodiscover'] ?? true));
		$feed->setEnabled((bool) ($data['enabled'] ?? true));

		$this->entityManager->persist($feed);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'feed_created',
			summary: sprintf('Created feed "%s".', $feed->getFeedTitle()),
			objectType: 'feed_definition',
			objectId: (int) ($feed->getId() ?? 0),
			siteId: (int) $site->getId(),
		);

		return new JsonResponse($feed->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/feeds/{id<\d+>}', name: 'api_admin_feeds_delete', methods: ['DELETE'])]
	public function deleteFeed(int $id): JsonResponse
	{
		$site = $this->currentSite();
		if (null === $site) {
			return new JsonResponse(['error' => 'No active site context.'], Response::HTTP_BAD_REQUEST);
		}
		$feed = $this->feeds->find($id);
		if (!$feed instanceof FeedDefinition || (int) $feed->getSiteId() !== (int) $site->getId()) {
			return new JsonResponse(['error' => 'Feed not found.'], Response::HTTP_NOT_FOUND);
		}

		$title = $feed->getFeedTitle();
		$this->entityManager->remove($feed);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'feed_deleted',
			summary: sprintf('Deleted feed "%s".', $title),
			objectType: 'feed_definition',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return new JsonResponse(['deleted' => true]);
	}

	#[Route('/podcasts', name: 'api_admin_podcasts_create', methods: ['POST'])]
	public function createPodcast(Request $request): JsonResponse
	{
		$site = $this->currentSite();
		if (null === $site) {
			return new JsonResponse(['error' => 'No active site context.'], Response::HTTP_BAD_REQUEST);
		}
		$data = $this->decodeJson($request);
		$slug = strtolower(trim((string) ($data['slug'] ?? '')));
		$title = trim((string) ($data['title'] ?? ''));
		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug) || '' === $title) {
			return new JsonResponse(['error' => 'Valid slug and title are required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$artworkUrl = trim((string) ($data['artworkUrl'] ?? ''));
		if ('' !== $artworkUrl && null === UriHelper::parseAbsoluteAuthorityUrl($artworkUrl, ['http', 'https'], allowCredentials: false)) {
			return new JsonResponse(['error' => 'Artwork URL must be a valid http(s) URL.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$show = new PodcastShow();
		$show->setSiteId((int) $site->getId());
		$show->setSlug($slug);
		$show->setShowTitle($title);
		$show->setDescription(trim((string) ($data['description'] ?? '')));
		$show->setAuthor(trim((string) ($data['author'] ?? '')));
		$show->setOwnerName(trim((string) ($data['ownerName'] ?? '')));
		$show->setOwnerEmail(trim((string) ($data['ownerEmail'] ?? '')));
		$show->setArtworkUrl($artworkUrl);
		$show->setCategories(is_array($data['categories'] ?? null) ? array_values(array_filter($data['categories'], 'is_string')) : []);
		$show->setExplicit((bool) ($data['explicit'] ?? false));
		$show->setShowType((string) ($data['showType'] ?? 'episodic'));
		$show->setLocked((bool) ($data['locked'] ?? false));
		$show->setEnabled((bool) ($data['enabled'] ?? true));

		$this->entityManager->persist($show);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'podcast_created',
			summary: sprintf('Created podcast show "%s".', $show->getShowTitle()),
			objectType: 'podcast_show',
			objectId: (int) ($show->getId() ?? 0),
			siteId: (int) $site->getId(),
		);

		return new JsonResponse($show->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/podcasts/{id<\d+>}', name: 'api_admin_podcasts_delete', methods: ['DELETE'])]
	public function deletePodcast(int $id): JsonResponse
	{
		$site = $this->currentSite();
		if (null === $site) {
			return new JsonResponse(['error' => 'No active site context.'], Response::HTTP_BAD_REQUEST);
		}
		$show = $this->podcasts->find($id);
		if (!$show instanceof PodcastShow || (int) $show->getSiteId() !== (int) $site->getId()) {
			return new JsonResponse(['error' => 'Podcast show not found.'], Response::HTTP_NOT_FOUND);
		}

		$title = $show->getShowTitle();
		$this->entityManager->remove($show);
		$this->entityManager->flush();

		$this->audit->record(
			action: 'podcast_deleted',
			summary: sprintf('Deleted podcast show "%s".', $title),
			objectType: 'podcast_show',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return new JsonResponse(['deleted' => true]);
	}

	private function currentSite(): ?Site
	{
		return SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
	}

	/** @return array<string, mixed> */
	private function decodeJson(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
