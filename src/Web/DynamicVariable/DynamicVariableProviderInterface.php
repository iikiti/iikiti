<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point for core and plugins (e.g. `iikiti-business-locations`) to
 * register dynamic variables usable inside block editor text/editor fields and
 * resolve them in a single batched pass per render.
 */
#[AutoconfigureTag('iikiti.dynamic_variable_provider')]
interface DynamicVariableProviderInterface
{
	/**
	 * Short lowercase namespace prefix (e.g. `business`, `location`, `site`).
	 */
	public function getNamespace(): string;

	/**
	 * Catalog of variables available to editors for the given site.
	 *
	 * @return list<DynamicVariableDefinition>
	 */
	public function definitionsForSite(?Site $site): array;

	/**
	 * Resolve a batch of requested tokens for this provider's namespace in one
	 * pass (preventing N+1 database queries).
	 *
	 * @param list<array{token:string, key:string, format:?string}> $requests
	 */
	public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult;
}
