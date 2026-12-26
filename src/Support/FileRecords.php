<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function explode;
use function is_string;

/**
 * What a kept answer remembers of a file it depends on, to tell later whether it still holds: the content hash, and
 * where the answer rests on nothing but what the file declares, the digest of its declarations too.
 */
final class FileRecords
{

	private const Separator = ' ';

	private FileHashes $hashes;

	private TokenFactsStore $tokenFacts;

	private InstalledPackages $packages;

	private bool $constructorsInferred;

	/**
	 * @param bool $constructorsInferred PHPStan's inferPrivatePropertyTypeFromConstructor, a declaration told by a body
	 */
	public function __construct(
		FileHashes $hashes,
		TokenFactsStore $tokenFacts,
		InstalledPackages $packages,
		bool $constructorsInferred
	)
	{
		$this->hashes = $hashes;
		$this->tokenFacts = $tokenFacts;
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
		$digest = $this->constructorsInferred || $this->packages->packageOf($file) !== null
			? DeclarationDigest::NONE
			: $this->tokenFacts->declarationDigestOf($file, $hash);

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
			&& $this->tokenFacts->declarationDigestOf($file, $hash) === $digest
		);
	}

	/**
	 * The record of a file two answers depend on; of its content where one of them rests on it.
	 */
	public static function join(string $record, string $other): string
	{
		return self::split($record)[1] !== DeclarationDigest::NONE ? $other : $record;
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
