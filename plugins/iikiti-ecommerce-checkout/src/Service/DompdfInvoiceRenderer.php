<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use iikiti\Extension\EcommerceCore\Contract\InvoiceRendererInterface;

/**
 * Optional hardened async PDF invoice renderer backed by dompdf/dompdf when installed,
 * gracefully falling back to TwigHtmlInvoiceRenderer when dompdf is not present.
 */
final class DompdfInvoiceRenderer implements InvoiceRendererInterface
{
	private const MAX_HTML_BYTES = 2_097_152; // 2 MB

	public function __construct(
		private readonly TwigHtmlInvoiceRenderer $htmlRenderer,
	) {
	}

	#[\Override]
	public function getFormat(): string
	{
		return class_exists('Dompdf\\Dompdf') ? 'pdf' : $this->htmlRenderer->getFormat();
	}

	#[\Override]
	public function getMimeType(): string
	{
		return class_exists('Dompdf\\Dompdf') ? 'application/pdf' : $this->htmlRenderer->getMimeType();
	}

	/**
	 * @param array<string, mixed> $invoiceData
	 */
	#[\Override]
	public function render(array $invoiceData): string
	{
		$html = $this->htmlRenderer->render($invoiceData);
		if (strlen($html) > self::MAX_HTML_BYTES) {
			throw new \RuntimeException('Invoice HTML exceeds maximum allowed size for PDF rendering.');
		}
		$dompdfClass = 'Dompdf\\Dompdf';
		$optionsClass = 'Dompdf\\Options';
		if (!class_exists($dompdfClass) || !class_exists($optionsClass)) {
			return $html;
		}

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
