<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\RelatedContent;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\RelatedContent\Contract\RelatedItemPresenterInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedItemView;
use iikiti\Extension\RelatedContent\Service\PropertyTextHelper;

/**
 * Optional presenter for `Event` objects.
 * Runtime-gated on both `iikiti-events` and `iikiti-related-content`; excludes
 * cancelled or already-ended events.
 */
final readonly class EventPresenter implements RelatedItemPresenterInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
	) {
	}

	#[\Override]
	public function supports(string $objectType): bool
	{
		return 'event' === strtolower(trim($objectType));
	}

	#[\Override]
	public function isEligible(DbObject $object): bool
	{
		if (!$object instanceof Event) {
			return false;
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site ||
			!$this->activationChecker->isActiveForSite('iikiti-events', $site) ||
			!$this->activationChecker->isActiveForSite('iikiti-related-content', $site)
		) {
			return false;
		}

		$status = strtolower($object->getStatus());
		if ('cancelled' === $status || 'canceled' === $status) {
			return false;
		}

		$endAt = $object->getEndAt();
		if ($endAt instanceof \DateTimeImmutable && $endAt < new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
			return false;
		}

		return true;
	}

	#[\Override]
	public function presentMany(array $objects): array
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$basePath = '/events';
		if (null !== $site) {
			$configured = PropertyTextHelper::readString($site, 'events_base_path');
			if (null !== $configured) {
				$basePath = '/'.trim($configured, '/');
			}
		}

		$views = [];
		foreach ($objects as $object) {
			if (!$object instanceof Event) {
				continue;
			}
			$id = (int) ($object->getId() ?? 0);
			if ($id <= 0) {
				continue;
			}
			$title = PropertyTextHelper::readString($object, 'title') ??
				$object->getSlug() ??
				sprintf('Event #%d', $id);
			$excerpt = PropertyTextHelper::readString($object, 'summary') ??
				PropertyTextHelper::readString($object, 'description') ??
				'';
			$slug = $object->getSlug() ?? (string) $id;
			$startAt = $object->getStartAt();

			$views[$id] = new RelatedItemView(
				id: $id,
				type: 'event',
				title: mb_substr($title, 0, 200),
				url: $basePath.'/'.rawurlencode($slug),
				imageAssetId: $object->getFeaturedAssetId(),
				excerpt: mb_substr(trim(strip_tags($excerpt)), 0, 300),
				meta: [
					'startAt' => $startAt?->format(\DateTimeInterface::ATOM),
					'venueName' => $object->getVenueName(),
				],
			);
		}

		return $views;
	}
}
