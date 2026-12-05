<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Field;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.forms.address_format_provider')]
interface AddressFormatProviderInterface
{
	public function getCountryCode(): string;

	public function getLabel(): string;

	/** @return list<array{key:string,label:string,required:bool,type?:string,options?:list<array{value:string,label:string}>,pattern?:string}> */
	public function getSubFields(): array;

	/**
	 * @param array<string,mixed> $value
	 *
	 * @return list<string> Validation error messages
	 */
	public function validate(array $value, bool $fieldRequired): array;
}
