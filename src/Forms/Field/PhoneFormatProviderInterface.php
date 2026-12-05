<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Field;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.forms.phone_format_provider')]
interface PhoneFormatProviderInterface
{
	public function getCountryCode(): string;

	public function getLabel(): string;

	public function getPlaceholder(): string;

	public function validate(string $value): ?string;

	public function normalize(string $value): string;
}
