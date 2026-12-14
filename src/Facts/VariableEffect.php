<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;

/** What a point does to a local variable of its body. */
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

	/** A write of a place no local holds (`[$o->m()->p] = $x`, `C::$p = 1`). */
	public const STORE = 'store';

	/**
	 * A PHPDoc tag naming the variable on the node its point names (`@var T $x`): neither a read nor a write, listed
	 * apart.
	 */
	public const ANNOTATED = 'annotated';

	private string $kind;

	private ?string $name;

	private ?Variable $variable;

	private Point $point;

	private int $tier;

	private Reason $reason;

	private ?Expr $value;

	private bool $inWrittenPlace;

	private ?Expr $placeExpr;

	private ?Place $place = null;

	private bool $global;

	private ?string $annotatedType;

	public function __construct(
		string $kind,
		?string $name,
		?Variable $variable,
		Point $point,
		int $tier,
		Reason $reason,
		?Expr $value,
		bool $inWrittenPlace,
		?Expr $placeExpr = null,
		bool $global = false,
		?string $annotatedType = null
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
		$this->placeExpr = $placeExpr;
		$this->global = $global;
		$this->annotatedType = $annotatedType;
	}

	/**
	 * The same effect as the scope tier knows it: of another kind (a may-write that is a write) or tier.
	 *
	 * @internal
	 */
	public function withScope(string $kind, int $tier): self
	{
		$scoped = clone $this;
		$scoped->kind = $kind;
		$scoped->tier = $tier;

		return $scoped;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	/**
	 * @return string|null null for a variable named at run time (`$$name`, with its node) or every variable
	 *     (`extract()`, an include, without one)
	 */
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

	/**
	 * Whether the effect is part of computing the place an assignment, a foreach, a list, an operator or unset() writes
	 * (`$i` of `$a[$i] = 1`).
	 */
	public function isInWrittenPlace(): bool
	{
		return $this->inWrittenPlace;
	}

	/**
	 * The place the effect acts on: the variable, or the offset, property or static property it reads or writes
	 * through; null for an effect on every variable or for an annotation.
	 */
	public function getPlace(): ?Place
	{
		if ($this->place === null && $this->placeExpr !== null) {
			$this->place = Place::of($this->placeExpr);
		}

		return $this->place;
	}

	/**
	 * Whether the effect is on a variable of the global scope (`$GLOBALS['x']`, `global $x`), listed apart from the
	 * local ones.
	 */
	public function isGlobal(): bool
	{
		return $this->global;
	}

	public function isAnnotation(): bool
	{
		return $this->kind === self::ANNOTATED;
	}

	/** The type an annotation gives the variable, as written in the tag. */
	public function getAnnotatedType(): ?string
	{
		return $this->annotatedType;
	}

}
