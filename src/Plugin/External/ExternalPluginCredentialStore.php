<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Plugin\PluginManifest;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Secrets\SecretsApi;

/**
 * Stores and retrieves encrypted external plugin source credentials using
 * {@see SecretsApi} on the global {@see Application} object (`site_id = 0`).
 *
 * Secret keys match `plugin.external.<slug>.credentials` (always <= 128 chars
 * when slugs stay within the manifest limit).
 */
class ExternalPluginCredentialStore
{
	public function __construct(
		private readonly SecretsApi $secretsApi,
		private readonly ApplicationRepository $applicationRepository,
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	public function save(string $slug, ExternalSourceCredentials $credentials): void
	{
		$key = $this->secretKey($slug);
		$app = $this->getOrCreateApplication();
		$this->secretsApi->set($app, $key, $credentials->toSecretPayload());
		$this->entityManager->flush();
	}

	public function get(string $slug): ?ExternalSourceCredentials
	{
		$app = $this->findApplication();
		if (null === $app) {
			return null;
		}

		$key = $this->secretKey($slug);
		if (!$this->secretsApi->has($app, $key)) {
			return null;
		}

		$payload = $this->secretsApi->get($app, $key);
		if (!is_array($payload)) {
			return null;
		}

		return ExternalSourceCredentials::fromSecretPayload($payload);
	}

	public function has(string $slug): bool
	{
		$app = $this->findApplication();
		if (null === $app) {
			return false;
		}

		return $this->secretsApi->has($app, $this->secretKey($slug));
	}

	public function delete(string $slug): void
	{
		$app = $this->findApplication();
		if (null === $app) {
			return;
		}

		$key = $this->secretKey($slug);
		if (!$this->secretsApi->has($app, $key)) {
			return;
		}

		$this->secretsApi->delete($app, $key);
		$this->entityManager->flush();
	}

	private function secretKey(string $slug): string
	{
		if (1 !== preg_match(PluginManifest::SLUG_PATTERN, $slug) || strlen($slug) > 100) {
			throw new PluginException(sprintf('Invalid plugin slug "%s" for credential storage.', $slug));
		}

		return 'plugin.external.'.$slug.'.credentials';
	}

	private function findApplication(): ?Application
	{
		$app = $this->applicationRepository->findOneBy([]);

		return $app instanceof Application ? $app : null;
	}

	private function getOrCreateApplication(): Application
	{
		$app = $this->findApplication();
		if ($app instanceof Application) {
			return $app;
		}

		$app = new Application();
		$app->setSiteId(0);
		$this->entityManager->persist($app);
		$this->entityManager->flush();

		return $app;
	}
}
