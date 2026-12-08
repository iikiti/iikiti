<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

/** Why a revision snapshot was written. Only autosave revisions may ever be pruned. */
enum RevisionKind: string
{
	case Autosave = 'autosave';
	case Checkpoint = 'checkpoint';
	case ReviewSubmission = 'review_submission';
	case Publish = 'publish';
	case ScheduledPublish = 'scheduled_publish';
	case SettingsPublish = 'settings_publish';
	case Restore = 'restore';
	case Replace = 'replace';
	case Import = 'import';
	case ReleasePin = 'release_pin';
	case ReleasePublish = 'release_publish';
	case ReleaseRollback = 'release_rollback';
}
