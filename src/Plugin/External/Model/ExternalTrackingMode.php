<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Model;

enum ExternalTrackingMode: string
{
	case Branch = 'branch';
	case Tag = 'tag';
	case Release = 'release';
	case Manual = 'manual';
}
