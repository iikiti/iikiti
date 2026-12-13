<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorQuickBooks\Privacy;

use iikiti\CMS\Connectors\Privacy\AbstractConnectorDataSubjectContributor;
use iikiti\CMS\Privacy\DataSubjectContributorInterface;
use iikiti\CMS\Privacy\DataSubjectIdentifier;
use iikiti\Extension\ConnectorQuickBooks\ConnectorQuickBooksBundle;

final readonly class QuickBooksDataSubjectContributor extends AbstractConnectorDataSubjectContributor implements DataSubjectContributorInterface
{
	public const string KEY = 'iikiti-connector-quickbooks.links';

	#[\Override]
	public function getContributorKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorQuickBooksBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'QuickBooks Online';
	}

	#[\Override]
	protected function resolveAdditionalEntityMatches(DataSubjectIdentifier $subject, int $siteId): array
	{
		$clauses = [];
		$params = ['siteId' => $siteId];
		if ($subject->hasUserId() && null !== $subject->userId) {
			$clauses[] = 'user_id = :userId';
			$params['userId'] = $subject->userId;
		}
		if ($subject->hasEmail() && null !== $subject->email) {
			$clauses[] = 'LOWER(customer_email) = :email';
			$params['email'] = strtolower(trim($subject->email));
		}
		if ([] === $clauses) {
			return [];
		}

		$ordersTable = $this->tableNames->resolve('ecommerce_orders');
		$orderIds = $this->connection->fetchFirstColumn(
			sprintf('SELECT id FROM %s WHERE site_id = :siteId AND (%s) LIMIT 1000', $ordersTable, implode(' OR ', $clauses)),
			$params,
		);

		return [['type' => 'order', 'ids' => array_map('strval', $orderIds)]];
	}
}
