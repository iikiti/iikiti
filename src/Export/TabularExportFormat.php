<?php

declare(strict_types=1);

namespace iikiti\CMS\Export;

enum TabularExportFormat: string
{
	case Csv = 'csv';
	case Xlsx = 'xlsx';
	case Json = 'json';

	public static function fromQuery(?string $raw, self $default = self::Csv): self
	{
		if (null === $raw || '' === trim($raw)) {
			return $default;
		}

		$normalized = strtolower(trim($raw));
		$format = self::tryFrom($normalized);
		if (null === $format) {
			throw new \InvalidArgumentException(sprintf('Unsupported export format "%s". Allowed formats: csv, xlsx, json.', $raw));
		}

		return $format;
	}

	public function contentType(): string
	{
		return match ($this) {
			self::Csv => 'text/csv; charset=utf-8',
			self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			self::Json => 'application/json; charset=utf-8',
		};
	}

	public function fileExtension(): string
	{
		return $this->value;
	}
}
