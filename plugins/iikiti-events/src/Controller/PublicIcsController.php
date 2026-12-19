<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Repository\EventRepository;
use iikiti\Extension\Events\Service\IcsCalendarBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EventsBundle::PLUGIN_SLUG)]
final class PublicIcsController extends AbstractController
{
	public function __construct(
		private readonly EventRepository $eventRepository,
		private readonly EntityManagerInterface $entityManager,
		private readonly IcsCalendarBuilder $icsBuilder,
		private readonly PublishedContentContext $publishedContext,
	) {
	}

	#[Route('/events/calendar.ics', name: 'events_public_calendar_ics', methods: ['GET'])]
	public function siteFeed(Request $request): Response
	{
		$siteId = $this->requireSiteId();
		$host = $request->getHost();

		$ics = $this->publishedContext->runLiveOnly(function () use ($siteId, $host, $request): string {
			$events = $this->eventRepository->findUpcomingForSite($siteId, 100);
			$vevents = [];
			foreach ($events as $event) {
				$start = $event->getStartAt();
				$end = $event->getEndAt();
				if (null === $start || null === $end) {
					continue;
				}
				$vevents[] = [
					'uid' => sprintf('event-%d-master@%s', $event->getId() ?? 0, $host),
					'summary' => $event->getTitle(),
					'startAtUtc' => $start,
					'endAtUtc' => $end,
					'description' => $event->getDescription(),
					'location' => $event->getVenueName() ?? $event->getOnlineUrl() ?? '',
					'url' => $request->getSchemeAndHttpHost().'/events/'.($event->getSlug() ?? ''),
					'status' => $event->getStatus(),
					'rrule' => $event->getRrule(),
				];
			}

			return $this->icsBuilder->buildCalendar('-//iikiti CMS//Events//EN', $vevents, 'PUBLISH', 'Events Calendar');
		});

		$response = new Response($ics, 200, [
			'Content-Type' => 'text/calendar; charset=utf-8',
			'Content-Disposition' => 'inline; filename="calendar.ics"',
			'Cache-Control' => 'public, max-age=300',
			'Vary' => 'Host',
		]);
		$response->setEtag(hash('sha256', $ics));

		return $response;
	}

	#[Route('/events/{slug}.ics', name: 'events_public_event_ics', methods: ['GET'])]
	public function eventDownload(string $slug, Request $request): Response
	{
		$siteId = $this->requireSiteId();
		$event = $this->publishedContext->runLiveOnly(fn () => $this->eventRepository->findBySiteAndSlug($siteId, $slug));
		if (null === $event) {
			throw $this->createNotFoundException('Event not found.');
		}

		$ics = $this->icsBuilder->buildForEvent(
			$event,
			$request->getHost(),
			null,
			$request->getSchemeAndHttpHost().'/events/'.$event->getSlug(),
		);
		$safeSlug = preg_replace('/[^a-z0-9_-]/i', '-', $slug);

		return new Response($ics, 200, [
			'Content-Type' => 'text/calendar; charset=utf-8',
			'Content-Disposition' => sprintf('attachment; filename="%s.ics"', null !== $safeSlug && '' !== $safeSlug ? $safeSlug : 'event'),
		]);
	}

	#[Route('/events/{slug}/occurrences/{key}.ics', name: 'events_public_occurrence_ics', methods: ['GET'])]
	public function occurrenceDownload(string $slug, string $key, Request $request): Response
	{
		$siteId = $this->requireSiteId();
		$event = $this->publishedContext->runLiveOnly(fn () => $this->eventRepository->findBySiteAndSlug($siteId, $slug));
		if (null === $event) {
			throw $this->createNotFoundException('Event not found.');
		}

		/** @var EventOccurrence|null $occ */
		$occ = $this->entityManager->getRepository(EventOccurrence::class)->findOneBy([
			'siteId' => $siteId,
			'eventId' => $event->getId(),
			'occurrenceKey' => $key,
		]);
		if (null === $occ) {
			throw $this->createNotFoundException('Occurrence not found.');
		}

		$ics = $this->icsBuilder->buildForEvent(
			$event,
			$request->getHost(),
			$occ,
			$request->getSchemeAndHttpHost().'/events/'.$event->getSlug(),
		);
		$safeSlug = preg_replace('/[^a-z0-9_-]/i', '-', $slug);
		$safeKey = preg_replace('/[^a-z0-9_-]/i', '', $key);

		return new Response($ics, 200, [
			'Content-Type' => 'text/calendar; charset=utf-8',
			'Content-Disposition' => sprintf(
				'attachment; filename="%s-%s.ics"',
				null !== $safeSlug && '' !== $safeSlug ? $safeSlug : 'event',
				null !== $safeKey && '' !== $safeKey ? $safeKey : 'occ',
			),
		]);
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException('Site context is required.');
		}
		$siteId = (int) SiteRegistry::getCurrent()->getId();
		if ($siteId <= 0) {
			throw $this->createNotFoundException('Valid site context is required.');
		}

		return $siteId;
	}
}
