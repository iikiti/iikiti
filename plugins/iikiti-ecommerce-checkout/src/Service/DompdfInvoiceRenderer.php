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

		/** @var object $options */
		$options = new $optionsClass();
		if (method_exists($options, 'setIsRemoteEnabled')) {
			$options->setIsRemoteEnabled(false);
		}
		if (method_exists($options, 'setIsPhpEnabled')) {
			$options->setIsPhpEnabled(false);
		}
		if (method_exists($options, 'setIsJavascriptEnabled')) {
			$options->setIsJavascriptEnabled(false);
		}
		if (method_exists($options, 'setAllowedProtocols')) {
			$options->setAllowedProtocols([]);
		}
		if (method_exists($options, 'setChroot')) {
			$options->setChroot(sys_get_temp_dir());
		}

		/** @var object $dompdf */
		$dompdf = new $dompdfClass($options);
		if (method_exists($dompdf, 'loadHtml')) {
			$dompdf->loadHtml($html);
		}
		if (method_exists($dompdf, 'setPaper')) {
			$dompdf->setPaper('A4', 'portrait');
		}
		if (method_exists($dompdf, 'render')) {
			$dompdf->render();
		}
		if (method_exists($dompdf, 'output')) {
			$output = $dompdf->output();
			if (is_string($output)) {
				return $output;
			}
		}

		return $html;
	}
}
