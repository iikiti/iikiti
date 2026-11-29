<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Twig;

use iikiti\CMS\Service\LocaleFormatter;
use Twig\Attribute\AsTwigFilter;

/** Twig filters for request-locale date, time, and numeric formatting. */
final readonly class LocaleFormatExtension
{
	public function __construct(
		private LocaleFormatter $formatter,
	) {
	}

	#[AsTwigFilter('iikiti_format_date')]
	public function formatDate(\DateTimeInterface|string $value, ?string $contentLocale = null): string
	{
		return $this->formatter->formatDate($value, $contentLocale);
	}

	#[AsTwigFilter('iikiti_format_time')]
	public function formatTime(\DateTimeInterface|string $value, ?string $contentLocale = null): string
	{
		return $this->formatter->formatTime($value, $contentLocale);
	}

	#[AsTwigFilter('iikiti_format_datetime')]
	public function formatDateTime(\DateTimeInterface|string $value, ?string $contentLocale = null): string
	{
		return $this->formatter->formatDateTime($value, $contentLocale);
	}

	#[AsTwigFilter('iikiti_format_number')]
	public function formatNumber(int|float $value, ?string $contentLocale = null): string
	{
		return $this->formatter->formatNumber($value, $contentLocale);
	}
}
