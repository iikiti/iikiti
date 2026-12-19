<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Web;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventTicketTier;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\StructuredData\EventsJsonLdBuilder;
use Symfony\Component\HttpFoundation\Request;

final readonly class EventsPageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private EventsJsonLdBuilder $jsonLdBuilder,
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
	) {
	}

	public function contribute(
		Request $request,
		?Site $site,
		?DbObject $object,
		Template $template,
		bool $editorMode,
		array $state,
	): ?PageRenderContribution {
		if ($editorMode) {
			return null;
		}

		$siteId = null !== $site ? (int) $site->getId() : 0;
		if ($siteId <= 0 || !$this->activationChecker->isActive(EventsBundle::PLUGIN_SLUG, (string) $siteId)) {
			return null;
		}

		$headHtml = [];

		// Always load progressive-enhancement frontend widget bundle on pages with event blocks or Event objects.
		$serializedState = json_encode($state['blocks'] ?? $state['content'] ?? null);
		$hasWidget = $object instanceof Event ||
			(is_string($serializedState) && (
				str_contains($serializedState, 'events_calendar') ||
				str_contains($serializedState, 'event_card') ||
				str_contains($serializedState, 'event_ticket_widget') ||
				str_contains($serializedState, 'resource_booking_widget')
			));
		if ($hasWidget) {
			$headHtml[] = '<script type="module" src="/plugins/iikiti-events/dist/events-frontend.js"></script>';
		}

		if ($object instanceof Event) {
			// De-duplicate when an explicit `schema_type === 'event'` override is already configured.
			$schemaType = $object->getProperties()->get('schema_type')?->getValue();
			if (!is_string($schemaType) || 'event' !== strtolower(trim($schemaType))) {
				/** @var list<EventTicketTier> $tiers */
				$tiers = $this->entityManager->getRepository(EventTicketTier::class)->findBy([
					'siteId' => $object->getSiteId(),
					'eventId' => $object->getId(),
					'enabled' => true,
				]);

				$canonicalUrl = $request->getSchemeAndHttpHost().$request->getPathInfo();
				$node = $this->jsonLdBuilder->buildEventNode($object, $canonicalUrl, null, $tiers);
				$headHtml[] = '<script type="application/ld+json">'.$this->jsonLdBuilder->encode($node).'</script>';
			}
		}

		if ([] === $headHtml) {
			return null;
		}

		return new PageRenderContribution(headHtml: $headHtml);
	}
}
