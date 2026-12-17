<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use iikiti\CMS\Audit\AuditRecorder;

/**
 * Generates downloadable customer invoices for owned orders.
 */
final readonly class CustomerInvoiceService
{
	public function __construct(
		private CustomerOrderQueryService $orderQuery,
		private DompdfInvoiceRenderer $invoiceRenderer,
		private AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * @return array{content: string, mimeType: string, filename: string}|null
	 */
	public function renderInvoiceForCustomer(int $siteId, int $userId, string $orderNumber): ?array
	{
		$detail = $this->orderQuery->getOrderDetail($siteId, $userId, $orderNumber);
		if (null === $detail) {
			return null;
		}

		$currency = (string) $detail['currencyCode'];
		$totalMinor = (int) $detail['totalMinor'];
		$formattedTotal = sprintf('%s %.2f', $currency, $totalMinor / 100);
		$replaced = preg_replace('/[^A-Za-z0-9_-]/', '-', $orderNumber);
		$safeNumber = is_string($replaced) && '' !== $replaced ? $replaced : 'order';

		$invoiceData = [
			'invoice_number' => 'INV-'.$orderNumber,
			'order_number' => $orderNumber,
			'total_formatted' => $formattedTotal,
			'items' => $detail['items'],
			'adjustments' => $detail['adjustments'],
			'created_at' => $detail['createdAt'],
		];

		$content = $this->invoiceRenderer->render($invoiceData);
		$mimeType = $this->invoiceRenderer->getMimeType();
		$ext = str_contains($mimeType, 'pdf') ? 'pdf' : 'html';

		$this->auditRecorder->record(
			sprintf('Customer downloaded invoice for order %s', $orderNumber),
			'ecom_invoice_downloaded',
			'ecommerce_order',
			(int) $detail['id'],
			['order_number' => $orderNumber],
			siteId: $siteId,
		);

		return [
			'content' => $content,
			'mimeType' => $mimeType,
			'filename' => sprintf('invoice-%s.%s', $safeNumber, $ext),
		];
	}
}
