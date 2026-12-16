<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

enum PipelineExecutionMode: string
{
	case INTERACTIVE = 'interactive';
	case ASYNC = 'async';
	case FRONTEND = 'frontend';
	case HYBRID = 'hybrid';
}
