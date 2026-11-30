<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts\Fixtures\ScopeFeed;

function firstClassCallable(): void
{
	$x = 1;
	$f = stop(...);
	echo $x;
}
