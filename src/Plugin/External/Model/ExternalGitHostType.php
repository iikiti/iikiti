<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Model;

enum ExternalGitHostType: string
{
	case Generic = 'generic';
	case GitHub = 'github';
	case GitLab = 'gitlab';
	case Bitbucket = 'bitbucket';
	case Gitea = 'gitea';
}
