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

	/**
	 * @param list<string|int|float|\Stringable> $items
	 */
	#[AsTwigFilter('iikiti_format_list')]
	public function formatList(
		array $items,
		string $type = 'and',
		string $width = 'wide',
		?string $contentLocale = null,
	): string {
		$intlType = match (strtolower($type)) {
			'or' => \IntlListFormatter::TYPE_OR,
			'units' => \IntlListFormatter::TYPE_UNITS,
			default => \IntlListFormatter::TYPE_AND,
		};
		$intlWidth = match (strtolower($width)) {
			'short' => \IntlListFormatter::WIDTH_SHORT,
			'narrow' => \IntlListFormatter::WIDTH_NARROW,
			default => \IntlListFormatter::WIDTH_WIDE,
		};

		return $this->formatter->formatList($items, $intlType, $intlWidth, $contentLocale);
	}

	#[AsTwigFilter('iikiti_is_rtl')]
	public function isRightToLeft(?string $locale = null): bool
	{
		return $this->formatter->isRightToLeft($locale);
	}

	/** @return 'ltr'|'rtl' */
	#[AsTwigFilter('iikiti_locale_dir')]
	public function getTextDirection(?string $locale = null): string
	{
		return $this->formatter->getTextDirection($locale);
	}
}
