<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Parse;

use OriPhpstan\Trace\Support\FileReplacement;
use PhpParser\Node\Stmt;
use PHPStan\File\CouldNotReadFileException;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use PHPStan\Parser\PathRoutingParser;
use function array_key_exists;
use function array_key_first;
use function array_sum;
use function count;
use function filesize;
use function is_file;
use function realpath;

/**
 * The one rich parse of a file per process for every consumer reading bodies, as PHPStan analyses a file: the AST of
 * the configured PHP version with every rich-parser node visitor applied.
 */
final class SharedRichParser implements Parser
{

	/** Files kept that nobody retains whatever their size: a read further back is rare (docs/internals/tracing.md#parses). */
	private const FILES = 32;

	/** The source bytes up to which more files are kept. */
	private const SOURCE_BYTES = 262_144;

	private Parser $richParser;

	private int $limit;

	private ?Parser $analysedFilesParser;

	private ?PathRoutingParser $pathRoutingParser;

	private FileReplacement $replacement;

	/** @var array<string, array<Stmt>> */
	private array $retained = [];

	/** @var array<string, array<Stmt>> */
	private array $recent = [];

	/** @var array<string, int> the source bytes of the recent files */
	private array $bytes = [];

	public function __construct(
		Parser $richParser,
		int $limit,
		?Parser $analysedFilesParser = null,
		?PathRoutingParser $pathRoutingParser = null,
		?FileReplacement $replacement = null
	)
	{
		$this->replacement = $replacement ?? new FileReplacement();
		$this->richParser = $richParser;
		$this->limit = $limit;
		$this->analysedFilesParser = $analysedFilesParser;
		$this->pathRoutingParser = $pathRoutingParser;
	}

	/**
	 * @return array<Stmt>
	 */
	public function parseFile(string $file): array
	{
		$key = $this->key($file);
		if (array_key_exists($key, $this->retained)) {
			return $this->retained[$key];
		}

		if (array_key_exists($key, $this->recent)) {
			$stmts = $this->recent[$key];
			unset($this->recent[$key]);

			return $this->recent[$key] = $stmts;
		}

		$stmts = $this->parse($key);
		$this->keepRecent($key, $stmts);

		return $stmts;
	}

	/**
	 * @return array<Stmt>
	 */
	public function retain(string $file): array
	{
		$key = $this->key($file);
		if (array_key_exists($key, $this->retained)) {
			return $this->retained[$key];
		}

		$stmts = $this->recent[$key] ?? $this->parse($key);
		unset($this->recent[$key], $this->bytes[$key]);

		return $this->retained[$key] = $stmts;
	}

	/** The retained parses are kept like the others from here on, within the limits. */
	public function release(): void
	{
		$retained = $this->retained;
		$this->retained = [];
		foreach ($retained as $key => $stmts) {
			$this->keepRecent($key, $stmts);
		}
	}

	/**
	 * @return array<Stmt>
	 */
	public function parseString(string $sourceCode): array
	{
		return $this->richParser->parseString($sourceCode);
	}

	/**
	 * A file PHPStan analyses in this run is served as the tree PHPStan analyses.
	 *
	 * @return array<Stmt> no statements for a file no parser reads
	 */
	private function parse(string $file): array
	{
		try {
			if (
				$this->analysedFilesParser !== null
				&& $this->pathRoutingParser !== null
				&& !$this->pathRoutingParser->returnsSimplifiedAst($file)
			) {
				return $this->analysedFilesParser->parseFile($file);
			}

			return $this->richParser->parseFile($file);
		} catch (ParserErrorsException | CouldNotReadFileException $e) {
			return [];
		}
	}

	/**
	 * Keeps the parse until it is the least recently used past the limit.
	 *
	 * @param array<Stmt> $stmts
	 */
	private function keepRecent(string $key, array $stmts): void
	{
		$this->recent[$key] = $stmts;
		$this->bytes[$key] = is_file($key) ? (int) filesize($key) : 0;
		$bytes = array_sum($this->bytes);
		while (
			count($this->recent) > $this->limit
			|| (count($this->recent) > self::FILES && $bytes > self::SOURCE_BYTES)
		) {
			$oldest = (string) array_key_first($this->recent);
			$bytes -= $this->bytes[$oldest];
			unset($this->recent[$oldest], $this->bytes[$oldest]);
		}
	}

	private function key(string $file): string
	{
		$file = $this->replacement->toAnalysed($file);
		$real = realpath($file);

		return $real === false ? $file : $real;
	}

}
