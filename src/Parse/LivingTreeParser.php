<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Parse;

use PhpParser\Node\Stmt;
use PHPStan\Parser\Parser;
use function realpath;

/**
 * Serves the tree of a file the process still holds, whichever parser made it and whatever its cache evicted.
 */
final class LivingTreeParser implements Parser
{

	private Parser $parser;

	private LivingTrees $trees;

	private Parser $uncached;

	/**
	 * @param Parser $uncached parses a file whose source the parser's cache already serves as another file
	 */
	public function __construct(Parser $parser, LivingTrees $trees, Parser $uncached)
	{
		$this->parser = $parser;
		$this->trees = $trees;
		$this->uncached = $uncached;
	}

	/**
	 * @return array<Stmt>
	 */
	public function parseFile(string $file): array
	{
		$real = realpath($file);
		$key = $real === false ? $file : $real;
		$stmts = $this->trees->find($key);
		if ($stmts !== null) {
			return $stmts;
		}

		$stmts = $this->parser->parseFile($file);
		if (!$this->trees->add($key, $stmts)) {
			$stmts = $this->uncached->parseFile($file);
			$this->trees->add($key, $stmts);
		}

		return $stmts;
	}

	/**
	 * @return array<Stmt>
	 */
	public function parseString(string $sourceCode): array
	{
		return $this->parser->parseString($sourceCode);
	}

}
