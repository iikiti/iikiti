<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.ecommerce.invoice_renderer')]
interface InvoiceRendererInterface
{
	public function getFormat(): string;

	public function getMimeType(): string;

	/**
	 * @param array<string, mixed> $invoiceData
	 */
	public function render(array $invoiceData): string;
}
