<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Summary;

use PhpParser\Node\Stmt;

/** How a statement reaches the locals of its body by other means than their names; a closure in it is a body of its own. */
final class ScopeReach
{

	private bool $everyLocal;

	private bool $includesFile;

	private function __construct(bool $everyLocal, bool $includesFile)
	{
		$this->everyLocal = $everyLocal;
		$this->includesFile = $includesFile;
	}

	public static function of(Stmt $stmt): self
	{
		$access = ScopeAccess::of($stmt);

		return new self(($access & ScopeAccess::LOCALS) !== 0, ($access & ScopeAccess::INCLUDE) !== 0);
	}

	/** Whether it may read or write any local: a variable variable, a scope function as `extract()`, evaluated code. */
	public function reachesEveryLocal(): bool
	{
		return $this->everyLocal;
	}

	/** Whether it includes a file, which reaches the locals `Includes\IncludeReach` names. */
	public function includesFile(): bool
	{
		return $this->includesFile;
	}

}
