<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

enum ErasureStrategy: string
{
	case ANONYMIZE = 'anonymize';
	case DELETE = 'delete';
}
