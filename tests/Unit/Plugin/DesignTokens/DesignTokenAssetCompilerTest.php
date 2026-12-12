<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\DesignTokens;

use iikiti\CMS\Cache\Edge\CspHashModeProcessor;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Repository\DesignTokenSetRepository;
use iikiti\Extension\DesignTokens\Service\DesignTokenAssetCompiler;
use iikiti\Extension\DesignTokens\Service\DesignTokenResolver;
use iikiti\Extension\DesignTokens\Target\CanonicalTokenTarget;
use iikiti\Extension\DesignTokens\Target\Forma2026TokenTarget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class DesignTokenAssetCompilerTest extends TestCase
{
	private string $tmpDir = '';

	protected function setUp(): void
	{
		$this->tmpDir = sys_get_temp_dir().'/iikiti-dt-test-'.bin2hex(random_bytes(4));
		mkdir($this->tmpDir, 0o755, true);
	}

	protected function tearDown(): void
	{
		if (is_dir($this->tmpDir)) {
			$files = glob($this->tmpDir.'/*');
			foreach (is_array($files) ? $files : [] as $f) {
				@unlink($f);
			}
			@rmdir($this->tmpDir);
		}
	}

	public function testCompilesContentHashedCssAndPassesCspHashMode(): void
	{
		$site = new Site();
		$ref = new \ReflectionProperty($site, 'id');
		$ref->setValue($site, 7);

		$set = new DesignTokenSet();
		$set->setScopeType(DesignTokenSet::SCOPE_SITE);
		$set->setScopeId(7);
		$set->setActive(true);
		$set->setSettingsPayload([
			'tokens' => [
				'semantic' => [
					'light' => ['accent' => '#0b44a8'],
					'dark' => ['accent' => '#93c5fd'],
				],
			],
			'font_faces' => [],
		]);

		$tokenRepo = self::createStub(DesignTokenSetRepository::class);
		$tokenRepo->method('findAllActive')->willReturn([$set]);

		$groupRepo = self::createStub(SiteGroupRepository::class);
		$groupRepo->method('findBy')->willReturn([]);

		$resolver = new DesignTokenResolver($tokenRepo, $groupRepo);
		$compiler = new DesignTokenAssetCompiler(
			resolver: $resolver,
			targets: [new CanonicalTokenTarget(), new Forma2026TokenTarget()],
			outputDirOverride: $this->tmpDir,
		);

		$compiled = $compiler->compileForSite($site);
		self::assertNotNull($compiled);
		self::assertMatchesRegularExpression('#^/build/design-tokens/site-7\.[0-9a-f]{8}\.css$#', $compiled['href']);
		self::assertFileExists($compiled['path']);

		$css = (string) file_get_contents($compiled['path']);
		self::assertStringContainsString('--iikiti-dt-accent:#0b44a8', $css);
		self::assertStringContainsString('body.forma-theme{', $css);
		self::assertStringContainsString('--forma-accent:var(--iikiti-dt-accent)', $css);

		// Verify external stylesheet link passes CspHashModeProcessor cleanly.
		$nonce = 'testnonce123';
		$html = sprintf('<!DOCTYPE html><html><head><link rel="stylesheet" href="%s"></head><body>ok</body></html>', $compiled['href']);
		$response = new Response($html, 200, [
			'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'nonce-{$nonce}'; style-src 'self' 'nonce-{$nonce}'",
		]);
		$processor = new CspHashModeProcessor();
		self::assertTrue($processor->apply($response, $nonce));
	}
}
