<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;

/**
 * Batched viewer ACL filter for related content candidates (O(1) queries per request).
 */
final readonly class RelatedItemAccessFilter
{
	public function __construct(
		private SectionAccessEvaluator $sectionAccessEvaluator,
	) {
	}

	/**
	 * @param list<DbObject> $objects
	 *
	 * @return list<DbObject>
	 */
	public function filter(array $objects, ?User $viewer, ?Site $site): array
	{
		if ([] === $objects) {
			return [];
		}

		$hasPages = false;
		$folderIds = [];
		$hasOther = false;
		foreach ($objects as $object) {
			if ($object instanceof Page) {
				$hasPages = true;
			} elseif ($object instanceof AbstractDigitalAsset) {
				$folderId = (int) ($object->getFolder()?->getId() ?? 0);
				if ($folderId > 0) {
					$folderIds[] = $folderId;
				} else {
					$hasOther = true;
				}
			} else {
				$hasOther = true;
			}
		}

		$pageFilter = $hasPages ? $this->sectionAccessEvaluator->getPageAccessFilterForDql($viewer, $site) : null;
		$folderDecisions = [] !== $folderIds ? $this->sectionAccessEvaluator->evaluateFolderModes($viewer, $folderIds, $site) : [];
		$siteDefaultDecision = $hasOther ? $this->sectionAccessEvaluator->evaluateSiteDefault($viewer, $site) : null;

		$pageIdLookup = null !== $pageFilter ? array_fill_keys($pageFilter['ids'], true) : [];

		$visible = [];
		foreach ($objects as $object) {
			if ($object instanceof Page && null !== $pageFilter) {
				$id = (int) ($object->getId() ?? 0);
				$allowed = match ($pageFilter['mode']) {
					'allow_all' => true,
					'deny_list' => !isset($pageIdLookup[$id]),
					'allow_list' => isset($pageIdLookup[$id]),
				};
				if ($allowed) {
					$visible[] = $object;
				}
				continue;
			}

			if ($object instanceof AbstractDigitalAsset) {
				$folderId = (int) ($object->getFolder()?->getId() ?? 0);
				$decision = $folderId > 0 ?
					($folderDecisions[$folderId] ?? SectionAccessDecision::DENY_FORBIDDEN) :
					($siteDefaultDecision ?? SectionAccessDecision::DENY_FORBIDDEN);
				if (SectionAccessDecision::ALLOW === $decision) {
					$visible[] = $object;
				}
				continue;
			}

			if (SectionAccessDecision::ALLOW === $siteDefaultDecision) {
				$visible[] = $object;
			}
		}

		return $visible;
	}
}
