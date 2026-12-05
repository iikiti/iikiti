<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Webhooks\Entity\WebhookDelivery;
use iikiti\Extension\Webhooks\Entity\WebhookDeliveryAttempt;
use iikiti\Extension\Webhooks\EventSubscriber\WebhookDomainEventSubscriber;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryAttemptRepository;
use iikiti\Extension\Webhooks\Repository\WebhookDeliveryRepository;
use iikiti\Extension\Webhooks\Service\WebhookReplayService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(WebhookDomainEventSubscriber::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
final class WebhookDeliveryAdminController extends AbstractController
{
	/** @var list<string> */
	private const ALLOWED_ROLES = ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	public function __construct(
		private readonly WebhookDeliveryRepository $deliveries,
		private readonly WebhookDeliveryAttemptRepository $attempts,
		private readonly WebhookReplayService $replayService,
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/deliveries', name: 'api_admin_plugin_webhooks_deliveries_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$subscriptionId = $request->query->has('subscriptionId') && '' !== $request->query->getString('subscriptionId') ?
			$request->query->getInt('subscriptionId') :
			null;
		$eventType = $request->query->getString('eventType');
		$status = $request->query->getString('status');
		$fromRaw = $request->query->getString('from');
		$toRaw = $request->query->getString('to');
		$from = $this->parseDate($fromRaw);
		$to = $this->parseDate($toRaw);
		if (('' !== trim($fromRaw) && null === $from) || ('' !== trim($toRaw) && null === $to)) {
			return $this->json(['error' => 'Invalid ISO-8601 date filter for from/to.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$result = $this->deliveries->search((int) $site->getId(), [
			'subscriptionId' => $subscriptionId,
			'eventType' => '' !== $eventType ? $eventType : null,
			'status' => '' !== $status ? $status : null,
			'from' => $from,
			'to' => $to,
			'page' => max(1, $request->query->getInt('page', 1)),
			'limit' => min(200, max(1, $request->query->getInt('limit', 50))),
		]);

		return $this->json([
			'items' => array_map(static fn (WebhookDelivery $d): array => $d->toArray(false), $result['items']),
			'total' => $result['total'],
			'page' => $result['page'],
			'limit' => $result['limit'],
		]);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/deliveries/{id<\d+>}', name: 'api_admin_plugin_webhooks_deliveries_get', methods: ['GET'])]
	public function get(int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$delivery = $this->deliveries->findOneBySiteAndId((int) $site->getId(), $id);
		if (!$delivery instanceof WebhookDelivery) {
			return $this->json(['error' => 'Webhook delivery not found.'], Response::HTTP_NOT_FOUND);
		}

		$attempts = $this->attempts->findByDelivery($id);

		return $this->json([
			'delivery' => $delivery->toArray(true),
			'attempts' => array_map(static fn (WebhookDeliveryAttempt $a): array => $a->toArray(), $attempts),
		]);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/deliveries/{id<\d+>}/replay', name: 'api_admin_plugin_webhooks_deliveries_replay', methods: ['POST'])]
	public function replay(int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		try {
			$newDeliveryId = $this->replayService->replay((int) $site->getId(), $id);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		}

		return $this->json(['deliveryId' => $newDeliveryId], Response::HTTP_ACCEPTED);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/deliveries/replay-bulk', name: 'api_admin_plugin_webhooks_deliveries_replay_bulk', methods: ['POST'])]
	public function replayBulk(Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		try {
			$decoded = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return $this->json(['error' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
		}

		if (!is_array($decoded) || !is_array($decoded['deliveryIds'] ?? null) || [] === $decoded['deliveryIds']) {
			return $this->json(['error' => 'deliveryIds must be a non-empty array.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$ids = $decoded['deliveryIds'];

		/** @var list<int> $intIds */
		$intIds = array_values(array_map('intval', $ids));
		$result = $this->replayService->replayBulk((int) $site->getId(), $intIds);

		return $this->json($result, Response::HTTP_ACCEPTED);
	}

	private function resolveAuthorizedSite(): ?Site
	{
		$user = $this->getUser();
		if (!$user instanceof User || !SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}
		$site = SiteRegistry::getCurrent();
		if (!$this->siteAccessPolicy->canManageSite($user, $site, self::ALLOWED_ROLES)) {
			return null;
		}

		return $site;
	}

	private function parseDate(string $raw): ?\DateTimeImmutable
	{
		if ('' === trim($raw)) {
			return null;
		}
		try {
			return new \DateTimeImmutable($raw);
		} catch (\Throwable) {
			return null;
		}
	}
}
