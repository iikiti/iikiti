<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery\Attribute;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Registers a custom DeliveryBlockSerializerInterface for a specific block type.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AsDeliveryBlockSerializer extends AutoconfigureTag
{
	public function __construct(string $blockType)
	{
		parent::__construct('iikiti.delivery_block_serializer', ['block_type' => $blockType]);
	}
}
