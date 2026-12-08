<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\Filter\PublishedObjectFilter;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\RouteContextClassifier;
use iikiti\CMS\Web\BlockEditor\FrontendConfigProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sets the per-request {@see PublishedContentContext} mode and synchronizes
 * Doctrine's {@see PublishedObjectFilter} on every HTTP request.
 *
 * - Admin, editor, content management, and authenticated `?edit` requests default
 *   to `unfiltered` (authorization is still enforced per-object/per-state).
 * - Public storefront and public render API requests default to `live`.
 */
final readonly class PublishedFilterRequestSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private PublishedContentContext $context,
		private EntityManagerInterface $entityManager,
		private Security $security,
		private FrontendConfigProvider $frontendConfig,
		private ?RouteContextClassifier $routeClassifier = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		// Run after RouterListener and FirewallListener (priority 8) so route & user are known.
		return [
			KernelEvents::REQUEST => ['onKernelRequest', 0],
		];
	}

	public function onKernelRequest(RequestEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$this->context->setSyncCallback(fn (PublishedContentContext $ctx) => $this->syncDoctrineFilter($ctx));

		$request = $event->getRequest();
		$path = $request->getPathInfo();

		if (
			$this->matchesPathPrefix($path, '/admin') ||
			$this->matchesPathPrefix($path, '/api/admin') ||
			$this->matchesPathPrefix($path, '/api/editor') ||
			$this->matchesPathPrefix($path, '/api/content') ||
			$this->matchesPathPrefix($path, '/api/internal') ||
			$this->matchesPathPrefix($path, '/_profiler') ||
			$this->matchesPathPrefix($path, '/_wdt') ||
			$this->matchesPathPrefix($path, '/_editor')
		) {
			$this->context->setUnfiltered();

			return;
		}

		$user = $this->security->getUser();
		if ($request->query->has('edit') && $user instanceof User && $this->frontendConfig->canEdit($user)) {
			$this->context->setUnfiltered();

			return;
		}

		$classifier = $this->routeClassifier ?? new RouteContextClassifier();
		$routeName = $request->attributes->get('_route');
		$routeName = is_string($routeName) ? $routeName : null;
		if ($classifier->matchesPublicRenderOrAssetRoute($routeName) || str_starts_with($path, '/api/public/')) {
			$this->context->setLive();

			return;
		}

		if (str_starts_with($path, '/api/')) {
			if ($user instanceof User && $this->frontendConfig->canEdit($user)) {
				$this->context->setUnfiltered();
			} else {
				$this->context->setLive();
			}

			return;
		}

		$this->context->setLive();
	}

	public function syncDoctrineFilter(PublishedContentContext $context): void
	{
		$filters = $this->entityManager->getFilters();
		if (null === $this->entityManager->getConfiguration()->getFilterClassName(PublishedObjectFilter::FILTER_NAME)) {
			return;
		}

		if ($context->isUnfiltered()) {
			if ($filters->isEnabled(PublishedObjectFilter::FILTER_NAME)) {
				$filters->disable(PublishedObjectFilter::FILTER_NAME);
			}

			return;
		}

		$filter = $filters->isEnabled(PublishedObjectFilter::FILTER_NAME) ?
			$filters->getFilter(PublishedObjectFilter::FILTER_NAME) :
			$filters->enable(PublishedObjectFilter::FILTER_NAME);

		if ($context->isAsOf() && null !== ($asOf = $context->getAsOf())) {
			$filter->setParameter('published_at', $asOf->format('Y-m-d H:i:sP'));
		} elseif ($context->isReleasePreview()) {
			$filters->disable(PublishedObjectFilter::FILTER_NAME);
			$filter = $filters->enable(PublishedObjectFilter::FILTER_NAME);
			$includeIds = $context->getReleaseIncludeIds();
			if ([] !== $includeIds) {
				$filter->setParameter('release_include_ids', implode(',', $includeIds));
			}
			$excludeIds = $context->getReleaseExcludeIds();
			if ([] !== $excludeIds) {
				$filter->setParameter('release_exclude_ids', implode(',', $excludeIds));
			}
		} elseif ($filter->hasParameter('published_at') || $filter->hasParameter('release_include_ids') || $filter->hasParameter('release_exclude_ids')) {
			// Re-enable cleanly to drop stale parameters.
			$filters->disable(PublishedObjectFilter::FILTER_NAME);
			$filters->enable(PublishedObjectFilter::FILTER_NAME);
		}
	}

	private function matchesPathPrefix(string $path, string $prefix): bool
	{
		return $path === $prefix || str_starts_with($path, $prefix.'/');
	}
}
