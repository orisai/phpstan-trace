<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Node;
use PHPStan\Cache\Cache;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use function is_array;

/**
 * What the code of a file names (NamedSymbols), kept for every process and run under the hash of the content.
 *
 * @phpstan-type Names array{array<string, bool>, array<string, bool>}
 *
 * @internal
 */
final class FileNames
{

	/** Bumped whenever NamedSymbols answers differently for the same code. */
	private const FORMAT_VERSION = 1;

	private Parser $parser;

	private FileHashes $hashes;

	private ?Cache $cache;

	/** @var array<string, Names> */
	private array $ofFile = [];

	public function __construct(Parser $parser, FileHashes $hashes, ?Cache $cache = null)
	{
		$this->parser = $parser;
		$this->hashes = $hashes;
		$this->cache = $cache;
	}

	/**
	 * @return array<string, bool> as NamedSymbols::in(), none of a file that does not parse
	 */
	public function in(string $file): array
	{
		[$declarations, $bodies] = $this->of($file);

		return NamedSymbols::joined($declarations, $bodies);
	}

	/**
	 * @param array<Node>|null $ast that of the file where the caller has it
	 * @return array<string, bool> as NamedSymbols::inDeclarations(), none of a file that does not parse
	 */
	public function inDeclarationsOf(string $file, ?array $ast = null): array
	{
		return $this->of($file, $ast)[0];
	}

	/**
	 * @param array<Node>|null $ast
	 * @return Names
	 */
	private function of(string $file, ?array $ast = null): array
	{
		return $this->ofFile[$file] ??= $this->stored($file, $ast);
	}

	/**
	 * @param array<Node>|null $ast
	 * @return Names
	 */
	private function stored(string $file, ?array $ast): array
	{
		$hash = $this->hashes->ofContent($file);
		if ($hash === '') {
			return [[], []];
		}

		$key = 'orisai-trace-file-names-' . $file;
		$version = self::FORMAT_VERSION . '-' . $hash;
		$stored = $this->cache === null ? null : $this->cache->load($key, $version);
		if (is_array($stored)) {
			/** @var Names $stored */
			return $stored;
		}

		try {
			$ast ??= $this->parser->parseFile($file);
		} catch (ParserErrorsException $e) {
			$ast = [];
		}

		if ($ast === []) {
			// Another PHP version may read the file.
			return [[], []];
		}

		$names = NamedSymbols::apart($ast);
		if ($this->cache !== null) {
			$this->cache->save($key, $version, $names);
		}

		return $names;
	}

}
