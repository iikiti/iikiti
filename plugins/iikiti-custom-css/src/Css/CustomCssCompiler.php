<?php

declare(strict_types=1);

namespace iikiti\Extension\CustomCss\Css;

use iikiti\CMS\Web\BlockEditor\PluginCustomCssCompilerInterface;
use ScssPhp\ScssPhp\Compiler;
use ScssPhp\ScssPhp\OutputStyle;
use ScssPhp\ScssPhp\Syntax;

/** Validates, scopes and minifies author-entered CSS/SCSS. */
final class CustomCssCompiler implements PluginCustomCssCompilerInterface
{
	private const MAX_SOURCE_LENGTH = 100_000;

	/** @var array<string,string> */
	private array $compiled = [];

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-custom-css';
	}

	#[\Override]
	public function validate(string $source): string
	{
		return $this->compileScoped($source, '.iikiti-custom-css-scope-placeholder');
	}

	#[\Override]
	public function compileScoped(string $source, string $selector, ?int $minWidth = null): string
	{
		$source = trim($source);
		if ('' === $source) {
			return '';
		}
		if (strlen($source) > self::MAX_SOURCE_LENGTH) {
			throw new \InvalidArgumentException('Custom CSS exceeds the 100 KB limit.');
		}
		if (null !== $minWidth && $minWidth < 0) {
			throw new \InvalidArgumentException('CSS media breakpoint width cannot be negative.');
		}
		if (1 !== preg_match('/^[.#a-zA-Z0-9_\-\s>,\[\]="\\\\]+$/', $selector)) {
			throw new \InvalidArgumentException('The CSS scope selector is invalid.');
		}
		if (str_contains(strtolower($source), '</style')) {
			throw new \InvalidArgumentException('Invalid CSS: closing style tags are not allowed.');
		}
		if (!$this->hasBalancedBraces($source)) {
			throw new \InvalidArgumentException('Invalid CSS: unbalanced braces are not allowed.');
		}
		$cacheKey = hash('sha256', $selector."\0".($minWidth ?? 'base')."\0".$source);
		if (isset($this->compiled[$cacheKey])) {
			return $this->compiled[$cacheKey];
		}

		$scopedRules = $selector.'{'.$source.'}';
		if (null !== $minWidth) {
			$scopedRules = '@media (min-width:'.$minWidth.'px){'.$scopedRules.'}';
		}
		if (!class_exists(Compiler::class)) {
			throw new \RuntimeException('Required package scssphp/scssphp is not installed. Run "php bin/console iikiti:plugin:sync-packages".');
		}
		$compiler = new Compiler();
		$compiler->setOutputStyle(OutputStyle::COMPRESSED);

		try {
			$css = trim($compiler->compileString($scopedRules, syntax: Syntax::CSS)->getCss());
			$css = str_ireplace('</style', '\\3C /style', $css);
			if (count($this->compiled) >= 512) {
				$this->compiled = [];
			}
			$this->compiled[$cacheKey] = $css;

			return $css;
		} catch (\Throwable $error) {
			throw new \InvalidArgumentException($this->messageFor($error), previous: $error);
		}
	}

	/**
	 * Rejects unbalanced braces or any closing `}` at depth 0 that would break
	 * out of the enclosing scope selector.
	 */
	private function hasBalancedBraces(string $source): bool
	{
		$depth = 0;
		$length = strlen($source);
		$quote = null;
		for ($i = 0; $i < $length; ++$i) {
			$char = $source[$i];
			if (null !== $quote) {
				if ('\\' === $char) {
					++$i;
					continue;
				}
				if ($quote === $char) {
					$quote = null;
				}
				continue;
			}
			if ('/' === $char && $i + 1 < $length && '*' === $source[$i + 1]) {
				$end = strpos($source, '*/', $i + 2);
				if (false === $end) {
					return false;
				}
				$i = $end + 1;
				continue;
			}
			if ('"' === $char || "'" === $char) {
				$quote = $char;
				continue;
			}
			if ('{' === $char) {
				++$depth;
			} elseif ('}' === $char) {
				--$depth;
				if ($depth < 0) {
					return false;
				}
			}
		}

		return null === $quote && 0 === $depth;
	}

	private function messageFor(\Throwable $error): string
	{
		$message = trim(preg_replace('/\s+/', ' ', $error->getMessage()) ?? 'Invalid CSS.');

		return '' === $message ? 'Invalid CSS.' : substr($message, 0, 240);
	}
}
