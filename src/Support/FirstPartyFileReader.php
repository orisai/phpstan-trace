<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

/**
 * An area reading every first-party file ahead of the analysis, while the file's shared parse is at hand; what it takes
 * from a file is its own to keep, under its own keys.
 */
interface FirstPartyFileReader
{

	public function read(string $file): void;

	/** Called once every file was read. */
	public function finish(): void;

}
