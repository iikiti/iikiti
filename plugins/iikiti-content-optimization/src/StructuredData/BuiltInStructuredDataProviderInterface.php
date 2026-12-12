<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData;

/**
 * Internal marker for built-in structured data providers shipped by
 * `iikiti-content-optimization`. Reserved for `iikiti\Extension\ContentOptimization\`.
 */
interface BuiltInStructuredDataProviderInterface extends StructuredDataProviderInterface
{
	/**
	 * Short type key used in `iikiti_content_optimization_schema_type` and
	 * `structuredData.enabledTypes` (e.g., `article`, `faq_page`, `product`).
	 */
	public function typeKey(): string;
}
