<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\Delivery;

use iikiti\CMS\Web\Delivery\DeliveryBlockSerializerInterface;
use iikiti\CMS\Web\Delivery\DeliveryBlockTreeNormalizer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class DeliveryBlockTreeNormalizerTest extends TestCase
{
	public function testStripsInternalKeysAndUsesCustomSerializer(): void
	{
		$formSerializer = new class implements DeliveryBlockSerializerInterface {
			public function serializeProps(array $props, ?string $locale): array
			{
				return ['fields' => $props['fields'] ?? []];
			}
		};

		$locator = new class($formSerializer) implements ContainerInterface {
			public function __construct(private readonly DeliveryBlockSerializerInterface $serializer)
			{
			}

			public function get(string $id): mixed
			{
				return $this->serializer;
			}

			public function has(string $id): bool
			{
				return 'form' === $id;
			}
		};

		$normalizer = new DeliveryBlockTreeNormalizer(null, $locator);
		$result = $normalizer->normalize([
			[
				'id' => 'blk-1',
				'type' => 'form',
				'cacheMode' => 'global',
				'cacheGroupId' => '5',
				'props' => [
					'fields' => [['name' => 'email', 'assetId' => 42]],
					'recipients' => ['secret@example.com'],
					'_csrf' => 'tok',
				],
			],
			[
				'id' => 'blk-2',
				'type' => 'unknown_plugin_block',
				'props' => ['secretApiKey' => 'leak'],
			],
		]);

		self::assertCount(2, $result['blocks']);
		self::assertArrayNotHasKey('cacheMode', $result['blocks'][0]);
		self::assertSame(['fields' => [['name' => 'email', 'assetId' => 42]]], $result['blocks'][0]['props']);
		self::assertSame([], $result['blocks'][1]['props']);
		self::assertSame([42], $result['assetIds']);
	}
}
