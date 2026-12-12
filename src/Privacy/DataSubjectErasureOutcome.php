<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

enum DataSubjectErasureOutcome: string
{
	case ERASED = 'erased';
	case ANONYMIZED = 'anonymized';
	case RETAINED_LEGAL_HOLD = 'retained_legal_hold';
	case BLOCKED = 'blocked';
	case NO_DATA = 'no_data';
}
