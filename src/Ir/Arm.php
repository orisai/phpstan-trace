<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use PhpParser\Node\Expr;

/**
 * One arm of a branch: taken when every earlier arm's condition is false and its own is true (none: always; in an
 * expression branch, maybe).
 *
 * @internal
 */
final class Arm
{

	private ?Expr $condition;

	/** @var list<Node> */
	private array $body;

	private bool $fallsThrough;

	/** @var list<Node> */
	private array $test;

	/** @var list<array{Expr, bool}> */
	private array $assumed;

	/**
	 * @param list<Node> $body
	 * @param list<Node> $test
	 * @param list<array{Expr, bool}> $assumed
	 */
	public function __construct(
		?Expr $condition,
		array $body,
		bool $fallsThrough = false,
		array $test = [],
		array $assumed = []
	)
	{
		$this->condition = $condition;
		$this->body = $body;
		$this->fallsThrough = $fallsThrough;
		$this->test = $test;
		$this->assumed = $assumed;
	}

	/**
	 * The conditions and the outcomes they had on every path entering the arm, besides its own condition (in an
	 * expression branch: a ternary's arms, the right operand of `&&`, `||` and `??`).
	 *
	 * @return list<array{Expr, bool}>
	 */
	public function getAssumed(): array
	{
		return $this->assumed;
	}

	/**
	 * The arm's test (an `elseif` condition, a `case` or a `match` arm's condition), run only on the paths no earlier
	 * arm took.
	 *
	 * @return list<Node>
	 */
	public function getTest(): array
	{
		return $this->test;
	}

	public function getCondition(): ?Expr
	{
		return $this->condition;
	}

	/**
	 * @return list<Node>
	 */
	public function getBody(): array
	{
		return $this->body;
	}

	/** A switch case without a break, falling through into the next arm. */
	public function fallsThrough(): bool
	{
		return $this->fallsThrough;
	}

}
