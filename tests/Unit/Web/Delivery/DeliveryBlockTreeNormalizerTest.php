<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\Delivery;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\CMS\Web\Delivery\DeliveryBlockSerializerInterface;
use iikiti\CMS\Web\Delivery\DeliveryBlockTreeNormalizer;
use iikiti\CMS\Web\Delivery\Serializer\HeadingDeliveryBlockSerializer;
use iikiti\CMS\Web\Delivery\Serializer\ImageDeliveryBlockSerializer;
use iikiti\CMS\Web\Delivery\Serializer\InlineTextDeliveryBlockSerializer;
use iikiti\CMS\Web\Delivery\Serializer\TextDeliveryBlockSerializer;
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

	public function testAllowsContentStyleAndElementUsingFieldKey(): void
	{
		$provider = new class implements BlockTypeInterface {
			public function getBlockTypes(): array
			{
				return [
					new BlockType(
						type: 'card',
						label: 'Card',
						category: 'layout',
						contentFields: [
							['key' => 'title', 'label' => 'Title', 'type' => 'text'],
							['key' => 'media', 'label' => 'Media', 'type' => 'media'],
						],
						styleFields: [
							['key' => 'color', 'label' => 'Color', 'type' => 'color'],
						],
					),
				];
			}
		};

		$registry = new BlockTypeRegistry([$provider]);
		$normalizer = new DeliveryBlockTreeNormalizer($registry);

		$result = $normalizer->normalizeRegions([
			'main' => [
				[
					'id' => 'card-1',
					'type' => 'card',
					'content' => [
						'title' => 'Hello',
						'media' => ['assetId' => 99],
						'secret' => 'dropped',
						'_internal' => 'dropped',
					],
					'style' => [
						'base' => ['color' => '#333', 'evilProp' => 'dropped'],
					],
					'element' => [
						'id' => 'hero-card',
						'cssClass' => 'featured',
						'onclick' => 'alert(1)',
					],
				],
			],
		]);

		self::assertArrayHasKey('main', $result['regions']);
		self::assertCount(1, $result['blocks']);
		self::assertSame(['title' => 'Hello', 'media' => ['assetId' => 99]], $result['blocks'][0]['props']);
		self::assertSame(['base' => ['color' => '#333']], $result['blocks'][0]['style']);
		self::assertSame(['id' => 'hero-card', 'cssClass' => 'featured'], $result['blocks'][0]['element']);
		self::assertSame([99], $result['assetIds']);
	}

	public function testCoreLeafSerializersSanitizeProps(): void
	{
		$image = new ImageDeliveryBlockSerializer();
		$imgProps = $image->serializeProps([
			'source' => ['source' => 'url', 'url' => 'mailto:evil@example.com'],
			'link' => '/\\evil.com',
			'loading' => 'invalid',
			'fetchpriority' => 'high',
		], 'en');
		self::assertSame('', $imgProps['source']['url']);
		self::assertSame('', $imgProps['link']);
		self::assertSame('lazy', $imgProps['loading']);
		self::assertSame('high', $imgProps['fetchpriority']);

		$heading = new HeadingDeliveryBlockSerializer();
		self::assertSame('2', $heading->serializeProps(['level' => '1', 'text' => 'Hi'], 'en')['level']);
		self::assertSame('4', $heading->serializeProps(['level' => '4', 'text' => 'Hi'], 'en')['level']);

		$inline = new InlineTextDeliveryBlockSerializer();
		self::assertSame('plain', $inline->serializeProps(['tag' => 'script', 'text' => 'x'], 'en')['tag']);
		self::assertSame('strong', $inline->serializeProps(['tag' => 'strong', 'text' => 'x'], 'en')['tag']);

		$text = new TextDeliveryBlockSerializer(new RichTextSanitizer());
		self::assertSame('<p>Hello</p>', $text->serializeProps(['content' => '<p>Hello<script>alert(1)</script></p>'], 'en')['content']);
	}
}
