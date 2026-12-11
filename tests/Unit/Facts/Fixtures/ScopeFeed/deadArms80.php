<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts\Fixtures\ScopeFeed;

function matchArms(): void
{
	$x = 0;
	$v = 1;
	$m = match ($v) {
		1 => $x = 1,
		2 => $x = 2,
		default => $x = 3,
	};
	echo $x;
}

function switchCases(): void
{
	$x = 0;
	$v = 1;
	switch ($v) {
		case 1:
			$x = 1;
			break;
		case 2:
			$x = 2;
			break;
	}
	echo $x;
}

function nullsafeUndecided(\DateTime $d, ?\DateTime $n): void
{
	$x = 0;
	$y = 0;
	$d?->setTimestamp($x = 1);
	$n?->setTimestamp($y = 1);
	echo $x, $y;
}
