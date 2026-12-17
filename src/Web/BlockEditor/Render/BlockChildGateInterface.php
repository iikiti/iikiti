<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Render;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Server-side gate evaluated before rendering a container block's children.
 *
 * Implementations can suppress child evaluation (preventing nested queries,
 * fragment planning, and HTML leakage) when a visitor is not authorized to view
 * gated content such as a subscription paywall.
 */
#[AutoconfigureTag('iikiti.cms.block_child_gate')]
interface BlockChildGateInterface
{
	public function supports(string $blockType): bool;

	/**
	 * @param array<string,mixed> $node
	 * @param array<string,mixed> $content
	 */
	public function allowsChildren(array $node, array $content, BlockRenderContext $context): bool;
}
