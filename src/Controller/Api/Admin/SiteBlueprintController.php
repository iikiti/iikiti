<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Transfer\Blueprint\SiteBlueprint;
use iikiti\CMS\Transfer\Blueprint\SiteBlueprintProvisioner;
use iikiti\CMS\Transfer\Blueprint\SiteBlueprintRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/site-blueprints', name: 'api_admin_site_blueprints_')]
final class SiteBlueprintController extends AppController
{
	#[Route('', name: 'list', methods: ['GET'])]
	public function list(SiteBlueprintRegistry $registry, PluginManager $pluginManager): JsonResponse
	{
		if (null === $this->adminUser()) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$canCreate = $this->canCreateSite();
		$installed = $pluginManager->getInstalled();
		$items = [];
		foreach ($registry->all() as $blueprint) {
			$items[] = $canCreate ?
				$blueprint->toArray(
					$registry->summarizeCounts($blueprint),
					$this->enrichPlugins($blueprint, $installed),
				) :
				[
					'slug' => $blueprint->slug,
					'name' => $blueprint->name,
					'description' => $blueprint->description,
				];
		}

		return $this->json([
			'blueprints' => $items,
			'canCreateSite' => $canCreate,
		]);
	}

	#[Route('/{slug}', name: 'detail', requirements: ['slug' => '[a-z0-9-]{1,64}'], methods: ['GET'])]
	public function detail(string $slug, SiteBlueprintRegistry $registry, PluginManager $pluginManager): JsonResponse
	{
		if (null === $this->adminUser() || !$this->canCreateSite()) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		try {
			$blueprint = $registry->get($slug);
		} catch (\InvalidArgumentException) {
			return $this->json(['error' => 'Blueprint not found.'], Response::HTTP_NOT_FOUND);
		}

		$bundle = $registry->readBundle($blueprint);
		$outline = [];
		$counts = [];
		foreach ($bundle['records'] as $record) {
			$type = (string) ($record['type'] ?? '');
			$short = str_starts_with($type, 'table:') ?
				substr($type, 6) :
				(false !== ($pos = strrpos($type, '\\')) ? substr($type, $pos + 1) : $type);
			if ('Site' === $short) {
				continue;
			}
			$counts[$short] = ($counts[$short] ?? 0) + 1;
			$props = is_array($record['properties'] ?? null) ? $record['properties'] : [];
			$label = $props['title'] ?? $props['name'] ?? $props['label'] ?? ($record['fields']['slug'] ?? $short);
			$outline[$short][] = is_scalar($label) ? (string) $label : $short;
		}
		ksort($outline);
		ksort($counts);

		$payload = $blueprint->toArray(
			$counts,
			$this->enrichPlugins($blueprint, $pluginManager->getInstalled()),
		);
		$payload['outline'] = $outline;
		$payload['canCreateSite'] = $this->canCreateSite();

		return $this->json($payload);
	}

	#[Route('/{slug}/create-site', name: 'create_site', requirements: ['slug' => '[a-z0-9-]{1,64}'], methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function createSite(
		string $slug,
		Request $request,
		SiteBlueprintRegistry $registry,
		SiteBlueprintProvisioner $provisioner,
	): JsonResponse {
		$user = $this->adminUser();
		if (null === $user || !$this->canCreateSite()) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		if (!$registry->has($slug)) {
			return $this->json(['error' => 'Blueprint not found.'], Response::HTTP_NOT_FOUND);
		}

		try {
			$data = $request->toArray();
		} catch (\Throwable) {
			return $this->json(['error' => 'Invalid JSON request body.'], Response::HTTP_BAD_REQUEST);
		}

		$name = is_string($data['name'] ?? null) ? $data['name'] : '';
		$domain = is_string($data['domain'] ?? null) ? $data['domain'] : '';
		$plugins = null;
		if (array_key_exists('plugins', $data)) {
			if (!is_array($data['plugins'])) {
				return $this->json(['error' => 'Field "plugins" must be an array of plugin slugs.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			$plugins = [];
			foreach ($data['plugins'] as $pluginSlug) {
				if (is_string($pluginSlug) && '' !== trim($pluginSlug)) {
					$plugins[] = trim($pluginSlug);
				}
			}
		}
		$activateDefaults = array_key_exists('activateRecommendedPlugins', $data) ? (bool) $data['activateRecommendedPlugins'] : true;
		$scheme = $request->getScheme();

		try {
			$result = $provisioner->provision(
				blueprintSlug: $slug,
				siteName: $name,
				domain: $domain,
				actor: $user,
				pluginsToActivate: $plugins,
				activateRecommendedDefaults: $activateDefaults,
				actorType: 'user',
				scheme: $scheme,
			);

			return $this->json($result->toArray(), Response::HTTP_CREATED);
		} catch (\DomainException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\RuntimeException $exception) {
			if (409 === $exception->getCode()) {
				return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
			}

			return $this->json(['error' => 'Unable to create site from blueprint.'], Response::HTTP_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * @param array<string, array{manifest: \iikiti\CMS\Plugin\PluginManifest, path: string}> $installed
	 *
	 * @return list<array{slug: string, name: string, installed: bool, activeByDefault: bool}>
	 */
	private function enrichPlugins(SiteBlueprint $blueprint, array $installed): array
	{
		$out = [];
		foreach ($blueprint->recommendedPlugins as $slug) {
			$entry = $installed[$slug] ?? null;
			$isInstalled = null !== $entry;
			$out[] = [
				'slug' => $slug,
				'name' => $isInstalled ? $entry['manifest']->name : $slug,
				'installed' => $isInstalled,
				'activeByDefault' => $isInstalled,
			];
		}

		return $out;
	}

	private function canCreateSite(): bool
	{
		return $this->isGranted('ROLE_SUPER_ADMIN') || $this->isGranted('ROLE_SYSTEM');
	}

	private function adminUser(): ?User
	{
		$user = $this->getUser();

		return $user instanceof User && $this->isGranted('ROLE_ADMIN') ? $user : null;
	}
}
