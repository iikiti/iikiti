<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\AiAuthoring;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\Extension\AiAuthoring\Exception\AiLayoutValidationException;
use iikiti\Extension\AiAuthoring\Pipeline\BlockTreeNormalizer;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfigResolver;
use PHPUnit\Framework\TestCase;

final class AiAuthoringGuardrailsTest extends TestCase
{
	public function testNormalizerBlocksJavascriptUrlsCssFunctionsAndSanitizesRichText(): void
	{
		$registry = new BlockTypeRegistry([new CoreBlockTypeProvider()]);
		$normalizer = new BlockTreeNormalizer($registry, new RichTextSanitizer());
		$config = new AiAuthoringConfig(enabled: true);

		$result = $normalizer->normalize([
			'nodes' => [[
				'type' => 'container',
				'style' => [
					'base' => [
						'backgroundColor' => 'url(https://evil.example/bg.png)',
						'padding' => 'var(--forma-space-2)',
					],
				],
				'children' => [
					[
						'type' => 'image',
						'content' => [
							'link' => 'javascript:alert(1)',
							'alt' => 'Safe alt',
						],
					],
					[
						'type' => 'text',
						'content' => [
							'content' => '<p>Hello</p><img src=x onerror=alert(1)>',
						],
					],
				],
			]],
		], null, $config);

		$container = $result->nodes[0];
		self::assertArrayNotHasKey('backgroundColor', $container['style']['base']);
		self::assertSame('var(--forma-space-2)', $container['style']['base']['padding']);
		self::assertArrayNotHasKey('link', $container['children'][0]['content']);
		self::assertStringNotContainsString('onerror', $container['children'][1]['content']['content']);
	}

	public function testNormalizerEnforcesMaxBlocksLimit(): void
	{
		$registry = new BlockTypeRegistry([new CoreBlockTypeProvider()]);
		$normalizer = new BlockTreeNormalizer($registry);
		$config = new AiAuthoringConfig(enabled: true, maxBlocksPerGeneration: 5);

		$children = array_fill(0, 6, ['type' => 'heading', 'content' => ['text' => 'H']]);

		$this->expectException(AiLayoutValidationException::class);
		$normalizer->normalize([
			'nodes' => [['type' => 'container', 'children' => $children]],
		], null, $config);
	}

	public function testConfigResolverRejectsEndpointSwapWithoutReenteringApiKey(): void
	{
		$app = new Application();
		$app->setProperties(new ArrayCollection());
		$app->setProperty(AiAuthoringConfig::CONFIG_PROPERTY, [
			'enabled' => true,
			'provider' => 'openai',
			'endpoint' => 'https://api.openai.com/v1',
		]);

		$prevEnv = $_ENV['OPENAI_API_KEY'] ?? null;
		$_ENV['OPENAI_API_KEY'] = 'sk-existing-env-secret';

		$repo = $this->createStub(\iikiti\CMS\Repository\Object\ApplicationRepository::class);
		$repo->method('findBy')->willReturn([$app]);

		$resolver = new AiAuthoringConfigResolver(
			$this->createStub(EntityManagerInterface::class),
			null,
			$repo,
			null,
		);

		try {
			$this->expectException(\InvalidArgumentException::class);
			$resolver->save([
				'endpoint' => 'https://attacker.example/v1',
			]);
		} finally {
			if (null === $prevEnv) {
				unset($_ENV['OPENAI_API_KEY']);
			} else {
				$_ENV['OPENAI_API_KEY'] = $prevEnv;
			}
		}
	}
}
