<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Ocr;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Local OCR & PDF rasterization using `pdftotext`, `pdftoppm`, and `tesseract`.
 * Runs all external binaries via argument arrays with strict timeouts and
 * guaranteed temporary directory cleanup.
 */
class LocalTesseractOcrExtractor
{
	public function __construct(
		private readonly Filesystem $filesystem = new Filesystem(),
	) {
	}

	public function isAvailable(): bool
	{
		return $this->hasBinary('tesseract') && $this->hasBinary('pdftoppm');
	}

	public function isTesseractAvailable(): bool
	{
		return $this->hasBinary('tesseract');
	}

	public function isPdftoppmAvailable(): bool
	{
		return $this->hasBinary('pdftoppm');
	}

	public function extractPdfTextLayer(string $pdfPath, int $maxPages, int $maxBytes = 500000): string
	{
		$tempDir = sys_get_temp_dir().'/iikiti_ocr_txt_'.bin2hex(random_bytes(8));
		$this->filesystem->mkdir($tempDir, 0o700);
		$tempTxt = $tempDir.'/extracted.txt';
		try {
			$process = new Process([
				'pdftotext',
				'-f', '1',
				'-l', (string) max(1, $maxPages),
				'-enc', 'UTF-8',
				'-nopgbrk',
				$pdfPath,
				$tempTxt,
			]);
			$process->setTimeout(30)->mustRun();
			$raw = is_file($tempTxt) ? file_get_contents($tempTxt, false, null, 0, max(1, $maxBytes)) : '';

			return is_string($raw) ? $this->scrubUtf8($raw) : '';
		} finally {
			$this->filesystem->remove($tempDir);
		}
	}

	/**
	 * Renders PDF pages 1..$maxPages as 150 DPI PNGs (capped at 2048px longest
	 * side) in a private `0700` temporary directory.
	 *
	 * @return array{tempDir:string,pages:list<string>}
	 */
	public function renderPdfPages(string $pdfPath, int $maxPages): array
	{
		$tempDir = sys_get_temp_dir().'/iikiti_pdf_pages_'.bin2hex(random_bytes(8));
		$this->filesystem->mkdir($tempDir, 0o700);

		try {
			$prefix = $tempDir.'/page';
			$process = new Process([
				'pdftoppm',
				'-png',
				'-r', '150',
				'-scale-to', '2048',
				'-f', '1',
				'-l', (string) max(1, $maxPages),
				$pdfPath,
				$prefix,
			]);
			$process->setTimeout(30)->mustRun();

			$globResult = glob($tempDir.'/page-*.png');
			$pages = is_array($globResult) ? $globResult : [];
			natsort($pages);

			return [
				'tempDir' => $tempDir,
				'pages' => array_values($pages),
			];
		} catch (\Throwable $exception) {
			$this->filesystem->remove($tempDir);

			throw $exception;
		}
	}

	public function ocrImageFile(string $imagePath, string $languages): string
	{
		$process = new Process([
			'tesseract',
			$imagePath,
			'stdout',
			'-l', $languages,
		]);
		$process->setTimeout(30)->mustRun();

		return $this->scrubUtf8($process->getOutput());
	}

	/**
	 * @param list<string> $pagePaths
	 */
	public function ocrPages(array $pagePaths, string $languages, int $maxBytes, int $deadlineSeconds = 120): string
	{
		$chunks = [];
		$totalBytes = 0;
		$deadline = microtime(true) + max(5, $deadlineSeconds);

		foreach ($pagePaths as $index => $pagePath) {
			if (microtime(true) >= $deadline) {
				break;
			}
			$pageText = trim($this->ocrImageFile($pagePath, $languages));
			if ('' === $pageText) {
				continue;
			}
			$entry = sprintf("--- Page %d ---\n%s", $index + 1, $pageText);
			$entryBytes = strlen($entry);
			if ($totalBytes + $entryBytes > $maxBytes) {
				$remaining = max(0, $maxBytes - $totalBytes);
				if ($remaining > 0) {
					$chunks[] = mb_strcut($entry, 0, $remaining, 'UTF-8');
				}
				break;
			}
			$chunks[] = $entry;
			$totalBytes += $entryBytes + 2;
		}

		return trim(implode("\n\n", $chunks));
	}

	public function cleanupDirectory(string $tempDir): void
	{
		$this->filesystem->remove($tempDir);
	}

	private function hasBinary(string $binary): bool
	{
		$process = new Process(['which', $binary]);
		$process->setTimeout(5);
		$process->run();

		return $process->isSuccessful() && '' !== trim($process->getOutput());
	}

	private function scrubUtf8(string $text): string
	{
		$clean = mb_scrub(str_replace("\0", '', $text), 'UTF-8');

		return trim($clean);
	}
}
