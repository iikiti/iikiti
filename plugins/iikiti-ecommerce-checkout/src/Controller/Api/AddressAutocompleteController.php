<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Controller\Api;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCheckout\EcommerceCheckoutBundle;
use iikiti\Extension\EcommerceCore\Contract\AddressAutocompleteProviderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceCheckoutBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1/addresses')]
final class AddressAutocompleteController extends AbstractController
{
	/** @var list<AddressAutocompleteProviderInterface> */
	private readonly array $providers;

	/**
	 * @param iterable<AddressAutocompleteProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.address_autocomplete')]
		iterable $providers = [],
		#[Autowire(service: 'limiter.ecommerce_address_autocomplete')]
		private readonly ?RateLimiterFactoryInterface $limiter = null,
	) {
		$list = [];
		foreach ($providers as $provider) {
			$list[] = $provider;
		}
		usort($list, static fn (AddressAutocompleteProviderInterface $a, AddressAutocompleteProviderInterface $b): int => $b->getPriority() <=> $a->getPriority());
		$this->providers = $list;
	}

	#[Route('/autocomplete', name: 'api_ecommerce_address_autocomplete', methods: ['GET'])]
	public function autocomplete(Request $request): JsonResponse
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return $this->json(['error' => 'Site context required.'], 400);
		}
		$siteId = SiteRegistry::getCurrent()->getId();
		if (null === $siteId || (int) $siteId <= 0) {
			return $this->json(['error' => 'Site context required.'], 400);
		}

		$user = $this->getUser();
		$userId = ($user instanceof User && null !== $user->getId()) ? (int) $user->getId() : null;
		$headerToken = trim($request->headers->get('X-Cart-Token', ''));
		$cookieToken = trim($request->cookies->getString('iikiti_cart', ''));
		$cartToken = '' !== $headerToken ? $headerToken : $cookieToken;
		if (null === $userId && '' === $cartToken) {
			return $this->json(['error' => 'Authentication or active cart token required.'], 401);
		}

		if (null !== $this->limiter) {
			$key = sprintf('%d:%s', (int) $siteId, $request->getClientIp() ?? 'unknown');
			$limit = $this->limiter->create($key)->consume(1);
			if (!$limit->isAccepted()) {
				$retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
				$resp = $this->json(['error' => 'Rate limit exceeded.'], 429);
				$resp->headers->set('Retry-After', (string) $retryAfter);

				return $resp;
			}
		}

		$query = trim($request->query->getString('q', ''));
		$charLen = mb_strlen($query, 'UTF-8');
		if ($charLen < 3 || $charLen > 128) {
			return $this->json(['error' => 'Query must be between 3 and 128 characters.'], 422);
		}

		$countryRaw = $request->query->get('country');
		$country = null;
		if (is_string($countryRaw) && '' !== trim($countryRaw)) {
			$normalized = strtoupper(trim($countryRaw));
			if (1 !== preg_match('/^[A-Z]{2}$/', $normalized)) {
				return $this->json(['error' => 'country must be a 2-letter ISO-3166 code.'], 422);
			}
			$country = $normalized;
		}

		$suggestions = [];
		foreach ($this->providers as $provider) {
			if (!$provider->supports((int) $siteId, $country)) {
				continue;
			}
			try {
				$results = $provider->suggest((int) $siteId, $query, $country, $userId, 5);
			} catch (\Throwable) {
				// Degrade gracefully when an individual external provider fails.
				continue;
			}
			foreach ($results as $suggestion) {
				$suggestions[] = $suggestion->toArray();
				if (count($suggestions) >= 8) {
					break 2;
				}
			}
		}

		$response = $this->json(['suggestions' => $suggestions]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}
}
