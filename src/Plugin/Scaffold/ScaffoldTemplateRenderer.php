<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Yaml\Inline;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

/**
 * Isolated Twig rendering environment for plugin scaffolding templates.
 *
 * Kept separate from the application's Twig environment so app extensions and
 * globals cannot leak into generated source files. Context-specific filters
 * (`php_string`, `yaml_inline`, `js_string`) escape free-text values safely.
 */
#[When('dev')]
#[When('test')]
final class ScaffoldTemplateRenderer
{
	private readonly Environment $twig;

	public function __construct(?string $templatesDir = null)
	{
		$dir = $templatesDir ?? __DIR__.'/templates';
		$loader = new FilesystemLoader($dir);
		$twig = new Environment($loader, [
			'strict_variables' => true,
			'autoescape' => false,
			'cache' => false,
		]);

		$twig->addFilter(new TwigFilter(
			'php_string',
			static fn (string $value): string => var_export($value, true),
		));

		$twig->addFilter(new TwigFilter(
			'yaml_inline',
			static fn (string $value): string => Inline::dump($value),
		));

		$twig->addFilter(new TwigFilter(
			'js_string',
			static fn (string $value): string => json_encode($value, JSON_THROW_ON_ERROR),
		));

		$this->twig = $twig;
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function render(string $template, array $context): string
	{
		return $this->twig->render($template, $context);
	}
}
