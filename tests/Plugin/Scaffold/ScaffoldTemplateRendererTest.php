<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\Scaffold\PluginContractStubCatalog;
use iikiti\CMS\Plugin\Scaffold\PluginScaffoldNaming;
use iikiti\CMS\Plugin\Scaffold\ScaffoldTemplateRenderer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Twig\Error\RuntimeError;

final class ScaffoldTemplateRendererTest extends TestCase
{
	/**
	 * @return array<string, mixed>
	 */
	private function baseContext(
		string $name = 'Sample Widget',
		string $description = 'A sample plugin.',
		bool $flagsEnabled = true,
	): array {
		return [
			'target' => 'bundled',
			'slug' => 'iikiti-sample-widget',
			'slug_snake' => 'iikiti_sample_widget',
			'audit_action' => PluginScaffoldNaming::toAuditActionName('iikiti-sample-widget'),
			'pascal' => 'SampleWidget',
			'name' => $name,
			'vendor' => 'iikiti',
			'namespace' => 'iikiti\\Extension\\SampleWidget',
			'bundle_class' => 'iikiti\\Extension\\SampleWidget\\SampleWidgetBundle',
			'test_namespace' => 'iikiti\\CMS\\Tests\\Plugin\\SampleWidget',
			'description' => $description,
			'ui' => $flagsEnabled ? ['editor', 'admin', 'site'] : [],
			'has_admin_ui' => $flagsEnabled,
			'has_site_ui' => $flagsEnabled,
			'has_dbobject' => $flagsEnabled,
		];
	}

	/**
	 * @return list<string>
	 */
	private function allPhpTemplates(): array
	{
		$catalog = new PluginContractStubCatalog();
		$phpTemplates = [
			'bundle.php.twig',
			'developer/tests_bootstrap.php.twig',
			'tests/bundle_test.php.twig',
		];

		foreach ($catalog->all() as $entry) {
			foreach ($entry['files'] as $fileSpec) {
				if (str_ends_with($fileSpec['template'], '.php.twig')) {
					$phpTemplates[] = $fileSpec['template'];
				}
			}
			$phpTemplates[] = $entry['testTemplate'];
		}

		return $phpTemplates;
	}

	public function testRendersAllPhpAndYamlTemplatesSafelyUnderBothFlagCombinations(): void
	{
		$renderer = new ScaffoldTemplateRenderer();
		$phpTemplates = $this->allPhpTemplates();

		foreach ([true, false] as $flagsEnabled) {
			$context = $this->baseContext(flagsEnabled: $flagsEnabled);

			foreach ($phpTemplates as $template) {
				$rendered = $renderer->render($template, $context);
				$tokens = \token_get_all($rendered, TOKEN_PARSE);
				self::assertNotEmpty($tokens, sprintf('Template "%s" (flags=%d) did not produce valid PHP tokens.', $template, (int) $flagsEnabled));
			}

			$yaml = $renderer->render('services.yaml.twig', $context);
			$parsedYaml = Yaml::parse($yaml);
			self::assertIsArray($parsedYaml);
			self::assertArrayHasKey('services', $parsedYaml);
		}
	}

	public function testInjectionFixtureAcrossAllTemplatesProducesSafeOutput(): void
	{
		$renderer = new ScaffoldTemplateRenderer();
		$maliciousName = "Evil's */ {{ 7*7 }}\n\\Plugin";
		$maliciousDescription = "Line 1 */ 'quote' {{ evil }}\nLine 2 \\end";
		$context = $this->baseContext($maliciousName, $maliciousDescription, true);

		foreach ($this->allPhpTemplates() as $template) {
			$rendered = $renderer->render($template, $context);
			$tokens = \token_get_all($rendered, TOKEN_PARSE);
			self::assertNotEmpty($tokens, sprintf('Template "%s" failed TOKEN_PARSE with injection fixture.', $template));
			self::assertStringNotContainsString('49', $rendered);
		}

		foreach (['assets_editor.js.twig', 'assets_admin.js.twig', 'assets_site.js.twig'] as $jsTemplate) {
			$renderedJs = $renderer->render($jsTemplate, $context);
			self::assertStringNotContainsString('49', $renderedJs);
		}
		$adminJs = $renderer->render('assets_admin.js.twig', $context);
		self::assertStringContainsString(json_encode($maliciousName, JSON_THROW_ON_ERROR), $adminJs);

		$blockTwig = $renderer->render('stubs/block_type.twig.twig', $context);
		self::assertStringContainsString('content.heading', $blockTwig);
		self::assertStringNotContainsString('49', $blockTwig);

		$readme = $renderer->render('developer/README.md.twig', $context);
		self::assertStringNotContainsString('49', $readme);

		$phpunitXml = $renderer->render('developer/phpunit.xml.dist.twig', $context);
		self::assertNotFalse(simplexml_load_string($phpunitXml));

		$servicesYaml = $renderer->render('services.yaml.twig', $context);
		$parsedYaml = Yaml::parse($servicesYaml);
		self::assertIsArray($parsedYaml);
		self::assertArrayHasKey('services', $parsedYaml);
	}

	public function testStrictVariablesRejectsMissingContextVariables(): void
	{
		$renderer = new ScaffoldTemplateRenderer();

		$this->expectException(RuntimeError::class);
		$renderer->render('bundle.php.twig', ['namespace' => 'Acme\\Blog']);
	}
}
