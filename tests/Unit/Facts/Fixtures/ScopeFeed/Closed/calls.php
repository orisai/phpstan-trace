<?php declare(strict_types = 1);

namespace ScopeFeedClosed;

use DateInterval;

function calls(
	Moment $moment,
	Overridden $overridden,
	Kept $kept,
	Sealed $sealed,
	DateInterval $a,
	DateInterval $b,
	DateInterval $c,
	DateInterval $d
): void
{
	$moment->add($a);
	$overridden->add($b);
	$kept->add($c);
	$sealed->add($d);
	dumpModifications($a, $b, $c, $d);
}
