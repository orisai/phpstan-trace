<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use RuntimeException;
use function rand;

function sharedOuter(): void
{
	global $traced;
	sharedInner();
	mark('nested', $traced);
}

function sharedInner(): void
{
	global $traced;
	$traced = new Traced();
}

function sharedOuterOnSomePaths(): void
{
	global $traced;
	sharedInnerOnSomePaths();
	mark('nestedOnSomePaths', $traced);
}

function sharedInnerOnSomePaths(): void
{
	global $traced;
	if (rand(0, 1) === 1) {
		$traced = new Traced();
	}
}

function sharedGlobalsThenLocal(): void
{
	global $traced;
	$GLOBALS['traced'] = new Traced();
	mark('globalsThenLocal', $traced);
}

function sharedLocalThenGlobals(): void
{
	global $traced;
	$traced = new Traced();
	mark('localThenGlobals', $GLOBALS['traced']);
}

function sharedRecursive(int $depth): void
{
	global $traced;
	if ($depth === 0) {
		$traced = new Traced();

		return;
	}

	sharedRecursive($depth - 1);
	mark('recursive', $traced);
}

function sharedThrowing(): void
{
	global $traced;
	$traced = new Traced();

	throw new RuntimeException();
}

function sharedAliased(): void
{
	global $traced;
	$alias = &$traced;
	$alias = new Traced();
}

function sharedRebound(): void
{
	global $traced;
	$other = null;
	$traced = &$other;
	$traced = new Traced();
}

function sharedBoundOnSomePaths(): void
{
	if (rand(0, 1) === 1) {
		global $traced;
	}

	$traced = new Traced();
	mark('boundOnSomePaths', $traced);
}

function sharedAcrossRuns(): void
{
	global $traced;
	$box = new Box(new Traced());
	do {
		$traced = new Traced();
		$box->value = new First(new Traced());
	} while (rand(0, 1) === 1);

	mark('acrossRuns', $traced);
}

final class SharedGlobalMethods
{

	public static function assign(Traced $handed): void
	{
		mark('handed', $handed);
		global $traced;
		$traced = new Traced();
	}

}
