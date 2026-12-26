<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function array_values;
use function dirname;
use function is_file;
use function realpath;
use function sha1;
use function sha1_file;

/**
 * The project file PHPStan's editor mode analyses a temporary copy of (`--tmp-file`, `--instead-of`). PHPStan names the
 * analysed file and the classes the copy declares by the copy's path.
 */
final class FileReplacement
{

	private ?string $file;

	private ?string $copy;

	/** @var array<string, true> */
	private array $filePaths = [];

	/** @var array<string, true> */
	private array $copyPaths = [];

	private ?string $contentHash = null;

	private ?string $savedHash = null;

	public function __construct(?string $file = null, ?string $copy = null)
	{
		$this->file = $copy === null ? null : $file;
		$this->copy = $file === null ? null : $copy;
		if ($file === null || $copy === null) {
			return;
		}

		$this->filePaths = self::spellings($file);
		$this->copyPaths = self::spellings($copy);
		$this->contentHash = self::hash($copy);
		$this->savedHash = self::hash($file);
	}

	/** The path of the copy, null outside of the editor mode. */
	public function getCopy(): ?string
	{
		return $this->copy;
	}

	/** Whether the content of a file of the project is another one than the saved one. */
	public function isChanged(): bool
	{
		return $this->contentHash !== $this->savedHash;
	}

	/** The project's name of a file: what a user reads, what a path is resolved from, where a finding is reported. */
	public function toProject(string $file): string
	{
		return $this->file !== null && isset($this->copyPaths[$file]) ? $this->file : $file;
	}

	/**
	 * The name PHPStan analyses a file of the project by, whose content is the one to read.
	 *
	 * @return string the file itself while its copy is no different
	 */
	public function toAnalysed(string $file): string
	{
		return $this->copy !== null && $this->isChanged() && isset($this->filePaths[$file]) ? $this->copy : $file;
	}

	/** What `__DIR__` is in a file, null for a file that does not exist. */
	public function directoryOf(string $file): ?string
	{
		$real = realpath($this->toProject($file));

		return $real === false ? null : dirname($real);
	}

	/**
	 * The files of the project as PHPStan analyses them: the copy in the place of its file and nowhere else.
	 *
	 * @param array<string> $files
	 * @return list<string>
	 */
	public function analysedFiles(array $files): array
	{
		if ($this->copy === null) {
			return array_values($files);
		}

		$analysed = [];
		foreach ($files as $file) {
			if (!isset($this->copyPaths[$file])) {
				$analysed[] = $this->toAnalysed($file);
			}
		}

		return $analysed;
	}

	/**
	 * What an answer reading the file is kept under: never the hash of a content, so no answer read from the copy or
	 * instead of it is taken by a run without the copy.
	 *
	 * @return string|null null for a file whose own content is read
	 */
	public function identityOf(string $file): ?string
	{
		$own = isset($this->copyPaths[$file]);
		if (!$own && (!isset($this->filePaths[$file]) || !$this->isChanged())) {
			return null;
		}

		return sha1('editor mode ' . $this->file . "\0" . $this->contentHash . ' ' . $this->savedHash);
	}

	/**
	 * @return array<string, true>
	 */
	private static function spellings(string $path): array
	{
		$real = realpath($path);

		return [$path => true] + ($real === false ? [] : [$real => true]);
	}

	private static function hash(string $file): string
	{
		return is_file($file) ? (string) @sha1_file($file) : '';
	}

}
