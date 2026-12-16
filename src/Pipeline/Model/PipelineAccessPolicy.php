<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

enum PipelineAccessPolicy: string
{
	case PUBLIC = 'public';
	case AUTHENTICATED = 'authenticated';
	case INTERNAL_ONLY = 'internal_only';
}
