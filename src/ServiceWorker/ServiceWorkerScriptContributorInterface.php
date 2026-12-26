<?php

declare(strict_types=1);

namespace iikiti\CMS\ServiceWorker;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Contributes a deterministic JavaScript fragment to the core-owned `/sw.js`.
 */
#[AutoconfigureTag('iikiti.cms.service_worker_contributor')]
interface ServiceWorkerScriptContributorInterface
{
	public function getKey(): string;

	/** Lower priority runs earlier in the composed worker script. */
	public function getPriority(): int;

	/** Evaluated per request against memoized settings so invalidation never lags. */
	public function supports(Site $site): bool;

	public function contribute(Site $site): ServiceWorkerFragment;
}
