<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

/**
 * A condition the trace takes as unknown: both arms run (`while (maybe())` runs zero or more times, joined).
 *
 * @codeCoverageIgnore model files are parsed, never loaded
 */
function maybe(): bool
{
	return true;
}

/**
 * A name no analysis knows: a child added under it opens its container for a dynamic name.
 *
 * @codeCoverageIgnore model files are parsed, never loaded
 */
function anyName(): string
{
	return '';
}

/**
 * @param mixed ...$values
 *
 * @codeCoverageIgnore model files are parsed, never loaded
 */
function unread(...$values): void
{
	// The values are handed to code the analysis does not read.
}
