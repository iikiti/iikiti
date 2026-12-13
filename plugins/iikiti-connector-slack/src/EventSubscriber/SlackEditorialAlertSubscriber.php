<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSlack\EventSubscriber;

use iikiti\CMS\Connectors\ChatAlertPayload;
use iikiti\CMS\Connectors\Message\DispatchConnectorOutboundMessage;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\ConnectorBindingRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ConnectorSlack\Connector\SlackChatConnector;
use iikiti\Extension\ConnectorSlack\ConnectorSlackBundle;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class SlackEditorialAlertSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private SiteRepository $sites,
		private ConnectorBindingRepository $bindings,
		private MessageBusInterface $messageBus,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			ContentPublishingEvents::SUBMITTED_FOR_REVIEW => 'onEditorialEvent',
			ContentPublishingEvents::APPROVED => 'onEditorialEvent',
			ContentPublishingEvents::CHANGES_REQUESTED => 'onEditorialEvent',
			ContentPublishingEvents::PUBLISHED => 'onEditorialEvent',
			ContentPublishingEvents::SCHEDULED => 'onEditorialEvent',
		];
	}

	public function onEditorialEvent(ContentPublishingEvent $event, string $eventName): void
	{
		$site = $this->sites->find($event->siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(ConnectorSlackBundle::PLUGIN_SLUG, $site)) {
			return;
		}
		$bindings = $this->bindings->findEnabledBySiteAndConnector($event->siteId, SlackChatConnector::KEY);
		if ([] === $bindings) {
			return;
		}

		$payload = new ChatAlertPayload(
			eventKey: $eventName,
			title: sprintf('Editorial Update: %s', $event->title ?? $event->objectType.' #'.$event->objectId),
			summary: sprintf('%s #%d transitioned to "%s".', $event->objectType, $event->objectId, $event->lifecycleState),
			fields: array_filter([
				'Type' => $event->objectType,
				'State' => $event->lifecycleState,
				'Slug' => $event->slug ?? '',
				'Revision' => null !== $event->revisionNumber ? '#'.$event->revisionNumber : '',
			], static fn (string $v): bool => '' !== $v),
		);

		$eventNonce = bin2hex(random_bytes(8));
		foreach ($bindings as $binding) {
			if (ConnectorBinding::DIRECTION_INBOUND === $binding->getDirection()) {
				continue;
			}
			$allowed = $binding->getConfigJson()['events'] ?? null;
			if (is_array($allowed) && [] !== $allowed && !in_array($eventName, $allowed, true)) {
				continue;
			}
			$this->messageBus->dispatch(new DispatchConnectorOutboundMessage(
				bindingId: (int) $binding->getId(),
				siteId: $event->siteId,
				connectorKey: SlackChatConnector::KEY,
				eventKey: $eventName,
				idempotencyKey: sprintf('slack:%d:%s:%d:%s:%s', (int) $binding->getId(), $event->objectType, $event->objectId, $eventName, $eventNonce),
				payload: $payload->toArray(),
			));
		}
	}
}
