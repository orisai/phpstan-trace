<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures;

use Exception;
use Generator;
use function Tests\OriPhpstan\Trace\Unit\Fixtures\Outside\composerOutside1;

function composerRecursive(int $value): void
{
	composerRecursive($value);
	mark('recursiveFunction');
}

function composerGenerator(int $value): Generator
{
	mark('generatorFunction');

	yield $value;
}

function composerJumps(int $value): void
{
	goto end;
	end:
	mark('jumpsFunction');
}

/**
 * @return never
 */
function composerNever(int $value): void
{
	mark('neverFunction');

	throw new Exception();
}

function composerDeep(int $value): void
{
	composerOutside1($value);
}
