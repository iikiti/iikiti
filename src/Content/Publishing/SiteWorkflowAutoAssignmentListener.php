<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;

/**
 * Automatically assigns the core `content_publishing` workflow to newly created
 * sites so editorial workflows work out-of-the-box for every new site.
 */
#[AsDoctrineListener(event: Events::postPersist)]
final readonly class SiteWorkflowAutoAssignmentListener
{
	public function __construct(private DatabaseTableNameResolver $tableNames)
	{
	}

	public function postPersist(PostPersistEventArgs $event): void
	{
		$site = $event->getObject();
		if (!$site instanceof Site || null === $site->getId()) {
			return;
		}

		$connection = $event->getObjectManager()->getConnection();
		$definitions = $this->tableNames->resolve('workflow_definitions');
		$assignments = $this->tableNames->resolve('workflow_definition_sites');

		$connection->executeStatement(
			sprintf(
				'INSERT INTO %s (definition_id, site_id) '.
				"SELECT id, :siteId FROM %s WHERE owner_type = 'core' AND owner_key = 'core' AND workflow_key IN ('content_publishing', 'content_publishing_direct') ".
				'ON CONFLICT (definition_id, site_id) DO NOTHING',
				$assignments,
				$definitions,
			),
			['siteId' => $site->getId()],
		);
	}
}
