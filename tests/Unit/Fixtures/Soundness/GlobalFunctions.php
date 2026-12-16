<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

function globalMarked(): void
{
	global $traced;
	mark('global', $traced);
}

function globalsMarked(): void
{
	mark('globals', $GLOBALS['traced']);
}

function globalReplaced(): void
{
	global $traced;
	$traced = null;
}

function globalUnset(): void
{
	global $traced;
	unset($traced);
}

function globalsReplaced(): void
{
	$GLOBALS['traced'] = null;
}

function globalAssigned(): void
{
	global $traced;
	$traced = new Traced();
}
