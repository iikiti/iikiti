<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Controller;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\Feeds\Repository\FeedDefinitionRepository;
use iikiti\Extension\Feeds\Repository\PodcastShowRepository;
use iikiti\Extension\Feeds\Service\AtomFeedGenerator;
use iikiti\Extension\Feeds\Service\PodcastFeedGenerator;
use iikiti\Extension\Feeds\Service\RssFeedGenerator;
use iikiti\Extension\Feeds\Web\FeedsPageRenderContributor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves fixed-prefix public RSS 2.0, Atom 1.0, and Podcast RSS feeds with
 * intranet fail-closed enforcement and validated site-domain origin resolution.
 */
#[AsController]
#[RequiresPlugin(FeedsPageRenderContributor::PLUGIN_SLUG)]
final readonly class PublicFeedsController
{
	public function __construct(
		private FeedDefinitionRepository $feeds,
		private PodcastShowRepository $podcasts,
		private PageRepository $pages,
		private RssFeedGenerator $rssGenerator,
		private AtomFeedGenerator $atomGenerator,
		private PodcastFeedGenerator $podcastGenerator,
	) {
	}

	#[Route('/feed.xml', name: 'public_feed_rss', methods: ['GET', 'HEAD'])]
	public function defaultRss(Request $request): Response
	{
		$site = $this->requirePublicSite();
		$origin = $this->validatedOrigin($site, $request);
		$siteTitle = $this->siteTitle($site);
		$items = $this->loadPublishedPageItems((int) ($site->getId() ?? 0), $origin, 25);
		$xml = $this->rssGenerator->generate($siteTitle, $origin.'/', $origin.'/feed.xml', $siteTitle.' RSS Feed', 'en', $items);

		return $this->xmlResponse($xml, 'application/rss+xml; charset=UTF-8');
	}

	#[Route('/atom.xml', name: 'public_feed_atom', methods: ['GET', 'HEAD'])]
	public function defaultAtom(Request $request): Response
	{
		$site = $this->requirePublicSite();
		$origin = $this->validatedOrigin($site, $request);
		$siteTitle = $this->siteTitle($site);
		$entries = array_map(
			static fn (array $item): array => [
				'title' => $item['title'],
				'link' => $item['link'],
				'summary' => $item['description'],
			],
			$this->loadPublishedPageItems((int) ($site->getId() ?? 0), $origin, 25),
		);
		$xml = $this->atomGenerator->generate($siteTitle, $origin.'/', $origin.'/atom.xml', $siteTitle.' Atom Feed', $entries);

		return $this->xmlResponse($xml, 'application/atom+xml; charset=UTF-8');
	}

	#[Route('/feeds/{slug<[a-z0-9][a-z0-9_-]{0,63}>}.xml', name: 'public_feed_named', methods: ['GET', 'HEAD'])]
	public function namedFeed(string $slug, Request $request): Response
	{
		$site = $this->requirePublicSite();
		$siteId = (int) ($site->getId() ?? 0);
		$feed = $siteId > 0 ? $this->feeds->findBySlugForSite($siteId, $slug) : null;
		if (null === $feed || !$feed->isEnabled()) {
			throw new NotFoundHttpException('Feed not found.');
		}

		$origin = $this->validatedOrigin($site, $request);
		$selfUrl = $origin.'/feeds/'.$feed->getSlug().'.xml';
		$items = $this->loadPublishedPageItems($siteId, $origin, $feed->getMaxItems());

		if ('atom' === $feed->getFormat()) {
			$entries = array_map(
				static fn (array $item): array => [
					'title' => $item['title'],
					'link' => $item['link'],
					'summary' => $item['description'],
				],
				$items,
			);
			$xml = $this->atomGenerator->generate($feed->getFeedTitle(), $origin.'/', $selfUrl, $feed->getDescription(), $entries);

			return $this->xmlResponse($xml, 'application/atom+xml; charset=UTF-8');
		}

		$xml = $this->rssGenerator->generate($feed->getFeedTitle(), $origin.'/', $selfUrl, $feed->getDescription(), $feed->getLanguage(), $items);

		return $this->xmlResponse($xml, 'application/rss+xml; charset=UTF-8');
	}

	#[Route('/podcasts/{slug<[a-z0-9][a-z0-9_-]{0,63}>}.xml', name: 'public_podcast_show', methods: ['GET', 'HEAD'])]
	public function podcastShow(string $slug, Request $request): Response
	{
		$site = $this->requirePublicSite();
		$siteId = (int) ($site->getId() ?? 0);
		$show = $siteId > 0 ? $this->podcasts->findBySlugForSite($siteId, $slug) : null;
		if (null === $show || !$show->isEnabled()) {
			throw new NotFoundHttpException('Podcast show not found.');
		}

		$origin = $this->validatedOrigin($site, $request);
		$selfUrl = $origin.'/podcasts/'.$show->getSlug().'.xml';
		$xml = $this->podcastGenerator->generate($show, $origin.'/', $selfUrl, []);

		return $this->xmlResponse($xml, 'application/rss+xml; charset=UTF-8');
	}

	private function requirePublicSite(): Site
	{
		if (!SiteRegistry::hasCurrent()) {
			throw new NotFoundHttpException('Site not found.');
		}
		$site = SiteRegistry::getCurrent();
		if (IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			throw new NotFoundHttpException('Public feeds are disabled on intranet sites.');
		}

		return $site;
	}

	private function validatedOrigin(Site $site, Request $request): string
	{
		$scheme = $request->isSecure() ? 'https' : 'http';
		$domain = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
		if (is_string($domain) && '' !== trim($domain) && UriHelper::isValidHost(trim($domain))) {
			return $scheme.'://'.strtolower(trim($domain));
		}

		return $request->getSchemeAndHttpHost();
	}

	private function siteTitle(Site $site): string
	{
		$name = $site->getProperties()->get('name')?->getValue();
		if (is_string($name) && '' !== trim($name)) {
			return trim($name);
		}
		$title = $site->getProperties()->get('title')?->getValue();

		return is_string($title) && '' !== trim($title) ? trim($title) : 'Site';
	}

	/**
	 * @return list<array{title:string,link:string,description:string}>
	 */
	private function loadPublishedPageItems(int $siteId, string $origin, int $limit): array
	{
		if ($siteId < 1) {
			return [];
		}
		$batch = $this->pages->findPublicDiscoveryBatchForSite($siteId, 0, $limit, true, false);
		$items = [];
		foreach ($batch as $row) {
			$path = $row['path'];
			if (!is_string($path) || '' === trim($path)) {
				continue;
			}
			$settings = $row['settings'];
			if ('noindex' === ($settings['iikiti_content_optimization_robots_index'] ?? null)) {
				continue;
			}
			$rawTitle = $row['title'];
			$title = is_string($rawTitle) && '' !== trim($rawTitle) ? trim($rawTitle) : $path;
			$desc = is_string($settings['iikiti_content_optimization_description'] ?? null) ?
				trim($settings['iikiti_content_optimization_description']) :
				'';
			$items[] = [
				'title' => $title,
				'link' => $origin.'/'.ltrim($path, '/'),
				'description' => $desc,
			];
		}

		return $items;
	}

	private function xmlResponse(string $xml, string $contentType): Response
	{
		return new Response($xml, Response::HTTP_OK, [
			'Content-Type' => $contentType,
			'Cache-Control' => 'public, max-age=300',
			'Vary' => 'X-Forwarded-Proto',
		]);
	}
}
