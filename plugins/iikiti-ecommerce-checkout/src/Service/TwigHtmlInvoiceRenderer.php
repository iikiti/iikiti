<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use iikiti\Extension\EcommerceCore\Contract\InvoiceRendererInterface;

final readonly class TwigHtmlInvoiceRenderer implements InvoiceRendererInterface
{
	#[\Override]
	public function getFormat(): string
	{
		return 'html';
	}

	#[\Override]
	public function getMimeType(): string
	{
		return 'text/html; charset=UTF-8';
	}

	#[\Override]
	public function render(array $invoiceData): string
	{
		$number = htmlspecialchars((string) ($invoiceData['invoice_number'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$orderNumber = htmlspecialchars((string) ($invoiceData['order_number'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$total = htmlspecialchars((string) ($invoiceData['total_formatted'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		return sprintf(
			'<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Invoice %s</title></head><body><h1>Invoice %s</h1><p>Order: %s</p><p>Total: %s</p></body></html>',
			$number,
			$number,
			$orderNumber,
			$total,
		);
	}
}
