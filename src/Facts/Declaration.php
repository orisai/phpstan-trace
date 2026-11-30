<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;

// A function-like declared in a body: a named function, a method or property hook of a class declared there (an
// anonymous one included; the hooks of a promoted property follow their constructor), a closure or an arrow function. Listing it computes nothing; its effects are computed when asked.
final class Declaration
{

	public const FUNCTION = 'function';

	public const METHOD = 'method';

	public const CLOSURE = 'closure';

	public const ARROW_FUNCTION = 'arrowFunction';

	public const PROPERTY_HOOK = 'propertyHook';

	private string $kind;

	/** @var ClassMethod|Function_|Closure|ArrowFunction|PropertyHook */
	private $node;

	private ?ClassLike $class;

	private bool $inWrittenPlace;

	private ?int $phpVersionId;

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction|PropertyHook $node
	 */
	public function __construct(string $kind, $node, ?ClassLike $class, bool $inWrittenPlace, ?int $phpVersionId)
	{
		$this->kind = $kind;
		$this->node = $node;
		$this->class = $class;
		$this->inWrittenPlace = $inWrittenPlace;
		$this->phpVersionId = $phpVersionId;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	/**
	 * @return ClassMethod|Function_|Closure|ArrowFunction|PropertyHook
	 */
	public function getNode()
	{
		return $this->node;
	}

	// The class a method or property hook is declared in.
	public function getClass(): ?ClassLike
	{
		return $this->class;
	}

	// Whether a closure or an arrow function is created while computing a place the body writes.
	public function isInWrittenPlace(): bool
	{
		return $this->inWrittenPlace;
	}

	public function effects(): VariableEffects
	{
		return VariableEffects::of($this->node, $this->phpVersionId);
	}

}
