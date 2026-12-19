<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sets `_iikiti_editor_frame_src` strictly on authenticated editor routes
 * (`?edit` or `/admin/*`) when the current site configures `delivery.previewOrigins`.
 * Public pages never receive this attribute.
 */
final readonly class HeadlessPreviewFrameCspSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private Security $security,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		// Run before SecurityHeadersSubscriber (priority -10).
		return [KernelEvents::RESPONSE => ['onKernelResponse', 0]];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}
		$request = $event->getRequest();
		$isEditorRequest = $request->query->has('edit') || str_starts_with($request->getPathInfo(), '/admin');
		if (!$isEditorRequest) {
			return;
		}
		if (!$this->security->getUser() instanceof User || !$this->security->isGranted('ROLE_AUTHOR')) {
			return;
		}
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return;
		}

		$delivery = SiteRegistry::getCurrent()->getConfiguration()->get('delivery');
		$origins = is_array($delivery) && is_array($delivery['previewOrigins'] ?? null) ?
			array_values(array_filter($delivery['previewOrigins'], 'is_string')) :
			[];
		if ([] === $origins) {
			return;
		}

		$request->attributes->set('_iikiti_editor_frame_src', $origins);
		$event->getResponse()->headers->set('Cache-Control', 'private, no-store, max-age=0');
	}
}
