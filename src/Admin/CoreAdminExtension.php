<?php

declare(strict_types=1);

namespace iikiti\CMS\Admin;

use iikiti\CMS\ApiResource\AdminApiResource;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

/**
 * Core admin extension providing the built-in menu structure and screen
 * descriptors.
 *
 * Registers menu items for users, user groups, roles, applications, sites,
 * site groups, plugins, search, and audit logs. Plugins are discovered via
 * the plugin registry and contribute their own sections.
 */
class CoreAdminExtension implements AdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create('Dashboard', '/dashboard', 'layout-dashboard', 1000),
			AdminMenuItem::create('Users', '/users', 'users', 100),
			AdminMenuItem::create('User Groups', '/user-groups', 'users', 90),
			AdminMenuItem::create('Roles & Permissions', '/roles', 'shield', 80),
			AdminMenuItem::create('Permissions Debugger', '/security/permissions-debug', 'shield-check', 75, permission: 'ROLE_ADMIN'),
			AdminMenuItem::create('Pipelines', '/pipelines', 'git-branch', 85),
			AdminMenuItem::create('Applications', '/applications', 'server', 70),
			AdminMenuItem::create('Sites', '/sites', 'globe', 60),
			AdminMenuItem::create('Assets', '/assets', 'image', 55),
			AdminMenuItem::create('Batch Jobs', '/batches', 'activity', 54),
			AdminMenuItem::create('Schedules', '/schedules', 'clock', 53),
			AdminMenuItem::create('Site Transfer', '/site-transfer', 'arrow-right-left', 52),
			AdminMenuItem::create('Connected Accounts', '/connected-accounts', 'link', 51, permission: 'ROLE_SITE_MANAGER'),
			AdminMenuItem::create('Outbound Registry', '/outbound-registry', 'send', 50, permission: 'ROLE_EDITOR'),
			AdminMenuItem::create('Data Export', '/data-export', 'download', 49, permission: 'ROLE_EDITOR'),
			AdminMenuItem::create('Firewall', '/security/firewall', 'shield-alert', 25),
			AdminMenuItem::create('Operations & Health', '/ops', 'heart-pulse', 22, permission: 'ROLE_SITE_MANAGER'),
			AdminMenuItem::create('Pages', '/content/pages', 'file-text', 38, permission: 'Page:read'),
			AdminMenuItem::create('Taxonomies', '/content/taxonomies', 'tags', 37, permission: 'Taxonomy:read'),
			AdminMenuItem::create('Menus', '/content/menus', 'menu', 37, permission: 'NavigationMenu:read'),
			AdminMenuItem::create('Content Types', '/content/content-types', 'boxes', 36, permission: 'ContentTypeDefinition:read'),
			AdminMenuItem::create('Templates', '/admin/templates', 'layout-template', 35),
			AdminMenuItem::create('Layouts', '/admin/layouts', 'panels-top-left', 34),
			AdminMenuItem::create('Reusable Blocks', '/content/reusable-blocks', 'blocks', 34, permission: 'ReusableBlock:read'),
			AdminMenuItem::create('Revisions', '/content/revisions', 'history', 33),
			AdminMenuItem::create('Broken References', '/content/broken-references', 'unlink', 32, permission: 'ROLE_EDITOR'),
			AdminMenuItem::create('Search & Replace', '/content/search-replace', 'replace', 31),
			AdminMenuItem::create('Site Groups', '/site-groups', 'layers', 50),
			AdminMenuItem::create('Plugins', '/plugins', 'puzzle', 40, [
				AdminMenuItem::create('Installed', '/plugins'),
				AdminMenuItem::create('Store', '/plugins/store'),
				AdminMenuItem::create('Connectors', '/connectors'),
			]),
			AdminMenuItem::create('Search', '/search/indexes', 'search', 30, [
				AdminMenuItem::create('Indexes', '/search/indexes'),
				AdminMenuItem::create('Filters', '/search/filters'),
				AdminMenuItem::create('Merchandising', '/search/merchandising'),
				AdminMenuItem::create('Site Groups', '/search/site-groups'),
			]),
			AdminMenuItem::create('Audit Log', '/audit-log', 'history', 20),
			AdminMenuItem::create('Settings', '/settings', 'settings', 15),
		];
	}

	public function getResources(): array
	{
		return [
			AdminApiResource::create('users', '/api/admin/users', 'Users'),
			AdminApiResource::create('user-groups', '/api/admin/user-groups', 'User Groups'),
			AdminApiResource::create('roles', '/api/admin/roles', 'Roles'),
			AdminApiResource::create('applications', '/api/applications', 'Applications'),
			AdminApiResource::create('sites', '/api/sites', 'Sites'),
			AdminApiResource::create('assets', '/api/admin/assets', 'Assets'),
			AdminApiResource::create('site-groups', '/api/admin/site-groups', 'Site Groups'),
			AdminApiResource::create('plugins', '/api/admin/plugins', 'Plugins'),
			AdminApiResource::create('search', '/api/admin/search/indexes', 'Search'),
			AdminApiResource::create('audit-logs', '/api/admin/audit-logs', 'Audit Log'),
			AdminApiResource::create('firewall-ip-rules', '/api/admin/security/firewall/ip-rules', 'Firewall'),
			AdminApiResource::create('block-widgets', '/api/admin/block-widgets', 'Block Widgets'),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(path: '/dashboard', title: 'Dashboard', type: 'custom', component: 'Dashboard', description: 'System overview and quick actions'),
			new AdminScreen(path: '/connectors', title: 'Connectors', type: 'custom', component: 'Connectors', description: 'Manage native CRM, chat, and accounting connector bindings and sync logs'),
			new AdminScreen(path: '/pipelines', title: 'Pipelines', type: 'custom', component: 'Pipelines', description: 'Visual node-graph pipelines for interactive flows, server automations, and browser scripts'),
			new AdminScreen(path: '/users', title: 'Users', type: 'list', apiPath: '/admin/users', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'username', 'label' => 'Username'],
					['key' => 'emails', 'label' => 'Email'],
					['key' => 'groupIds', 'label' => 'Groups'],
				],
			]),
			new AdminScreen(path: '/user-groups', title: 'User Groups', type: 'list', apiPath: '/admin/user-groups', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'label', 'label' => 'Label'],
					['key' => 'isSystem', 'label' => 'System'],
					['key' => 'isHidden', 'label' => 'Hidden'],
					['key' => 'userCount', 'label' => 'Members'],
				],
			]),
			new AdminScreen(path: '/roles', title: 'Roles & Permissions', type: 'custom', component: 'Roles'),
			new AdminScreen(path: '/security/permissions-debug', title: 'Permissions Debugger', type: 'custom', component: 'PermissionsDebug', description: 'Visual ACL matrix, read-only Explain Access simulator, and audited View As User impersonation', permission: 'ROLE_ADMIN'),
			new AdminScreen(path: '/applications', title: 'Applications', type: 'list', apiPath: '/applications', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
				],
			]),
			new AdminScreen(path: '/sites', title: 'Sites', type: 'custom', apiPath: '/sites', component: 'Sites', description: 'Manage sites, domains, and create new sites from curated blueprints'),
			new AdminScreen(path: '/assets', title: 'Digital Assets', type: 'custom', component: 'Assets'),
			new AdminScreen(path: '/batches', title: 'Batch Jobs', type: 'custom', component: 'Batches'),
			new AdminScreen(path: '/schedules', title: 'Schedules', type: 'custom', component: 'Schedules'),
			new AdminScreen(path: '/site-transfer', title: 'Site Transfer', type: 'custom', component: 'SiteTransfer'),
			new AdminScreen(path: '/admin/templates', title: 'Templates', type: 'custom', component: 'Templates', description: 'Manage page templates, layouts, regions, and assignment rules'),
			new AdminScreen(path: '/admin/layouts', title: 'Layouts', type: 'custom', component: 'Layouts', description: 'Manage global headers, footers, sidebars, and dialogs'),
			new AdminScreen(path: '/site-groups', title: 'Site Groups', type: 'list', apiPath: '/admin/site-groups', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'label', 'label' => 'Label'],
					['key' => 'siteIds', 'label' => 'Sites'],
				],
			]),
			new AdminScreen(path: '/plugins', title: 'Plugins', type: 'custom', component: 'Plugins'),
			new AdminScreen(path: '/plugins/store', title: 'Plugin Store', type: 'custom', component: 'PluginStore'),
			new AdminScreen(path: '/search/indexes', title: 'Search Indexes', type: 'list', apiPath: '/admin/search/indexes', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'handle', 'label' => 'Handle'],
					['key' => 'status', 'label' => 'Status'],
				],
			]),
			new AdminScreen(path: '/search/filters', title: 'Search Filters', type: 'list', apiPath: '/admin/search/filters', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'visibility', 'label' => 'Visibility'],
				],
			]),
			new AdminScreen(path: '/search/site-groups', title: 'Search Site Groups', type: 'list', apiPath: '/admin/search/site-groups', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
				],
			]),
			new AdminScreen(
				path: '/search/merchandising',
				title: 'Search Merchandising',
				type: 'custom',
				component: 'SearchMerchandising',
				description: 'Configure per-site synonyms, typo overrides, pinned/buried results, and scheduled search banners.',
			),
			// Custom component: the list shows human summaries and the detail view
			// is addressed by #/audit-log?id=N, which the generic list cannot do.
			new AdminScreen(path: '/audit-log', title: 'Audit Log', type: 'custom', apiPath: '/admin/audit-logs', component: 'AuditLog'),
			new AdminScreen(path: '/content/pages', title: 'Pages', type: 'custom', component: 'Pages', description: 'Manage hierarchical pages, URLs, and localized variants', permission: 'Page:read'),
			new AdminScreen(path: '/content/taxonomies', title: 'Taxonomies', type: 'custom', component: 'Taxonomies', description: 'Manage hierarchical categories and flat tag vocabularies', permission: 'Taxonomy:read'),
			new AdminScreen(path: '/content/menus', title: 'Navigation Menus', type: 'custom', component: 'Menus', description: 'Manage site navigation menus, locations, and hierarchical link trees', permission: 'NavigationMenu:read'),
			new AdminScreen(path: '/content/content-types', title: 'Content Types', type: 'custom', component: 'ContentTypes', description: 'Define custom content types and field schemas', permission: 'ContentTypeDefinition:read'),
			new AdminScreen(path: '/content/revisions', title: 'Content Revisions', type: 'custom', component: 'ContentRevisions', description: 'Inspect immutable snapshots, compare diffs, and restore drafts'),
			new AdminScreen(path: '/content/broken-references', title: 'Broken References', type: 'custom', component: 'BrokenReferences', description: 'Review broken cross-entity links, embeds, redirects, and menu items', permission: 'ROLE_EDITOR'),
			new AdminScreen(path: '/content/reusable-blocks', title: 'Reusable Blocks', type: 'custom', component: 'ReusableBlocks', description: 'Manage Synced Components and Starter Patterns across the site', permission: 'ReusableBlock:read'),
			new AdminScreen(path: '/content/search-replace', title: 'Search & Replace', type: 'custom', component: 'SearchReplace', description: 'Preview and replace text across content, creating new revisions'),
			new AdminScreen(path: '/security/firewall', title: 'Firewall', type: 'custom', component: 'Firewall', description: 'Manage IP rules, rate limits, Layer 7 DoS protections, bot/AI policies, and WAF rules'),
			new AdminScreen(path: '/ops', title: 'Operations & Health', type: 'custom', component: 'OpsConsole', description: 'Maintenance mode, system health probes, failed queue DLQ, partitions, and expiry alerts', permission: 'ROLE_SITE_MANAGER'),
			new AdminScreen(path: '/settings', title: 'Settings', type: 'custom', component: 'SettingsCenter', description: 'Manage application, site, plugin, and personal settings with revision history'),
			new AdminScreen(path: '/settings/delivery', title: 'Delivery & Static Export', type: 'custom', component: 'DeliverySettings', description: 'Manage Headless Delivery tokens, preview origins, CORS, and static export targets', permission: 'ROLE_SITE_MANAGER'),
			new AdminScreen(path: '/notifications', title: 'Notifications', type: 'custom', component: 'Notifications', description: 'View and manage your in-app notifications'),
			new AdminScreen(path: '/notifications/preferences', title: 'Notification Preferences', type: 'custom', component: 'NotificationPreferences', description: 'Configure per-category notification channels and digest schedules'),
			new AdminScreen(path: '/data-export', title: 'Data Export', type: 'custom', component: 'DataExport', description: 'Export objects, content types, events, attendees, orders, products, forms, and comments as CSV, Excel (.xlsx), or JSON', permission: 'ROLE_EDITOR'),
		];
	}
}
