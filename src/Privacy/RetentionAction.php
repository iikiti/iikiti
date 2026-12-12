<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

enum RetentionAction: string
{
	case DELETE = 'delete';
	case ANONYMIZE = 'anonymize';
}
