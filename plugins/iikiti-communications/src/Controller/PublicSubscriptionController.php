<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Controller;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Communications\Entity\SubscriberList;
use iikiti\Extension\Communications\Mail\HubEmailSender;
use iikiti\Extension\Communications\Repository\SubscriberListRepository;
use iikiti\Extension\Communications\Service\EmailHasher;
use iikiti\Extension\Communications\Service\SubscriberManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class PublicSubscriptionController
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private SubscriberListRepository $listRepository,
		private SubscriberManager $subscriberManager,
		private EmailHasher $emailHasher,
		#[Autowire(service: 'limiter.communications_subscribe')]
		private RateLimiterFactory $subscribeLimiter,
	) {
	}

	#[Route('/api/communications/subscribe', name: 'api_communications_subscribe', methods: ['POST'])]
	public function subscribe(Request $request): JsonResponse
	{
		$uniformResponse = new JsonResponse([
			'accepted' => true,
			'message' => 'If your request can be processed, please check your inbox.',
		], Response::HTTP_ACCEPTED);

		$ip = $request->getClientIp() ?? 'unknown';
		if (!$this->subscribeLimiter->create('ip:'.$ip)->consume(1)->isAccepted()) {
			return $uniformResponse;
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(HubEmailSender::PLUGIN_SLUG, $site)) {
			return $uniformResponse;
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $uniformResponse;
		}

		$email = is_string($payload['email'] ?? null) ? trim($payload['email']) : '';
		$listSlug = is_string($payload['listSlug'] ?? null) ? trim($payload['listSlug']) : '';
		$consentAccepted = true === ($payload['consentAccepted'] ?? false);
		if (!$consentAccepted || '' === $listSlug || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return $uniformResponse;
		}

		$emailHash = $this->emailHasher->hash($email);
		if (!$this->subscribeLimiter->create('email:'.$emailHash)->consume(1)->isAccepted()) {
			return $uniformResponse;
		}

		$list = $this->findListBySlug((int) $site->getId(), $listSlug);
		if (!$list instanceof SubscriberList) {
			return $uniformResponse;
		}

		try {
			$this->subscriberManager->subscribe(
				site: $site,
				list: $list,
				email: $email,
				ip: $ip,
				ua: $request->headers->get('User-Agent'),
				source: 'api',
				baseUrl: $request->getSchemeAndHttpHost(),
			);
		} catch (\Throwable) {
			// Preserve uniform anti-enumeration 202 response.
		}

		return $uniformResponse;
	}

	#[Route('/communications/confirm/{token}', name: 'communications_confirm_get', methods: ['GET'])]
	public function confirmInterstitial(string $token): Response
	{
		$escaped = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$html = sprintf(
			'<!DOCTYPE html><html><body><form method="POST" action="/communications/confirm/%s"><p>Click below to confirm your subscription.</p><button type="submit">Confirm Subscription</button></form></body></html>',
			$escaped,
		);

		return new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
	}

	#[Route('/communications/confirm/{token}', name: 'communications_confirm_post', methods: ['POST'])]
	public function confirmPost(string $token): Response
	{
		$ok = $this->subscriberManager->confirm($token);

		return new Response(
			$ok ? 'Your subscription is confirmed.' : 'Invalid or expired confirmation link.',
			$ok ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST,
			['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
		);
	}

	#[Route('/communications/unsubscribe/{token}', name: 'communications_unsubscribe', methods: ['GET', 'POST'])]
	public function unsubscribe(string $token, Request $request): Response
	{
		if ('GET' === $request->getMethod()) {
			$escaped = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$html = sprintf(
				'<!DOCTYPE html><html><body><form method="POST" action="/communications/unsubscribe/%s"><p>Click below to unsubscribe.</p><button type="submit">Unsubscribe</button></form></body></html>',
				$escaped,
			);

			return new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
		}

		$ok = $this->subscriberManager->unsubscribe($token);

		return new Response(
			$ok ? 'You have been unsubscribed.' : 'Invalid or expired unsubscribe link.',
			$ok ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST,
			['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
		);
	}

	private function findListBySlug(int $siteId, string $slug): ?SubscriberList
	{
		return $this->listRepository->findOneBy(
			['site' => $siteId, 'slug' => $slug],
			null,
			['filterBySite' => false, 'filterByPublished' => false],
		);
	}
}
