<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;

/**
 * A method, static, function or constructor call, resolved against the class a program is composed for, never when
 * it is built.
 */
final class CallSite implements Node
{

	/** @var MethodCall|NullsafeMethodCall|StaticCall|FuncCall|New_ */
	private $call;

	private bool $iterated;

	private bool $inSplitLeaf;

	/**
	 * @param MethodCall|NullsafeMethodCall|StaticCall|FuncCall|New_ $call
	 */
	public function __construct($call, bool $iterated = false, bool $inSplitLeaf = false)
	{
		$this->call = $call;
		$this->iterated = $iterated;
		$this->inSplitLeaf = $inSplitLeaf;
	}

	/**
	 * The call's value is iterated where it is made (`foreach ($this->rows() as …)`, `yield from`,
	 * `iterator_to_array()`), so a generator it returns runs there.
	 */
	public function isIterated(): bool
	{
		return $this->iterated;
	}

	/**
	 * The call is written in a statement whose leaf is split (Leaf::isSplit()), so its position is told to a domain
	 * reading the statement where it runs (PositionEffects::called()).
	 */
	public function inSplitLeaf(): bool
	{
		return $this->inSplitLeaf;
	}

	/**
	 * @return MethodCall|NullsafeMethodCall|StaticCall|FuncCall|New_
	 */
	public function getCall()
	{
		return $this->call;
	}

}
