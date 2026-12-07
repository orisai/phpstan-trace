<?php declare(strict_types = 1);

namespace ScopeFeedClosed;

use DateInterval;

function calls(
	Moment $moment,
	Overridden $overridden,
	Kept $kept,
	Sealed $sealed,
	AbstractOverridden $abstractOverridden,
	AbstractKept $abstractKept,
	DateInterval $a,
	DateInterval $b,
	DateInterval $c,
	DateInterval $d,
	DateInterval $e,
	DateInterval $f
): void
{
	$moment->add($a);
	$overridden->add($b);
	$kept->add($c);
	$sealed->add($d);
	$abstractOverridden->add($e);
	$abstractKept->add($f);
	dumpModifications($a, $b, $c, $d, $e, $f);
}
