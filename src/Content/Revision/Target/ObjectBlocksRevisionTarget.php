<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Target;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\UnknownDbObject;

/** Block tree (`dynamic_blocks`) and settings of any editable object, e.g. a Page. */
final class ObjectBlocksRevisionTarget extends AbstractBlockRevisionTarget
{
	public function __construct(EntityManagerInterface $entityManager, private readonly ContentAccessPolicy $policy)
	{
		parent::__construct($entityManager);
	}

	#[\Override]
	public function type(): string
	{
		return 'object';
	}

	#[\Override]
	public function load(int $id): ?DbObject
	{
		$target = $this->findFresh(DbObject::class, $id);

		return $target instanceof UnknownDbObject ? null : $target;
	}

	#[\Override]
	public function authorize(User $user, DbObject $target, string $action): bool
	{
		return $this->policy->canAccessTarget($user, 'object', 'read' === $action ? 'write' : $action, $target);
	}
}
