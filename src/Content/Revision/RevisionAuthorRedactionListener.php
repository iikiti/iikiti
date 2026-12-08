<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Settings\SettingsManager;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Redacts revision authorship in the same transaction that removes the user. */
#[AsDoctrineListener(event: Events::preRemove)]
final readonly class RevisionAuthorRedactionListener
{
	/**
	 * @param iterable<RevisionAuthorRedactorInterface> $pluginRedactors
	 */
	public function __construct(
		private RevisionAuthorRedactor $redactor,
		private ?SettingsManager $settingsManager = null,
		#[AutowireIterator('iikiti.cms.revision_author_redactor')]
		private iterable $pluginRedactors = [],
	) {
	}

	public function preRemove(PreRemoveEventArgs $event): void
	{
		$user = $event->getObject();
		if (!$user instanceof User || null === $user->getId()) {
			return;
		}

		$this->redactor->redact($user->getId());
		$this->settingsManager?->redactAuthor($user->getId());
		foreach ($this->pluginRedactors as $pluginRedactor) {
			$pluginRedactor->redactAuthor($user->getId());
		}
	}
}
