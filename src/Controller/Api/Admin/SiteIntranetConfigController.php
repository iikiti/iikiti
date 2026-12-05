<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Security\SectionAccessManager;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/admin/sites/{id}/intranet', requirements: ['id' => '\d+'])]
final readonly class SiteIntranetConfigController
{
	public function __construct(
		private SiteRepository $sites,
		private UserGroupRepository $userGroups,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private SudoModeGuard $sudoModeGuard,
		private EntityManagerInterface $entityManager,
		private SectionAccessManager $sectionAccessManager,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	#[Route('', name: 'api_admin_site_intranet_get', methods: ['GET'])]
	public function get(int $id): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($id);

		return new JsonResponse(IntranetSiteConfig::fromSite($site)->toArray());
	}

	#[Route('', name: 'api_admin_site_intranet_update', methods: ['PUT'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$site = $this->resolveAuthorizedSite($id);
		$this->sudoModeGuard->requireRecentAuthentication();

		try {
			$payload = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestHttpException('Invalid JSON payload.');
		}
		if (!\is_array($payload)) {
			throw new BadRequestHttpException('Expected JSON object.');
		}

		if (isset($payload['defaultAccessMode'])) {
			if (!\is_string($payload['defaultAccessMode']) || !\in_array(strtolower(trim($payload['defaultAccessMode'])), IntranetSiteConfig::VALID_MODES, true)) {
				throw new UnprocessableEntityHttpException(sprintf('Invalid defaultAccessMode. Must be one of: %s.', implode(', ', IntranetSiteConfig::VALID_MODES)));
			}
		}

		$before = IntranetSiteConfig::fromSite($site);
		$after = IntranetSiteConfig::fromArray($payload);

		if ([] !== $after->defaultAllowedGroupIds) {
			$siteId = (int) $site->getId();
			$found = $this->userGroups->findBy(['id' => $after->defaultAllowedGroupIds], null, null, null, ['filterBySite' => false]);
			$foundById = [];
			foreach ($found as $g) {
				if (null !== $g->getId()) {
					$foundById[(int) $g->getId()] = $g;
				}
			}
			foreach ($after->defaultAllowedGroupIds as $gid) {
				if (!isset($foundById[$gid])) {
					throw new UnprocessableEntityHttpException(sprintf('User group #%d does not exist.', $gid));
				}
				$gSiteId = (int) $foundById[$gid]->getSiteId();
				if (0 !== $gSiteId && $gSiteId !== $siteId) {
					throw new UnprocessableEntityHttpException(sprintf('User group #%d belongs to another site.', $gid));
				}
			}
		}

		$config = $site->getConfiguration();
		$rawJson = $config->getJson();
		$json = \is_array($rawJson) ? $rawJson : [];
		$json['intranet'] = $after->toArray();
		$site->setProperty(Site::CONFIGURATION_KEY, $json);
		$this->entityManager->persist($site);
		$this->entityManager->flush();

		if ($before->defaultAccessMode !== $after->defaultAccessMode || $before->defaultAllowedGroupIds !== $after->defaultAllowedGroupIds) {
			$this->sectionAccessManager->rebuildAllForSite((int) $site->getId());
		}

		$this->auditRecorder?->record(
			summary: sprintf('Updated intranet settings for site #%d', (int) $site->getId()),
			action: 'intranet_config_updated',
			objectType: 'Site',
			objectId: $site->getId(),
			beforeState: $before->toArray(),
			afterState: $after->toArray(),
			siteId: (int) $site->getId(),
		);

		return new JsonResponse($after->toArray());
	}

	private function resolveAuthorizedSite(int $id): Site
	{
		$site = $this->sites->find($id, null, null, ['filterBySite' => false]);
		if (!$site instanceof Site) {
			throw new NotFoundHttpException('Site not found.');
		}
		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			throw new AccessDeniedHttpException('You do not have permission to manage intranet settings for this site.');
		}

		return $site;
	}
}
