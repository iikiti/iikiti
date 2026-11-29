<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Target;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;

final class TemplateRevisionTarget extends AbstractBlockRevisionTarget
{
	public function __construct(EntityManagerInterface $entityManager, private readonly ContentAccessPolicy $policy)
	{
		parent::__construct($entityManager);
	}

	#[\Override]
	public function type(): string
	{
		return 'template';
	}

	#[\Override]
	public function load(int $id): ?DbObject
	{
		$target = $this->findFresh(Template::class, $id);

		return $target instanceof Template ? $target : null;
	}

	#[\Override]
	public function authorize(User $user, DbObject $target, string $action): bool
	{
		return $this->policy->canAccessTarget($user, 'template', 'read' === $action ? 'write' : $action, $target);
	}
}
