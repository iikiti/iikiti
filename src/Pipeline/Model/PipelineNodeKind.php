<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

enum PipelineNodeKind: string
{
	case TRIGGER = 'trigger';
	case ACTION = 'action';
	case CONDITION = 'condition';
	case TRANSFORM = 'transform';
	case FLOW_CONTROL = 'flow_control';
}
