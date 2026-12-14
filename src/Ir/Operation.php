<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;

/**
 * A clone (`clone $o`, PHP 8.5's `clone($o, [...])`) or an include where it runs within its statement, after its operand:
 * where a domain's TerminatingOperations is asked. An include may throw by itself, a clone does not.
 *
 * @internal
 */
final class Operation implements Node
{

	/** @var Clone_|Include_|FuncCall */
	private Expr $operation;

	/**
	 * @param Clone_|Include_|FuncCall $operation
	 */
	public function __construct(Expr $operation)
	{
		$this->operation = $operation;
	}

	/**
	 * @return Clone_|Include_|FuncCall
	 */
	public function getOperation(): Expr
	{
		return $this->operation;
	}

	public function mayThrow(): bool
	{
		return $this->operation instanceof Include_;
	}

}
