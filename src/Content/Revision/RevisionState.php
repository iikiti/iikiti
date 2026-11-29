<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

/** Which content channel state a revision snapshot represents. */
enum RevisionState: string
{
	case Draft = 'draft';
	case Published = 'published';
}
