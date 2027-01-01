<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\ApiConnection;

use iikiti\CMS\Security\Attribute\RequireApiAbility;
use Symfony\Component\HttpFoundation\Request;

/**
 * Maps API routes and MCP endpoints to their required granular ability string.
 * Returns `null` when a route is unmapped so custom `ApiConnection` tokens fail closed.
 */
final class RouteAbilityResolver
{
	/** @param callable|array<int, mixed>|object|null $controller */
	public function resolveForRequest(Request $request, callable|array|object|null $controller = null): ?string
	{
		if (null !== $controller) {
			$fromAttribute = $this->resolveFromAttribute($controller);
			if (null !== $fromAttribute) {
				return $fromAttribute;
			}
		}

		return $this->resolveForEndpoint($request->getMethod(), $request->getPathInfo());
	}

	public function resolveForEndpoint(string $method, string $path, ?string $pluginSlug = null): ?string
	{
		$upperMethod = strtoupper($method);
		$isRead = in_array($upperMethod, ['GET', 'HEAD', 'OPTIONS'], true);
		$isDelete = 'DELETE' === $upperMethod;
		$normalized = rtrim($path, '/');

		// Connections
		if (str_starts_with($normalized, '/api/admin/connections')) {
			return $isRead ? 'connections:read' : 'connections:write';
		}

		// Sites
		if (str_starts_with($normalized, '/api/admin/sites')) {
			if ($isRead) {
				return 'sites:read';
			}
			if (str_ends_with($normalized, '/status')) {
				return 'sites:status';
			}
			if (str_contains($normalized, '/database/') || str_ends_with($normalized, '/provision')) {
				return 'sites:database';
			}

			return $isDelete ? 'sites:delete' : 'sites:write';
		}
		if (str_starts_with($normalized, '/api/admin/site-blueprints') || str_starts_with($normalized, '/api/admin/site-transfer') || str_starts_with($normalized, '/api/admin/control-plane')) {
			return $isRead ? 'sites:read' : 'sites:write';
		}

		// Users
		if (str_starts_with($normalized, '/api/admin/users') || str_starts_with($normalized, '/api/admin/user-groups') || str_starts_with($normalized, '/api/admin/roles')) {
			if ($isRead) {
				return 'users:read';
			}
			if (1 === preg_match('#^/api/admin/users/\d+/sites#', $normalized)) {
				return 'users:site_assign';
			}

			return $isDelete ? 'users:delete' : 'users:write';
		}

		// Settings
		if (str_starts_with($normalized, '/api/admin/settings/application')) {
			return $isRead ? 'settings:global:read' : 'settings:global:write';
		}
		if (str_starts_with($normalized, '/api/admin/settings/site')) {
			return $isRead ? 'settings:site:read' : 'settings:site:write';
		}
		if (str_starts_with($normalized, '/api/admin/settings')) {
			return $isRead ? 'settings:site:read' : 'settings:site:write';
		}
		if (str_starts_with($normalized, '/api/admin/ops/maintenance')) {
			return $isRead ? 'sites:read' : 'sites:status';
		}

		// Communications / Mail
		if (str_starts_with($normalized, '/api/admin/plugins/iikiti-communications')) {
			if (str_contains($normalized, '/transports')) {
				return $isRead ? 'mail:read' : 'mail:relays:write';
			}
			if (str_ends_with($normalized, '/resend') || str_ends_with($normalized, '/bulk-resend')) {
				return 'mail:resend';
			}
			if (str_contains($normalized, '/deliveries') || str_contains($normalized, '/backlog')) {
				return 'logs:mail:read';
			}

			return $isRead ? 'mail:read' : 'mail:send';
		}

		// Plugins
		if (str_starts_with($normalized, '/api/admin/plugins')) {
			if (1 === preg_match('#^/api/admin/plugins/([^/]+)/objects(?:/|$)#', $normalized, $matches)) {
				return sprintf('plugins.%s:%s', $matches[1], $isRead ? 'read' : 'write');
			}
			if ($isRead) {
				return 'plugins:read';
			}
			if (str_ends_with($normalized, '/enable') || str_ends_with($normalized, '/disable')) {
				return 'plugins:activate';
			}
			if (str_ends_with($normalized, '/configure') || str_ends_with($normalized, '/migrate-configuration')) {
				return 'plugins:configure';
			}
			if (str_ends_with($normalized, '/remove') || $isDelete) {
				return 'plugins:delete';
			}
			if (str_ends_with($normalized, '/install') || str_ends_with($normalized, '/update') || str_contains($normalized, '/external/')) {
				return 'plugins:install';
			}

			return 'plugins:configure';
		}

		// Pipelines
		if (str_starts_with($normalized, '/api/admin/pipelines')) {
			if ($isRead) {
				return 'pipelines:read';
			}
			if (str_ends_with($normalized, '/publish')) {
				return 'pipelines:publish';
			}
			if (str_ends_with($normalized, '/replay')) {
				return 'pipelines:replay';
			}

			return $isDelete ? 'pipelines:delete' : 'pipelines:write';
		}

		// Logs
		if (str_starts_with($normalized, '/api/admin/audit-logs')) {
			return 'logs:audit:read';
		}
		if (str_starts_with($normalized, '/api/admin/logs')) {
			return 'logs:system:read';
		}

		// Content
		if (
			str_starts_with($normalized, '/api/admin/pages') ||
			str_starts_with($normalized, '/api/admin/content-') ||
			str_starts_with($normalized, '/api/admin/assets') ||
			str_starts_with($normalized, '/api/admin/templates') ||
			str_starts_with($normalized, '/api/admin/shells') ||
			str_starts_with($normalized, '/api/editor') ||
			str_starts_with($normalized, '/api/content') ||
			str_starts_with($normalized, '/api/delivery')
		) {
			if ($isRead) {
				return 'content:read';
			}
			if (str_ends_with($normalized, '/publish')) {
				return 'content:publish';
			}

			return $isDelete ? 'content:delete' : 'content:write';
		}

		// Ops
		if (str_starts_with($normalized, '/api/admin/ops')) {
			return $isRead ? 'logs:system:read' : 'settings:global:write';
		}

		// Plugin-owned routes
		if (null !== $pluginSlug && '' !== $pluginSlug) {
			return sprintf('plugins.%s:%s', $pluginSlug, $isRead ? 'read' : 'write');
		}

		// Site-scoped settings & utilities
		if (str_starts_with($normalized, '/api/site/')) {
			return $isRead ? 'settings:site:read' : 'settings:site:write';
		}

		return null;
	}

	/** @param callable|array<int, mixed>|object $controller */
	private function resolveFromAttribute(callable|array|object $controller): ?string
	{
		try {
			if (is_array($controller) && count($controller) >= 2 && (is_object($controller[0]) || (is_string($controller[0]) && class_exists($controller[0]))) && is_string($controller[1])) {
				$method = new \ReflectionMethod($controller[0], $controller[1]);
				$attrs = $method->getAttributes(RequireApiAbility::class);
				if ([] !== $attrs) {
					return $attrs[0]->newInstance()->ability;
				}
				$class = new \ReflectionClass($controller[0]);
				$classAttrs = $class->getAttributes(RequireApiAbility::class);
				if ([] !== $classAttrs) {
					return $classAttrs[0]->newInstance()->ability;
				}
			} elseif (is_object($controller) && !$controller instanceof \Closure) {
				$class = new \ReflectionClass($controller);
				$classAttrs = $class->getAttributes(RequireApiAbility::class);
				if ([] !== $classAttrs) {
					return $classAttrs[0]->newInstance()->ability;
				}
			}
		} catch (\ReflectionException) {
			return null;
		}

		return null;
	}
}
