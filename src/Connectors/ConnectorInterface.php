<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.connector')]
interface ConnectorInterface
{
	public function getKey(): string;

	public function getPluginSlug(): string;

	public function getLabel(): string;

	/** @return 'chat'|'crm'|'accounting' */
	public function getCategory(): string;

	public function getConnectedAccountProviderKey(): string;

	/** @return list<'outbound'|'inbound'|'bidirectional'> */
	public function getSupportedDirections(): array;

	/** @return array<string,mixed> */
	public function getConfigSchema(): array;

	public function testConnection(ConnectorBinding $binding, ConnectedAccount $account): ConnectorTestResult;
}
