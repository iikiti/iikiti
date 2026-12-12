<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Sso;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoOidc\Provisioning\SsoProvisioningPolicyInterface;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Entity\ScimResource;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use iikiti\Extension\SsoScim\Repository\ScimResourceRepository;

/**
 * Links SCIM-provisioned users on first SSO login when an SsoProvider is bound
 * to an enabled SCIM client in the same site scope, and refuses JIT provisioning
 * because SCIM is authoritative.
 */
final readonly class ScimSsoProvisioningPolicy implements SsoProvisioningPolicyInterface
{
	public function __construct(
		private ScimClientRepository $clients,
		private ScimResourceRepository $resources,
		private UserRepository $users,
		private ?Connection $connection = null,
		private ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	public function resolveUser(SsoProvider $provider, SsoAssertion $assertion): ?User
	{
		$providerId = $provider->getId();
		if (null === $providerId) {
			return null;
		}

		$boundClients = $this->findScopeMatchingClients($providerId, $provider->getSiteId());
		if ([] === $boundClients) {
			return null;
		}

		$email = null !== $assertion->email && '' !== trim($assertion->email) ? strtolower(trim($assertion->email)) : null;

		foreach ($boundClients as $client) {
			$clientId = (int) $client->getId();

			// Match by externalId == subject first.
			$byExt = $this->resources->findOneByClientTypeAndExternalId($clientId, ScimResource::TYPE_USER, $assertion->subject);
			if ($byExt instanceof ScimResource) {
				$user = $this->users->find($byExt->getCmsObjectId());
				if ($user instanceof User) {
					return $user;
				}
			}

			// In `none` mode (e.g. Entra ID pairwise sub), match by verified email ONLY among this client's SCIM-managed users.
			if (ScimClient::SSO_LINK_NONE === $client->getSsoLinkMode() && null !== $email && $assertion->emailVerified) {
				$matchedUser = $this->findUniqueManagedUserByEmail($clientId, $email);
				if ($matchedUser instanceof User) {
					return $matchedUser;
				}
			}
		}

		return null;
	}

	public function allowJitProvisioning(SsoProvider $provider, SsoAssertion $assertion): bool
	{
		$providerId = $provider->getId();
		if (null === $providerId) {
			return true;
		}

		// Refuse JIT when an enabled same-scope SCIM client is bound to this provider.
		return [] === $this->findScopeMatchingClients($providerId, $provider->getSiteId());
	}

	/**
	 * Defense-in-depth: ignore any client whose site_id does not match the provider's site_id.
	 *
	 * @return list<ScimClient>
	 */
	private function findScopeMatchingClients(int $providerId, int $providerSiteId): array
	{
		return array_values(array_filter(
			$this->clients->findEnabledBySsoProviderId($providerId),
			static fn (ScimClient $c): bool => $c->getSiteId() === $providerSiteId,
		));
	}

	private function findUniqueManagedUserByEmail(int $clientId, string $email): ?User
	{
		if (null !== $this->connection && null !== $this->tableNames) {
			$resTable = $this->tableNames->resolve('scim_resources');
			$propTable = $this->tableNames->resolve('object_properties');
			/** @var list<array{cms_object_id: int|string}> $rows */
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					"SELECT DISTINCT r.cms_object_id
					FROM %s r
					INNER JOIN %s p ON p.object_id = r.cms_object_id AND p.name = 'emails'
					WHERE r.client_id = :clientId
						AND r.resource_type = 'User'
						AND EXISTS (
							SELECT 1 FROM jsonb_array_elements_text(
								CASE WHEN jsonb_typeof(p.value::jsonb) = 'array' THEN p.value::jsonb ELSE '[]'::jsonb END
							) AS elem
							WHERE lower(trim(elem)) = :email
						)
					LIMIT 2",
					$resTable,
					$propTable,
				),
				['clientId' => $clientId, 'email' => $email],
			);

			if (1 !== \count($rows)) {
				return null;
			}

			$user = $this->users->find((int) $rows[0]['cms_object_id']);

			return $user instanceof User ? $user : null;
		}

		// Fallback for unit tests without DBAL connection.
		$managed = $this->resources->findByClientAndType($clientId, ScimResource::TYPE_USER);
		$ids = array_map(static fn (ScimResource $r): int => $r->getCmsObjectId(), $managed);
		if ([] === $ids) {
			return null;
		}
		/** @var list<User> $loaded */
		$loaded = $this->users->findBy(['id' => $ids], null, null, null, ['filterBySite' => false]);
		$matches = [];
		foreach ($loaded as $candidate) {
			$emails = array_map(static fn (string $e): string => strtolower(trim($e)), $candidate->getEmails() ?? []);
			if (\in_array($email, $emails, true)) {
				$matches[] = $candidate;
			}
		}

		return 1 === \count($matches) ? $matches[0] : null;
	}
}
