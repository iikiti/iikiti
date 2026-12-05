<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Mapping;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Allows core and plugins to expose additional allowlisted DbObject targets
 * for Form → Object Mapping (beyond CustomContentEntry). Privileged core
 * entities (User, Role, Site, ApiToken, ConnectedAccount) are never exposed here.
 */
#[AutoconfigureTag('iikiti.forms.object_target_provider')]
interface FormObjectTargetProviderInterface
{
	public function getTargetType(): string;

	public function getLabel(): string;

	/** @return list<array{name:string,label:string,type:string,required?:bool}> */
	public function getPropertySchema(int $siteId): array;

	/**
	 * @param array<string,mixed> $mappedValues
	 * @param array<string,mixed> $mappingConfig
	 *
	 * @return array{id:int,action:'created'|'updated'}
	 */
	public function persistMappedObject(int $siteId, array $mappedValues, array $mappingConfig): array;
}
