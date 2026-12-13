<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Table;

use iikiti\CMS\Query\Table\TableAuditPolicy;
use iikiti\CMS\Query\Table\TableColumnDefinition;
use iikiti\CMS\Query\Table\TableDefinition;
use iikiti\CMS\Query\Table\TableExportPolicy;
use iikiti\CMS\Query\Table\TableProviderInterface;
use iikiti\Extension\EcommerceReviews\EcommerceReviewsBundle;

final class ReviewsTableProvider implements TableProviderInterface
{
	/** @return list<TableDefinition> */
	#[\Override]
	public static function getTables(): array
	{
		return [
			new TableDefinition(
				name: 'ecommerce_product_review_meta',
				owner: EcommerceReviewsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Product Review Metadata',
				exportPolicy: TableExportPolicy::EXCLUDED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::ENABLED,
				columns: [
					new TableColumnDefinition('id', 'bigint', 'ID'),
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('comment_id', 'bigint', 'Comment ID'),
					new TableColumnDefinition('product_id', 'bigint', 'Product ID'),
					new TableColumnDefinition('author_key', 'string', 'Author Key', sensitive: true),
					new TableColumnDefinition('rating', 'integer', 'Rating'),
					new TableColumnDefinition('verified_buyer', 'boolean', 'Verified Buyer'),
					new TableColumnDefinition('verified_order_id', 'bigint', 'Verified Order ID'),
				],
			),
			new TableDefinition(
				name: 'ecommerce_product_rating_summary',
				owner: EcommerceReviewsBundle::PLUGIN_SLUG,
				label: 'E-Commerce Product Rating Summary',
				exportPolicy: TableExportPolicy::SITE_SCOPED,
				siteColumn: 'site_id',
				auditPolicy: TableAuditPolicy::DISABLED,
				columns: [
					new TableColumnDefinition('site_id', 'bigint', 'Site ID'),
					new TableColumnDefinition('product_id', 'bigint', 'Product ID'),
					new TableColumnDefinition('approved_count', 'integer', 'Approved Count'),
					new TableColumnDefinition('verified_count', 'integer', 'Verified Count'),
					new TableColumnDefinition('average_rating', 'decimal', 'Average Rating'),
				],
			),
		];
	}
}
