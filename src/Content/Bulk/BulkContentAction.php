<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Bulk;

enum BulkContentAction: string
{
	case Publish = 'publish';
	case Unpublish = 'unpublish';
	case Archive = 'archive';
	case Transition = 'transition';
	case AssignTerms = 'assign_terms';
	case SetAuthor = 'set_author';
	case SetLocale = 'set_locale';
	case CreateTranslationJobs = 'create_translation_jobs';
}
