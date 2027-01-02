<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support\Fixtures;

use function trigger_error;
use const E_USER_DEPRECATED;
use const E_USER_NOTICE;
use const E_USER_WARNING;

trigger_error('a warning of loading', E_USER_WARNING);
trigger_error('a notice of loading', E_USER_NOTICE);
trigger_error('a deprecation of loading', E_USER_DEPRECATED);

final class LoadedWithAWarning
{

}
