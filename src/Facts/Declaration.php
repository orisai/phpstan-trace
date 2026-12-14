<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;

/**
 * A function-like declared in a body: a named function, a method or property hook of a class declared there (an
 * anonymous one included; the hooks of a promoted property follow their constructor), a closure or an arrow function. Listing it computes nothing; its effects are computed when asked.
 */
final class Declaration
{

	public const FUNCTION = 'function';

	public const METHOD = 'method';

	public const CLOSURE = 'closure';

	public const ARROW_FUNCTION = 'arrowFunction';

	public const PROPERTY_HOOK = 'propertyHook';

	/**
	 * Where a closure or an arrow function in a constant expression is (PHP 8.5): a parameter's default or attribute
	 * (a declaration of the function-like taking the parameter), an attribute's argument, a property's default, a class
	 * constant's or an enum case's value (declarations of the body declaring the class or function-like).
	 */
	public const IN_PARAMETER = 'parameter';

	public const IN_ATTRIBUTE = 'attribute';

	public const IN_PROPERTY = 'property';

	public const IN_CLASS_CONSTANT = 'classConstant';

	public const IN_ENUM_CASE = 'enumCase';

	private string $kind;

	/** @var ClassMethod|Function_|Closure|ArrowFunction|PropertyHook */
	private $node;

	private ?ClassLike $class;

	private bool $inWrittenPlace;

	private ?int $phpVersionId;

	private ?string $constantExpression;

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction|PropertyHook $node
	 */
	public function __construct(
		string $kind,
		$node,
		?ClassLike $class,
		bool $inWrittenPlace,
		?int $phpVersionId,
		?string $constantExpression = null
	)
	{
		$this->constantExpression = $constantExpression;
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

	/** The class a method or property hook is declared in. */
	public function getClass(): ?ClassLike
	{
		return $this->class;
	}

	/** Whether a closure or an arrow function is created while computing a place the body writes. */
	public function isInWrittenPlace(): bool
	{
		return $this->inWrittenPlace;
	}

	/** Where a closure or an arrow function of a constant expression is (IN_*), null for any other declaration. */
	public function getConstantExpression(): ?string
	{
		return $this->constantExpression;
	}

	public function effects(): VariableEffects
	{
		return VariableEffects::of($this->node, $this->phpVersionId);
	}

}
