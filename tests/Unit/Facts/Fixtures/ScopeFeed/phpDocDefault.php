<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts\Fixtures\ScopeFeed;

/**
 * @param string $s
 */
function phpDocDecides($s): void
{
	$x = 0;
	if (is_string($s)) {
		$x = 1;
	}
	echo $x;
}
