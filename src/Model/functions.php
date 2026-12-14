<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

/** A condition the trace takes as unknown: both arms run (`while (maybe())` runs zero or more times, joined). */
function maybe(): bool
{
	return true;
}

/** A name no analysis knows: a child added under it opens its container for a dynamic name. */
function anyName(): string
{
	return '';
}

/**
 * @param mixed ...$values
 */
function unread(...$values): void
{
	// The values are handed to code the analysis does not read.
}
