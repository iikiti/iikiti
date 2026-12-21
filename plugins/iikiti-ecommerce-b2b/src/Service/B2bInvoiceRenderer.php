<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Service;

use Twig\Environment;

/**
 * Dedicated B2B invoice renderer supporting full line items, PO number, payment terms,
 * due date, company legal name/tax ID, paid amount, and balance due.
 * Uses hardened Dompdf options when installed and falls back cleanly to HTML.
 */
final readonly class B2bInvoiceRenderer
{
	private const int MAX_HTML_BYTES = 2_097_152; // 2 MB

	public function __construct(
		private Environment $twig,
	) {
	}

	public function hasDompdf(): bool
	{
		return class_exists('Dompdf\\Dompdf') && class_exists('Dompdf\\Options');
	}

	public function getMimeType(): string
	{
		return $this->hasDompdf() ? 'application/pdf' : 'text/html; charset=UTF-8';
	}

	public function getFileExtension(): string
	{
		return $this->hasDompdf() ? 'pdf' : 'html';
	}

	/**
	 * @param array<string, mixed> $invoiceData
	 */
	public function render(array $invoiceData): string
	{
		$html = $this->twig->render('@EcommerceB2b/invoice/b2b_invoice.html.twig', $invoiceData);
		if (strlen($html) > self::MAX_HTML_BYTES) {
			throw new \RuntimeException('B2B invoice HTML exceeds maximum allowed size for rendering.');
		}

		if (!$this->hasDompdf()) {
			return $html;
		}

		$dompdfClass = 'Dompdf\\Dompdf';
		$optionsClass = 'Dompdf\\Options';
		$options = new $optionsClass();
		$options->setIsRemoteEnabled(false);
		$options->setIsPhpEnabled(false);
		$options->setIsJavascriptEnabled(false);
		$options->setAllowedProtocols([]);
		$options->setChroot(sys_get_temp_dir());

		$dompdf = new $dompdfClass($options);
		$dompdf->loadHtml($html);
		$dompdf->setPaper('A4', 'portrait');
		$dompdf->render();

		return $dompdf->output();
	}
}
