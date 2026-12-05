<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\Extension\Webhooks\Entity\WebhookSubscription;
use iikiti\Extension\Webhooks\EventSubscriber\WebhookDomainEventSubscriber;
use iikiti\Extension\Webhooks\Repository\WebhookSubscriptionRepository;
use iikiti\Extension\Webhooks\Service\WebhookEventCatalog;
use iikiti\Extension\Webhooks\Service\WebhookSecretStore;
use iikiti\Extension\Webhooks\Service\WebhookSubscriptionManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(WebhookDomainEventSubscriber::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
final class WebhookSubscriptionAdminController extends AbstractController
{
	/** @var array<string,string> */
	private const NO_STORE_HEADERS = [
		'Cache-Control' => 'no-store, private',
		'Pragma' => 'no-cache',
	];

	/** @var list<string> */
	private const ALLOWED_ROLES = ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'];

	public function __construct(
		private readonly WebhookSubscriptionRepository $subscriptions,
		private readonly WebhookSubscriptionManager $manager,
		private readonly WebhookEventCatalog $catalog,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SudoModeGuard $sudoModeGuard,
	) {
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/events', name: 'api_admin_plugin_webhooks_events', methods: ['GET'])]
	public function events(): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		return $this->json([
			'categories' => $this->catalog->groupedByCategory(),
		]);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/subscriptions', name: 'api_admin_plugin_webhooks_subscriptions_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$items = $this->subscriptions->findBySite((int) $site->getId());

		return $this->json([
			'items' => array_map(static fn (WebhookSubscription $s): array => $s->toArray(), $items),
			'total' => count($items),
		]);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/subscriptions', name: 'api_admin_plugin_webhooks_subscriptions_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->json(['error' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
		}

		$user = $this->getUser();
		$actorId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		try {
			$result = $this->manager->create($site, $payload, $actorId);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return $this->json([
			'subscription' => $result['subscription']->toArray(),
			'signingSecret' => $result['signingSecret'],
		], Response::HTTP_CREATED, self::NO_STORE_HEADERS);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/subscriptions/{id<\d+>}', name: 'api_admin_plugin_webhooks_subscriptions_get', methods: ['GET'])]
	public function get(int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$subscription = $this->subscriptions->findOneBySiteAndId((int) $site->getId(), $id);
		if (!$subscription instanceof WebhookSubscription) {
			return $this->json(['error' => 'Webhook subscription not found.'], Response::HTTP_NOT_FOUND);
		}

		return $this->json(['subscription' => $subscription->toArray()]);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/subscriptions/{id<\d+>}', name: 'api_admin_plugin_webhooks_subscriptions_update', methods: ['PUT'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->json(['error' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$subscription = $this->manager->update($site, $id, $payload);
		} catch (\InvalidArgumentException $exception) {
			$status = str_contains($exception->getMessage(), 'not found')
				? Response::HTTP_NOT_FOUND
				: Response::HTTP_UNPROCESSABLE_ENTITY;

			return $this->json(['error' => $exception->getMessage()], $status);
		}

		return $this->json(['subscription' => $subscription->toArray()]);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/subscriptions/{id<\d+>}', name: 'api_admin_plugin_webhooks_subscriptions_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		try {
			$this->manager->delete($site, $id);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		}

		return $this->json(['deleted' => true]);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/subscriptions/{id<\d+>}/secret/reveal', name: 'api_admin_plugin_webhooks_secret_reveal', methods: ['POST'])]
	public function revealSecret(int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$this->sudoModeGuard->requireRecentAuthentication();

		try {
			$secret = $this->manager->revealSecret($site, $id);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (\RuntimeException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		}

		return $this->json(['signingSecret' => $secret], Response::HTTP_OK, self::NO_STORE_HEADERS);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/subscriptions/{id<\d+>}/secret/rotate', name: 'api_admin_plugin_webhooks_secret_rotate', methods: ['POST'])]
	public function rotateSecret(int $id, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$this->sudoModeGuard->requireRecentAuthentication();

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->json(['error' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
		}
		$graceHours = WebhookSecretStore::DEFAULT_GRACE_HOURS;
		if (array_key_exists('graceWindowHours', $payload)) {
			if (!is_numeric($payload['graceWindowHours'])) {
				return $this->json(['error' => 'graceWindowHours must be an integer between 1 and 72.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$graceHours = (int) $payload['graceWindowHours'];
			if ($graceHours < WebhookSecretStore::MIN_GRACE_HOURS || $graceHours > WebhookSecretStore::MAX_GRACE_HOURS) {
				return $this->json(['error' => 'graceWindowHours must be between 1 and 72.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
		}

		try {
			$result = $this->manager->rotateSecret($site, $id, $graceHours);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		}

		return $this->json([
			'signingSecret' => $result['signingSecret'],
			'secretPrefix' => $result['secretPrefix'],
			'previousSecretExpiresAt' => $result['previousSecretExpiresAt']->format(\DateTimeInterface::ATOM),
		], Response::HTTP_OK, self::NO_STORE_HEADERS);
	}

	#[Route('/api/admin/plugins/iikiti-webhooks/subscriptions/{id<\d+>}/test', name: 'api_admin_plugin_webhooks_test', methods: ['POST'])]
	public function sendTest(int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite();
		if (!$site instanceof Site) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		try {
			$deliveryId = $this->manager->sendTest($site, $id);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
		}

		return $this->json(['deliveryId' => $deliveryId], Response::HTTP_ACCEPTED);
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

	/** @return array<string,mixed>|null */
	private function decodeJson(Request $request): ?array
	{
		$raw = $request->getContent();
		if ('' === trim($raw)) {
			return [];
		}
		try {
			$decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}
}
