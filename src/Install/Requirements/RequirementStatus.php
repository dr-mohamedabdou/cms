<?php

declare(strict_types=1);

namespace Cms\Install\Requirements;

enum RequirementStatus: string
{
    case Pass = 'pass';
    case Warning = 'warning';
    case Fail = 'fail';
}
