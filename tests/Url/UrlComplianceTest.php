<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Url;

use PHPUnit\Framework\TestCase;

/**
 * Architecture & compliance test enforcing PHP 8.5 URI/URL usage across all
 * core (src/) and first-party plugin (plugins/) PHP files, including plugins
 * not yet listed in phpstan.neon.
 */
final class UrlComplianceTest extends TestCase
{
	public function testNoLegacyParseUrlOrFilterValidateUrlInSrcOrPlugins(): void
	{
		$root = dirname(__DIR__, 2);
		$violations = [];

		foreach ([$root.'/src', $root.'/plugins'] as $dir) {
			if (!is_dir($dir)) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			);
			/** @var \SplFileInfo $fileInfo */
			foreach ($iterator as $fileInfo) {
				if (!$fileInfo->isFile() || 'php' !== $fileInfo->getExtension()) {
					continue;
				}
				$path = $fileInfo->getPathname();
				$content = file_get_contents($path);
				if (false === $content) {
					continue;
				}
				if (false === stripos($content, 'parse_url') && false === stripos($content, 'FILTER_VALIDATE_URL')) {
					continue;
				}

				$tokens = array_values(\PhpToken::tokenize($content));
				$count = count($tokens);
				for ($i = 0; $i < $count; ++$i) {
					$token = $tokens[$i];
					if (T_STRING !== $token->id) {
						continue;
					}
					$text = $token->text;
					if ('FILTER_VALIDATE_URL' === strtoupper($text)) {
						$violations[] = sprintf('%s:%d uses FILTER_VALIDATE_URL', ltrim(substr($path, strlen($root)), '/'), $token->line);
					} elseif ('parse_url' === strtolower($text)) {
						// Confirm it is a function call (next non-whitespace token is '(') and not a method call (-> or ::).
						$prev = $this->prevSignificantToken($tokens, $i);
						$next = $this->nextSignificantToken($tokens, $i);
						if (
							null !== $next && '(' === $next->text &&
							(null === $prev || !in_array($prev->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true))
						) {
							$violations[] = sprintf('%s:%d calls parse_url()', ltrim(substr($path, strlen($root)), '/'), $token->line);
						}
					}
				}
			}
		}

		self::assertSame([], $violations, 'Legacy parse_url() and FILTER_VALIDATE_URL are prohibited in src/ and plugins/.');
	}

	/** @param list<\PhpToken> $tokens */
	private function prevSignificantToken(array $tokens, int $index): ?\PhpToken
	{
		for ($j = $index - 1; $j >= 0; --$j) {
			if (!in_array($tokens[$j]->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				return $tokens[$j];
			}
		}

		return null;
	}

	/** @param list<\PhpToken> $tokens */
	private function nextSignificantToken(array $tokens, int $index): ?\PhpToken
	{
		$count = count($tokens);
		for ($j = $index + 1; $j < $count; ++$j) {
			if (!in_array($tokens[$j]->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				return $tokens[$j];
			}
		}

		return null;
	}
}
