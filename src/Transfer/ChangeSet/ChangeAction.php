<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\ChangeSet;

enum ChangeAction: string
{
	case CREATE = 'create';
	case UPDATE = 'update';
	case DELETE = 'delete';
	case UNCHANGED = 'unchanged';
	case CONFLICT = 'conflict';
	case DRIFT = 'drift';
}
