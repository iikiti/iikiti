<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Document;

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Hardened Dompdf renderer for form receipts and contracts.
 *
 * Security invariants:
 * - Remote fetching disabled (`isRemoteEnabled = false`).
 * - PHP execution disabled (`isPhpEnabled = false`).
 * - JavaScript disabled (`isJavascriptEnabled = false`).
 * - Protocols locked down to local chroot `file://` ONLY when a per-render
 *   `0700` chroot directory is supplied for validated PNG signature embeds;
 *   otherwise `allowedProtocols = []`.
 * - `http://`, `https://`, `phar://`, and `data://` are always blocked.
 */
final class DompdfFormDocumentRenderer implements FormDocumentRendererInterface
{
	public const int MAX_HTML_BYTES = 2_097_152; // 2 MiB

	/** @var list<string> */
	public const array ALLOWED_PAPERS = ['A4', 'letter', 'legal'];

	/** @var list<string> */
	public const array ALLOWED_ORIENTATIONS = ['portrait', 'landscape'];

	#[\Override]
	public function getFormat(): string
	{
		return 'pdf';
	}

	#[\Override]
	public function getMimeType(): string
	{
		return 'application/pdf';
	}

	#[\Override]
	public function renderHtml(
		string $html,
		string $paperSize = 'A4',
		string $orientation = 'portrait',
		?string $chrootDir = null,
	): string {
		if (strlen($html) > self::MAX_HTML_BYTES) {
			throw new \InvalidArgumentException('Document HTML exceeds maximum allowed size (2 MiB).');
		}

		$normalizedPaper = in_array($paperSize, self::ALLOWED_PAPERS, true) ? $paperSize : 'A4';
		$normalizedOrientation = in_array($orientation, self::ALLOWED_ORIENTATIONS, true) ? $orientation : 'portrait';

		$options = new Options();
		$options->setIsRemoteEnabled(false);
		$options->setIsPhpEnabled(false);
		$options->setIsJavascriptEnabled(false);
		$options->setIsFontSubsettingEnabled(true);

		if (null !== $chrootDir && is_dir($chrootDir)) {
			$realChroot = realpath($chrootDir);
			if (false === $realChroot) {
				throw new \RuntimeException('Invalid PDF chroot directory.');
			}
			$options->setChroot([$realChroot]);
			$options->setAllowedProtocols(['file://' => ['rules' => []]]);
		} else {
			$options->setChroot([sys_get_temp_dir()]);
			$options->setAllowedProtocols([]);
		}

		$dompdf = new Dompdf($options);
		$dompdf->loadHtml($html, 'UTF-8');
		$dompdf->setPaper($normalizedPaper, $normalizedOrientation);
		$dompdf->render();

		$output = $dompdf->output();
		if ('' === $output || !str_starts_with($output, '%PDF-')) {
			throw new \RuntimeException('PDF renderer failed to produce a valid PDF document.');
		}

		return $output;
	}
}
