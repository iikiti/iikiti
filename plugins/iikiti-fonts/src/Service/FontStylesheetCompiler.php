<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Service;

use iikiti\CMS\Profiler\ProfilerTimer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Compiles content-hashed `@font-face` stylesheets to
 * `public/build/fonts/f.<8hex>.css` so `public/.htaccess` applies immutable
 * caching (`Cache-Control: public, max-age=31536000, immutable`) with zero
 * inline `<style>` CSP friction.
 */
final readonly class FontStylesheetCompiler
{
	public const string PUBLIC_PREFIX = '/build/fonts/';

	private string $outputDir;

	public function __construct(
		#[Autowire('%kernel.project_dir%')]
		string $projectDir = '',
		private ?LoggerInterface $logger = null,
		private ?ProfilerTimer $timer = null,
		?string $outputDirOverride = null,
	) {
		$this->outputDir = $outputDirOverride ??
			('' !== $projectDir ? rtrim($projectDir, '/').'/public/build/fonts' : sys_get_temp_dir().'/iikiti-fonts-css');
	}

	/**
	 * Writes (if missing) a content-hashed CSS file containing `@font-face` rules
	 * and returns its public href (`/build/fonts/f.<8hex>.css`), or `null` if empty/unwritable.
	 */
	public function compile(string $css): ?string
	{
		if ('' === trim($css)) {
			return null;
		}

		$this->assertSafeCssOutput($css);

		$run = function () use ($css): ?string {
			$hash = substr(hash('sha256', $css), 0, 16);
			$filename = sprintf('f.%s.css', $hash);
			$targetPath = $this->outputDir.'/'.$filename;
			$href = self::PUBLIC_PREFIX.$filename;

			if (!is_file($targetPath) && !$this->atomicWrite($targetPath, $css)) {
				return null;
			}

			return $href;
		};

		return null !== $this->timer ?
			$this->timer->measure('iikiti.fonts.compile_css', $run, 'iikiti.render') :
			$run();
	}

	private function assertSafeCssOutput(string $css): void
	{
		if (1 === preg_match('/<\/style|<\/script|@import|javascript:/i', $css)) {
			throw new \RuntimeException('Unsafe token detected in compiled font stylesheet output.');
		}
	}

	private function atomicWrite(string $targetPath, string $contents): bool
	{
		if (!is_dir($this->outputDir) && !@mkdir($this->outputDir, 0o775, true) && !is_dir($this->outputDir)) {
			$this->logger?->warning('Unable to create font stylesheet output directory.', ['dir' => $this->outputDir]);

			return false;
		}

		$tmpPath = sprintf('%s/.tmp.%s', $this->outputDir, bin2hex(random_bytes(8)));
		$handle = @fopen($tmpPath, 'xb');
		if (false === $handle) {
			return false;
		}

		try {
			$written = fwrite($handle, $contents);
			fflush($handle);
		} finally {
			fclose($handle);
		}

		if (false === $written || $written !== strlen($contents)) {
			@unlink($tmpPath);

			return false;
		}

		@chmod($tmpPath, 0o644);
		if (!@rename($tmpPath, $targetPath)) {
			@unlink($tmpPath);

			return is_file($targetPath);
		}

		return true;
	}
}
