<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

/**
 * Extended dynamic variable provider contract receiving the full
 * {@see DynamicVariableContext} (current object, query item, authenticated user,
 * preview timestamp, locale, and delivery mode).
 */
interface ContextAwareDynamicVariableProviderInterface extends DynamicVariableProviderInterface
{
	/**
	 * Resolve a batch of requested tokens using the full render context.
	 *
	 * @param list<array{token:string, key:string, format:?string}> $requests
	 */
	public function resolveBatchWithContext(array $requests, DynamicVariableContext $context): DynamicVariableResolutionResult;
}
