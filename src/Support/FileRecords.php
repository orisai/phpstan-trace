<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function explode;
use function file_get_contents;
use function is_string;
use function sha1;

/**
 * What a kept answer remembers of a file it depends on, to tell later whether it still holds: the content hash, and
 * where the answer rests on nothing but what the file declares, the digest of its declarations too.
 */
final class FileRecords
{

	private const Separator = ' ';

	private FileHashes $hashes;

	private InstalledPackages $packages;

	private bool $constructorsInferred;

	/** @var array<string, string> */
	private array $digests = [];

	/**
	 * @param bool $constructorsInferred PHPStan's inferPrivatePropertyTypeFromConstructor, a declaration told by a body
	 */
	public function __construct(
		FileHashes $hashes,
		InstalledPackages $packages,
		bool $constructorsInferred
	)
	{
		$this->hashes = $hashes;
		$this->packages = $packages;
		$this->constructorsInferred = $constructorsInferred;
	}

	/** Of a file any of whose code the answer may rest on. */
	public function ofContent(string $file): string
	{
		return $this->hashes->of($file);
	}

	/**
	 * Of a file of which PHPStan reflected what the answer rests on: an edited body or comment keeps the answer. A file
	 * of an installed package, which an update replaces, is not worth a digest.
	 */
	public function ofDeclarations(string $file): string
	{
		$hash = $this->hashes->of($file);
		// The values the copy of the editor mode declares by __DIR__ are not the ones of its file.
		$digest = $this->constructorsInferred
			|| $this->packages->packageOf($file) !== null
			|| $this->hashes->getReplacement()->identityOf($file) !== null
				? DeclarationDigest::NONE
				: $this->digestOf($file);

		return $digest === DeclarationDigest::NONE ? $hash : $hash . self::Separator . $digest;
	}

	/**
	 * @param mixed $record
	 */
	public function isCurrent(string $file, $record): bool
	{
		if (!is_string($record)) {
			return false; // @codeCoverageIgnore malformed record in a cache file
		}

		$hash = $this->hashes->of($file);
		[$recorded, $digest] = self::split($record);

		return $recorded === $hash || (
			$digest !== DeclarationDigest::NONE
			&& !$this->constructorsInferred
			&& $this->digestOf($file) === $digest
		);
	}

	/**
	 * The record of a file two answers depend on; of its content where one of them rests on it.
	 */
	public static function join(string $record, string $other): string
	{
		return self::split($record)[1] !== DeclarationDigest::NONE ? $other : $record;
	}

	private function digestOf(string $file): string
	{
		if (isset($this->digests[$file])) {
			return $this->digests[$file];
		}

		$hash = $this->hashes->ofContent($file);
		$source = $hash === '' ? false : @file_get_contents($this->hashes->getReplacement()->toAnalysed($file));

		// The file may have changed since it was hashed.
		return $this->digests[$file] = $source === false || sha1($source) !== $hash
			? DeclarationDigest::NONE
			: DeclarationDigest::ofSource($source);
	}

	/**
	 * @return array{string, string} the content hash and the digest, DeclarationDigest::NONE without one
	 */
	private static function split(string $record): array
	{
		$parts = explode(self::Separator, $record, 2);

		return [$parts[0], $parts[1] ?? DeclarationDigest::NONE];
	}

}
