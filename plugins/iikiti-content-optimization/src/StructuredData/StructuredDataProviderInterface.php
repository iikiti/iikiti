<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Contract for first-party and third-party JSON-LD structured data providers.
 *
 * Services implementing this interface are auto-tagged with
 * `iikiti.structured_data_provider` and collected by
 * {@see StructuredDataProviderRegistry}.
 */
#[AutoconfigureTag('iikiti.structured_data_provider')]
interface StructuredDataProviderInterface
{
	/**
	 * Namespaced provider key in `plugin-slug.provider-id` format.
	 */
	public function key(): string;

	/**
	 * Human-readable label shown in the Admin and Page Editor UI.
	 */
	public function label(): string;

	/**
	 * Short description of what this provider emits.
	 */
	public function description(): string;

	/**
	 * Schema.org `@var` names emitted by this provider (e.g., `['Article', 'BlogPosting']`).
	 *
	 * @return non-empty-list<string>
	 */
	public function schemaTypes(): array;

	/**
	 * Optional declarative field schema for the Page Editor UI.
	 * Return `[]` for automatic/entity-driven providers that need no editor fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fieldSchema(): array;

	/**
	 * Return true if this provider should contribute nodes for the given page context.
	 */
	public function supports(StructuredDataContext $context): bool;

	/**
	 * Build one or more Schema.org `@graph` node arrays (without `@context`).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function build(StructuredDataContext $context): array;
}
