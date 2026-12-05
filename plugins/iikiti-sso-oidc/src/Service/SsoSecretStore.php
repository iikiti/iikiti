<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;

/**
 * Encrypts and retrieves OIDC client secrets and SAML SP private keys via
 * {@see SecretsApi} bound to the owning {@see Site} (or {@see Application} for global providers).
 */
final readonly class SsoSecretStore
{
	public function __construct(
		private SecretsApi $secretsApi,
		private EntityManagerInterface $entityManager,
	) {
	}

	public function setClientSecret(SsoProvider $provider, string $secret): void
	{
		$owner = $this->resolveOwner($provider);
		$this->secretsApi->set($owner, $this->secretKey($provider, 'client_secret'), $secret);
		$this->entityManager->flush();
	}

	public function getClientSecret(SsoProvider $provider): ?string
	{
		$owner = $this->resolveOwner($provider);
		$val = $this->secretsApi->get($owner, $this->secretKey($provider, 'client_secret'));

		return \is_string($val) && '' !== $val ? $val : null;
	}

	public function hasClientSecret(SsoProvider $provider): bool
	{
		return $this->secretsApi->has($this->resolveOwner($provider), $this->secretKey($provider, 'client_secret'));
	}

	public function setSpPrivateKey(SsoProvider $provider, string $privateKeyPem): void
	{
		$owner = $this->resolveOwner($provider);
		$this->secretsApi->set($owner, $this->secretKey($provider, 'sp_private_key'), $privateKeyPem);
		$this->entityManager->flush();
	}

	public function getSpPrivateKey(SsoProvider $provider): ?string
	{
		$owner = $this->resolveOwner($provider);
		$val = $this->secretsApi->get($owner, $this->secretKey($provider, 'sp_private_key'));

		return \is_string($val) && '' !== $val ? $val : null;
	}

	public function hasSpPrivateKey(SsoProvider $provider): bool
	{
		return $this->secretsApi->has($this->resolveOwner($provider), $this->secretKey($provider, 'sp_private_key'));
	}

	public function deleteAllSecrets(SsoProvider $provider): void
	{
		$owner = $this->resolveOwner($provider);
		$this->secretsApi->delete($owner, $this->secretKey($provider, 'client_secret'));
		$this->secretsApi->delete($owner, $this->secretKey($provider, 'sp_private_key'));
		$this->entityManager->flush();
	}

	private function secretKey(SsoProvider $provider, string $name): string
	{
		$id = $provider->getId();
		if (null === $id) {
			throw new \LogicException('SsoProvider must be persisted before accessing secrets.');
		}

		return sprintf('sso.provider.%d.%s', $id, $name);
	}

	private function resolveOwner(SsoProvider $provider): DbObject
	{
		if ($provider->getSiteId() > 0) {
			$site = $this->entityManager->getRepository(Site::class)->find($provider->getSiteId());
			if ($site instanceof Site) {
				return $site;
			}
			throw new \LogicException(sprintf('Owning site #%d for SSO provider not found.', $provider->getSiteId()));
		}

		$app = $this->entityManager->getRepository(Application::class)->getCurrentApplication();
		if ($app instanceof Application) {
			return $app;
		}

		throw new \LogicException('Current Application entity is required to store global SSO secrets.');
	}
}
