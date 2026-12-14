<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Parse;

use PhpParser\Node\Stmt;
use PHPStan\File\CouldNotReadFileException;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use PHPStan\Parser\PathRoutingParser;
use WeakReference;
use function array_key_exists;
use function array_key_first;
use function count;
use function filesize;
use function is_file;
use function realpath;
use function spl_object_id;

/**
 * The one rich parse of a file per process for every consumer reading bodies, as PHPStan analyses a file: the AST of
 * the configured PHP version with every rich-parser node visitor applied.
 */
final class SharedRichParser implements Parser
{

	private const SOURCE_BYTES_EVICTION_FLOOR = 32;

	private Parser $richParser;

	private int $limit;

	private int $sourceBytesLimit;

	private ?Parser $analysedFilesParser;

	private ?PathRoutingParser $pathRoutingParser;

	/** @var array<string, array<Stmt>> */
	private array $retained = [];

	/** @var array<string, array<Stmt>> */
	private array $recent = [];

	/** @var array<string, int> */
	private array $sourceBytes = [];

	private int $recentSourceBytes = 0;

	/** @var array<int, array{WeakReference<Stmt>, string}> */
	private array $owners = [];

	public function __construct(
		Parser $richParser,
		int $limit,
		int $sourceBytesLimit = 0,
		?Parser $analysedFilesParser = null,
		?PathRoutingParser $pathRoutingParser = null
	)
	{
		$this->richParser = $richParser;
		$this->limit = $limit;
		$this->sourceBytesLimit = $sourceBytesLimit;
		$this->analysedFilesParser = $analysedFilesParser;
		$this->pathRoutingParser = $pathRoutingParser;
	}

	/**
	 * @return array<Stmt>
	 */
	public function parseFile(string $file): array
	{
		$key = self::key($file);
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
		$key = self::key($file);
		if (array_key_exists($key, $this->retained)) {
			return $this->retained[$key];
		}

		$stmts = $this->recent[$key] ?? $this->parse($key);
		$this->forget($key);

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
	 * A file PHPStan analyses in this run is served from PHPStan's own AST cache.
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
				$stmts = $this->analysedFilesParser->parseFile($file);
				if ($this->claim($file, $stmts)) {
					return $stmts;
				}
			}

			return $this->richParser->parseFile($file);
		} catch (ParserErrorsException | CouldNotReadFileException $e) {
			return [];
		}
	}

	/**
	 * Keeps the parse until it is the least recently used past the limits of PHPStan's own AST cache (a count, and the
	 * source bytes cached, never below SOURCE_BYTES_EVICTION_FLOOR files).
	 *
	 * @param array<Stmt> $stmts
	 */
	private function keepRecent(string $key, array $stmts): void
	{
		$this->recent[$key] = $stmts;
		$size = is_file($key) ? filesize($key) : false;
		$this->sourceBytes[$key] = $size === false ? 0 : $size;
		$this->recentSourceBytes += $this->sourceBytes[$key];
		while (
			count($this->recent) > $this->limit
			|| (
				$this->sourceBytesLimit > 0
				&& $this->recentSourceBytes > $this->sourceBytesLimit
				&& count($this->recent) > self::SOURCE_BYTES_EVICTION_FLOOR
			)
		) {
			$this->forget((string) array_key_first($this->recent));
		}
	}

	private function forget(string $key): void
	{
		unset($this->recent[$key]);
		$this->recentSourceBytes -= $this->sourceBytes[$key] ?? 0;
		unset($this->sourceBytes[$key]);
	}

	/**
	 * Whether the nodes PHPStan's AST cache served are the file's own: the cache keys an AST by its source, so a second
	 * file of the same source would get the first one's nodes.
	 *
	 * @param array<Stmt> $stmts
	 */
	private function claim(string $file, array $stmts): bool
	{
		$first = $stmts[array_key_first($stmts) ?? 0] ?? null;
		if ($first === null) {
			return true;
		}

		$id = spl_object_id($first);
		if (isset($this->owners[$id]) && $this->owners[$id][0]->get() === $first) {
			return $this->owners[$id][1] === $file;
		}

		$this->owners[$id] = [WeakReference::create($first), $file];

		return true;
	}

	private static function key(string $file): string
	{
		$real = realpath($file);

		return $real === false ? $file : $real;
	}

}
