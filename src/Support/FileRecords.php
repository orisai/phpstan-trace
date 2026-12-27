<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Error;
use PhpParser\Parser;
use function explode;
use function file_get_contents;
use function is_string;
use function sha1;
use function strlen;
use function strncmp;

/**
 * What a kept answer remembers of a file it depends on, to tell later whether it still holds: the content hash, and
 * where the answer rests on less than the content, the digest of what it rests on too.
 */
final class FileRecords
{

	private const Separator = ' ';

	private const None = '';

	/** Tells the digest of the code from the digest of the declarations. */
	private const Code = 'code:';

	private FileHashes $hashes;

	private InstalledPackages $packages;

	private Parser $parser;

	private bool $constructorsInferred;

	/** @var array<string, string> */
	private array $digests = [];

	/** @var array<string, bool> */
	private array $valid = [];

	/**
	 * @param Parser $parser the one PHPStan reads the analysed files by
	 * @param bool $constructorsInferred PHPStan's inferPrivatePropertyTypeFromConstructor, a declaration told by a body
	 */
	public function __construct(
		FileHashes $hashes,
		InstalledPackages $packages,
		Parser $parser,
		bool $constructorsInferred
	)
	{
		$this->parser = $parser;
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
	 * Of a PHP file any of whose code the answer may rest on, where the answer names no line or offset in it: a comment,
	 * a blank line or a space moving the code keeps the answer.
	 */
	public function ofCode(string $file): string
	{
		$hash = $this->hashes->of($file);
		$digest = $this->packages->packageOf($file) !== null || $this->isOfCopy($file)
			? self::None
			: $this->digestOf($file, self::Code);

		return $digest === self::None ? $hash : $hash . self::Separator . $digest;
	}

	/**
	 * Of a file of which PHPStan reflected what the answer rests on: an edited body or comment keeps the answer. A file
	 * of an installed package, which an update replaces, is not worth a digest.
	 */
	public function ofDeclarations(string $file): string
	{
		$hash = $this->hashes->of($file);
		$digest = $this->constructorsInferred
			|| $this->packages->packageOf($file) !== null
			|| $this->isOfCopy($file)
				? self::None
				: $this->digestOf($file, '');

		return $digest === self::None ? $hash : $hash . self::Separator . $digest;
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
		if ($recorded === $hash) {
			return true;
		}

		if ($digest === self::None) {
			return false;
		}

		if (self::isOfCode($digest)) {
			return $this->digestOf($file, self::Code) === $digest;
		}

		return !$this->constructorsInferred
			&& $this->digestOf($file, '') === $digest
			&& $this->isValid($file);
	}

	/**
	 * The record of a file two answers depend on: of the most either of them rests on.
	 */
	public static function join(string $record, string $other): string
	{
		$digest = self::split($record)[1];
		$otherDigest = self::split($other)[1];

		return $otherDigest === self::None || ($digest !== self::None && !self::isOfCode($digest))
			? $other
			: $record;
	}

	/**
	 * Whether the copy of the editor mode is read: the values it has by __DIR__ are not the ones of its file.
	 */
	private function isOfCopy(string $file): bool
	{
		return $this->hashes->getReplacement()->identityOf($file) !== null;
	}

	/**
	 * @return string|false
	 */
	private function read(string $file)
	{
		return @file_get_contents($this->hashes->getReplacement()->toAnalysed($file));
	}

	private static function isOfCode(string $digest): bool
	{
		return strncmp($digest, self::Code, strlen(self::Code)) === 0;
	}

	/**
	 * @param self::Code|'' $kind
	 */
	private function digestOf(string $file, string $kind): string
	{
		$key = $kind . $file;
		if (isset($this->digests[$key])) {
			return $this->digests[$key];
		}

		$hash = $this->hashes->ofContent($file);
		$source = $hash === '' ? false : $this->read($file);

		// The file may have changed since it was hashed.
		if ($source === false || sha1($source) !== $hash) {
			return $this->digests[$key] = self::None;
		}

		$digest = $kind === self::Code ? CodeDigest::ofSource($source) : DeclarationDigest::ofSource($source);

		return $this->digests[$key] = $digest === self::None ? self::None : $kind . $digest;
	}

	/**
	 * Whether PHPStan can read the file: a body left out of the digest may hold an error, and nothing is declared then.
	 */
	private function isValid(string $file): bool
	{
		return $this->valid[$file] ??= $this->parses($file);
	}

	private function parses(string $file): bool
	{
		try {
			$this->parser->parse((string) $this->read($file));
		} catch (Error $error) {
			return false;
		}

		return true;
	}

	/**
	 * @return array{string, string} the content hash and the digest, None without one
	 */
	private static function split(string $record): array
	{
		$parts = explode(self::Separator, $record, 2);

		return [$parts[0], $parts[1] ?? self::None];
	}

}
