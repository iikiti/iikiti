<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Document;

interface FormDocumentRendererInterface
{
	public function getFormat(): string;

	public function getMimeType(): string;

	/**
	 * Renders pre-escaped HTML into document bytes.
	 * When `$chrootDir` is provided, implementations may only read local files inside that directory.
	 */
	public function renderHtml(
		string $html,
		string $paperSize = 'A4',
		string $orientation = 'portrait',
		?string $chrootDir = null,
	): string;
}
