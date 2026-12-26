<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function is_file;
use function sha1_file;

/** A run sees one state of the files, so a file many kept answers depend on (a base presenter, a trait) is hashed once. */
final class FileHashes
{

	private FileReplacement $replacement;

	/** @var array<string, string> */
	private array $hashes = [];

	/** @var array<string, string> */
	private array $contents = [];

	public function __construct(?FileReplacement $replacement = null)
	{
		$this->replacement = $replacement ?? new FileReplacement();
	}

	public function getReplacement(): FileReplacement
	{
		return $this->replacement;
	}

	/**
	 * What a kept answer reading the file depends on: the hash of its content, or the identity of the copy analysed
	 * instead of it (FileReplacement::identityOf()); '' where there is no file.
	 */
	public function of(string $file): string
	{
		return $this->hashes[$file] ??= $this->replacement->identityOf($file) ?? $this->ofContent($file);
	}

	/** The hash of what the file holds, for facts read from nothing but its text; '' where there is no file. */
	public function ofContent(string $file): string
	{
		$file = $this->replacement->toAnalysed($file);

		return $this->contents[$file] ??= is_file($file) ? (string) @sha1_file($file) : '';
	}

}
