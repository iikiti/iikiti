<?php

declare(strict_types=1);

namespace iikiti\CMS\Registry;

use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\Collections\ArrayCollection;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Manages applications stored in the database.
 * Allows access to the current application based on the request.
 */
#[AutoconfigureTag('app_registry')]
class ApplicationRegistry
{
	public function __construct(
		private EntityManagerInterface $em,
		private SiteRegistry $siteRegistry,
	) {
	}

	public function getCurrent(): Application
	{
		$app = $this->__getCurrent();

		if (null === $app) {
			throw new \Exception('No application.');
		}

		return $app;
	}

	public function hasCurrentApplication(): bool
	{
		return null !== $this->__getCurrent();
	}

	public function findCurrent(): ?Application
	{
		return $this->__getCurrent();
	}

	private function __getCurrent(): ?Application
	{
		$siteRep = $this->em->getRepository(Site::class);

		return $siteRep->getApplicationBySite($this->siteRegistry::getCurrent());
	}

	/**
	 * @return ArrayCollection<int,Application|null>
	 */
	public function getAllParents(): Collection
	{
		$parents = new ArrayCollection($this->siteRegistry::getAll())->map(
			fn (Site $site): ?Application => $this->em->getRepository(Site::class)->
				getApplicationBySite($site)
		);

		return new ArrayCollection($parents->toArray())->unique();
	}
}
