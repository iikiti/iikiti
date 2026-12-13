<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\AuditLogResource;
use iikiti\CMS\Audit\AuditLogAccessScope;
use iikiti\CMS\Repository\AuditLogEntryRepository;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Returns one audit log entry with its sub-events for the detail view.
 *
 * @implements ProviderInterface<AuditLogResource>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class AuditLogItemProvider implements ProviderInterface
{
	public function __construct(
		private AuditLogEntryRepository $auditLogRepository,
		private ?AuditLogAccessScope $accessScope = null,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?object
	{
		$enforcedSiteId = ($this->accessScope ?? new AuditLogAccessScope())->resolveEnforcedSiteId();

		$id = (int) ($uriVariables['id'] ?? 0);
		if ($id <= 0) {
			return null;
		}

		$entry = $this->auditLogRepository->find($id);
		if (null === $entry) {
			return null;
		}
		if (null !== $enforcedSiteId && ($entry->getSiteId() ?? 0) !== $enforcedSiteId) {
			return null;
		}

		return AuditLogResource::fromEntity($entry, true);
	}
}
