<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;

// What a point does to a local variable of its body. A name of null is a variable named at run time (`$$name`, with its
// node) or every variable (`extract()`, an include, without one). An effect in a written place is part of computing the
// place an assignment, a foreach, a list, an operator or unset() writes (`$i` of `$a[$i] = 1`).
final class VariableEffect
{

	public const READ = 'read';

	public const GUARDED_READ = 'guardedRead';

	public const WRITE = 'write';

	public const UPDATE = 'update';

	public const UNSET = 'unset';

	public const BIND = 'bind';

	public const WRITE_THROUGH = 'writeThrough';

	public const MAY_WRITE = 'mayWrite';

	public const EXPOSED = 'exposed';

	private string $kind;

	private ?string $name;

	private ?Variable $variable;

	private Point $point;

	private int $tier;

	private Reason $reason;

	private ?Expr $value;

	private bool $inWrittenPlace;

	public function __construct(
		string $kind,
		?string $name,
		?Variable $variable,
		Point $point,
		int $tier,
		Reason $reason,
		?Expr $value,
		bool $inWrittenPlace
	)
	{
		$this->kind = $kind;
		$this->name = $name;
		$this->variable = $variable;
		$this->point = $point;
		$this->tier = $tier;
		$this->reason = $reason;
		$this->value = $value;
		$this->inWrittenPlace = $inWrittenPlace;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	public function getName(): ?string
	{
		return $this->name;
	}

	public function getVariable(): ?Variable
	{
		return $this->variable;
	}

	public function isVariableVariable(): bool
	{
		return $this->name === null && $this->variable !== null;
	}

	public function getPoint(): Point
	{
		return $this->point;
	}

	public function getTier(): int
	{
		return $this->tier;
	}

	public function getReason(): Reason
	{
		return $this->reason;
	}

	public function getValue(): ?Expr
	{
		return $this->value;
	}

	public function isInWrittenPlace(): bool
	{
		return $this->inWrittenPlace;
	}

}
