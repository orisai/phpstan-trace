<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts\Fixtures\ScopeFeed;

function ifFalse(): void
{
	$x = 1;
	if (false) {
		$x = 2;
	}
	echo $x;
}

function ifTrueElse(): void
{
	if (true) {
		$x = 1;
	} else {
		$x = 2;
	}
	echo $x;
}

function elseIfAlwaysTrue(int $i): void
{
	$x = 0;
	if ($i > 0) {
		$x = 1;
	} elseif ($i <= 0) {
		$x = 2;
	} else {
		$x = 3;
	}
	echo $x;
}

/**
 * @param string $s
 */
function phpDocOnly($s): void
{
	$x = 0;
	if (is_string($s)) {
		$x = 1;
	}
	echo $x;
}

function ternaryAndShortCircuit(): void
{
	$x = 0;
	$y = 0;
	$t = true ? ($x = 1) : ($x = 2);
	false && ($y = 1);
	true || ($y = 2);
	echo $x, $y;
}

function coalesce(int $i, ?int $n): void
{
	$x = 0;
	$y = 0;
	$a = $i ?? ($x = 1);
	$b = $n ?? ($y = 1);
	echo $x, $y;
}

function narrowed(\DateTime $d): void
{
	$x = 0;
	if ($d instanceof \DateTimeInterface) {
		$x = 1;
	}
	echo $x;
}

function loopRuns(): void
{
	$total = 0;
	foreach ([1, 2] as $v) {
		$total = $v;
	}
	echo $total;
}

function loopEmpty(): void
{
	$total = 0;
	foreach ([] as $v) {
		$total = $v;
	}
	echo $total;
}

function whileFirst(): void
{
	$more = true;
	$x = 0;
	while ($more) {
		$x = 1;
		$more = rand(0, 1) === 1;
	}
	echo $x;
}

function forever(): void
{
	$x = 0;
	for (; true;) {
		$x = 1;
		if (rand(0, 1) === 1) {
			break;
		}
	}
	echo $x;
}

/**
 * @param array<string, int> $maybe
 */
function coalesceAssignUndecided(int $i, array $maybe): void
{
	$x = 0;
	$y = 0;
	$i ??= ($x = 1);
	$maybe['k'] ??= ($y = 1);
	echo $x, $y;
}
