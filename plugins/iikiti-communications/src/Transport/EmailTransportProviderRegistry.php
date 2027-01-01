<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Discovers built-in and plugin-supplied EmailTransportProviderInterface implementations,
 * enforcing per-site/global plugin activation checks.
 */
final class EmailTransportProviderRegistry implements ResetInterface
{
	/** @var array<string, EmailTransportProviderInterface> */
	private array $providers = [];

	/** @var array<string, bool> */
	private array $activationCache = [];

	/**
	 * @param iterable<EmailTransportProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.communications.transport_provider')]
		iterable $providers,
		private readonly PluginActivationChecker $activationChecker,
		private readonly EntityManagerInterface $entityManager,
	) {
		foreach ($providers as $provider) {
			$key = $provider->getKey();
			if (isset($this->providers[$key])) {
				throw new \LogicException(sprintf('Duplicate email transport provider key "%s".', $key));
			}
			$this->providers[$key] = $provider;
		}
	}

	public function get(string $key): EmailTransportProviderInterface
	{
		return $this->providers[$key] ?? throw new \InvalidArgumentException(sprintf('Unknown email transport provider "%s".', $key));
	}

	public function find(string $key): ?EmailTransportProviderInterface
	{
		return $this->providers[$key] ?? null;
	}

	/**
	 * @return list<EmailTransportProviderInterface>
	 */
	public function all(): array
	{
		return array_values($this->providers);
	}

	/**
	 * @return list<EmailTransportProviderInterface>
	 */
	public function allActiveForSite(int $siteId): array
	{
		$active = [];
		foreach ($this->providers as $provider) {
			if ($this->isProviderActive($provider, $siteId)) {
				$active[] = $provider;
			}
		}

		return $active;
	}

	public function isActiveForSite(string $key, int $siteId): bool
	{
		$provider = $this->find($key);
		if (null === $provider) {
			return false;
		}

		return $this->isProviderActive($provider, $siteId);
	}

	public function reset(): void
	{
		$this->activationCache = [];
	}

	private function isProviderActive(EmailTransportProviderInterface $provider, int $siteId): bool
	{
		$slug = $provider->getPluginSlug();
		if (null === $slug) {
			// Built-in providers are always active whenever iikiti-communications is active.
			return true;
		}

		$cacheKey = $slug.':'.$siteId;
		if (isset($this->activationCache[$cacheKey])) {
			return $this->activationCache[$cacheKey];
		}

		if ($siteId <= 0) {
			return $this->activationCache[$cacheKey] = $this->activationChecker->isActiveForApplication($slug);
		}

		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site) {
			return $this->activationCache[$cacheKey] = false;
		}

		return $this->activationCache[$cacheKey] = $this->activationChecker->isActiveForSite($slug, $site);
	}
}
