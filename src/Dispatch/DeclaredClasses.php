<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Dispatch;

use OriPhpstan\Trace\Compose\ExpressionTypes;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Facts\Selection;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\OutOfClassScope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\Php\PhpPropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_fill_keys;
use function count;
use function is_string;
use function spl_object_id;
use function strtolower;

/**
 * The class an expression is declared to hold, without a scope: `$this`, a `new`, a local assigned once, a parameter,
 * property or call by its declared type (PHPDoc included); the classes whose declarations were read are recorded.
 */
final class DeclaredClasses
{

	public const MAX_DEPTH = 8;

	private ReflectionProvider $reflectionProvider;

	/** @var array<int|string, true> files and the memo's lists of files, in the order they were first read */
	private array $readFiles = [];

	/** @var list<string>|null the files of the first reads */
	private ?array $fileList = null;

	private int $fileListReads = 0;

	/** @var array<string, array{ClassMethod|Function_|Closure|ArrowFunction, Expr|false|null, int}> */
	private array $assigned = [];

	/** @var array<int|string, true>|null what the answer being computed read; null while none is */
	private ?array $recorded = null;

	/** @var list<string> the files the last typed expression depends on */
	private array $typedFiles = [];

	private int $typedList = 0;

	private DeclarationMemo $memo;

	private ?ExpressionTypes $types;

	private ?VendorBoundary $boundary;

	private ArgumentPassing $arguments;

	public function __construct(
		ReflectionProvider $reflectionProvider,
		?DeclarationMemo $memo = null,
		?ExpressionTypes $types = null,
		?VendorBoundary $boundary = null
	)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->memo = $memo ?? new DeclarationMemo();
		$this->types = $boundary === null ? null : $types;
		$this->boundary = $boundary;
		$this->arguments = new ArgumentPassing($reflectionProvider);
	}

	/**
	 * @return ClassReflection|null null where one class is not declared
	 */
	public function classOf(Expr $expr, Frame $frame, int $depth = 0): ?ClassReflection
	{
		if ($expr instanceof Variable && $expr->name === 'this') {
			return $frame->isFree() ? null : $frame->getEntryClass();
		}

		return self::classIn(
			$this->remembered(
				'class' . "\0" . $depth,
				$expr,
				$frame,
				fn (): ?ClassReflection => $this->resolved($expr, $frame, $depth),
			),
		);
	}

	/**
	 * An answer of the kind about the node in the frame's body, computed once.
	 *
	 * @param callable(): (string|null) $compute
	 */
	public function rememberedName(string $kind, Node $node, Frame $frame, callable $compute): ?string
	{
		$name = $this->remembered($kind, $node, $frame, $compute);

		return is_string($name) ? $name : null;
	}

	/**
	 * @param ClassReflection|string|null $value
	 */
	private static function classIn($value): ?ClassReflection
	{
		return $value === null || is_string($value) ? null : $value;
	}

	/**
	 * What the compute reads is recorded with its answer and read again where the answer is taken from the memo. What an
	 * answer depends on is the frame's class and body, not the path reaching it.
	 *
	 * @param callable(): (ClassReflection|string|null) $compute
	 * @return ClassReflection|string|null
	 */
	private function remembered(string $kind, Node $node, Frame $frame, callable $compute)
	{
		return $this->memoized(
			$kind . "\0" . spl_object_id($node) . "\0" . $frame->declarationKey(),
			[$node, $frame->getNode()],
			$compute,
		);
	}

	/**
	 * @param array{Node, Node}|null $nodes
	 * @param callable(): (ClassReflection|string|null) $compute
	 * @return ClassReflection|string|null
	 */
	private function memoized(string $key, ?array $nodes, callable $compute)
	{
		$known = $this->memo->get($key, $nodes);
		if ($known !== null) {
			$this->readList($known[1]);

			return $known[0];
		}

		$outer = $this->recorded;
		$this->recorded = [];
		try {
			$value = $compute();
		} finally {
			$list = $this->memo->listOf($this->recorded);
			$this->recorded = $outer;
			$this->readList($list);
		}

		$this->memo->set($key, $nodes, $value, $list);

		return $value;
	}

	private function resolved(Expr $expr, Frame $frame, int $depth): ?ClassReflection
	{
		if ($depth > self::MAX_DEPTH) {
			return null;
		}

		if ($expr instanceof New_) {
			return $expr->class instanceof Name ? $this->named($this->nameOf($expr->class, $frame)) : null;
		}

		if ($expr instanceof Clone_) {
			return $this->classOf($expr->expr, $frame, $depth + 1);
		}

		if ($expr instanceof Variable && is_string($expr->name)) {
			return $this->variable($expr->name, $frame, $depth) ?? $this->typed($expr, $frame);
		}

		if (
			(
				$expr instanceof PropertyFetch
				|| $expr instanceof NullsafePropertyFetch
			)
			&& $expr->name instanceof Identifier
		) {
			$owner = $this->classOf($expr->var, $frame, $depth + 1);
			$name = $expr->name->toString();
			$private = $owner === null ? null : $this->ownPrivate($expr->var, $name, $frame);
			if ($owner !== null && $private !== null) {
				$this->read($private->getDeclaringClass());

				return $this->single($private->getReadableType(), $owner);
			}

			if ($owner === null || !$owner->hasInstanceProperty($name)) {
				return null;
			}

			$property = $owner->getInstanceProperty($name, new OutOfClassScope());
			$this->read($property->getDeclaringClass());

			return $this->single($property->getReadableType(), $owner);
		}

		if (($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) && $expr->name instanceof Identifier) {
			return $this->returned($this->classOf($expr->var, $frame, $depth + 1), $expr->name->toString());
		}

		if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier) {
			return $this->returned($this->nameOf($expr->class, $frame), $expr->name->toString());
		}

		return null;
	}

	/**
	 * @return list<string>
	 */
	public function getReadFiles(): array
	{
		if ($this->fileList === null || $this->fileListReads !== count($this->readFiles)) {
			$this->fileList = $this->memo->filesOf($this->readFiles);
			$this->fileListReads = count($this->readFiles);
		}

		return $this->fileList;
	}

	private function returned(?ClassReflection $owner, string $name): ?ClassReflection
	{
		if ($owner === null) {
			return null;
		}

		return self::classIn($this->memoized(
			'returned' . "\0" . $owner->getName() . "\0" . strtolower($name),
			null,
			fn (): ?ClassReflection => $this->returnedBy($owner, $name),
		));
	}

	private function returnedBy(ClassReflection $owner, string $name): ?ClassReflection
	{
		if (!$owner->hasMethod($name)) {
			return null;
		}

		$method = $owner->getMethod($name, new OutOfClassScope());
		$this->read($method->getDeclaringClass());

		return $this->single($method->getVariants()[0]->getReturnType(), $owner);
	}

	private function variable(string $name, Frame $frame, int $depth): ?ClassReflection
	{
		$node = $frame->getNode();
		$assigned = $this->assignedOnce($node, $name, $frame, $depth);
		if ($assigned === false) {
			return null;
		}

		if ($assigned !== null) {
			return $this->classOf($assigned, $frame, $depth + 1);
		}

		foreach ($node->params as $param) {
			if (!$param->var instanceof Variable || $param->var->name !== $name) {
				continue;
			}

			if ($param->variadic) {
				return null;
			}

			if ($node instanceof ClassMethod && !$frame->isFree()) {
				$lexical = $frame->getLexicalClass();
				if ($lexical->hasNativeMethod($node->name->toString())) {
					foreach ($lexical->getNativeMethod(
						$node->name->toString(),
					)->getVariants()[0]->getParameters() as $parameter) {
						if ($parameter->getName() === $name) {
							$this->read($lexical);

							return $this->single($parameter->getType(), $lexical);
						}
					}
				}
			}

			return $param->type instanceof Name ? $this->named($this->nameOf($param->type, $frame)) : null;
		}

		return null;
	}

	/**
	 * The one expression a body assigns to a local of its own and writes no other way; null for none, false where it
	 * may hold anything else.
	 *
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 * @return Expr|false|null
	 */
	private function assignedOnce($node, string $name, Frame $frame, int $depth)
	{
		$key = $name . "\0" . $depth . "\0" . $frame->declarationKey();
		$known = $this->assigned[$key] ?? null;
		if ($known !== null && $known[0] === $node) {
			$this->readList($known[2]);

			return $known[1];
		}

		$effects = VariableEffects::of($node);
		$outer = $this->recorded;
		$this->recorded = [];
		try {
			$assigned = Selection::assignedOnceAsDeclaredClasses(
				$effects,
				$name,
				fn (CallLike $call, int $position): bool => $this->arguments->byReference(
					$call,
					$position,
					$effects,
					$frame->isFree() ? null : $frame->getLexicalClass(),
					fn (Expr $receiver): ?ClassReflection => $this->classOf($receiver, $frame, $depth + 1),
					function (string $file): void {
						$this->readFile($file);
					},
				),
			);
		} finally {
			$list = $this->memo->listOf($this->recorded);
			$this->recorded = $outer;
			$this->readList($list);
		}

		$this->assigned[$key] = [$node, $assigned, $list];

		return $assigned;
	}

	/** `$this->x` in a body of a class declaring a private `x` is that property, whichever subclass runs the body. */
	private function ownPrivate(Expr $var, string $name, Frame $frame): ?PhpPropertyReflection
	{
		if (!$var instanceof Variable || $var->name !== 'this' || $frame->isFree()) {
			return null;
		}

		$lexical = $frame->getLexicalClass();
		if (!$lexical->hasNativeProperty($name)) {
			return null;
		}

		$property = $lexical->getNativeProperty($name);

		return $property->isPrivate() && !$property->isStatic() ? $property : null;
	}

	/**
	 * A local of a script or function whose body declares no class for it (one an included file defines, a `@var` of the
	 * assignment, a generic factory's result) is the class PHPStan's scope gives it at the read.
	 */
	private function typed(Variable $expr, Frame $frame): ?ClassReflection
	{
		if (
			$this->types === null
			|| $this->boundary === null
			|| !$frame->isFree()
			|| !$this->boundary->isFirstParty($frame->getStandingFile())
		) {
			return null;
		}

		$read = [];
		$type = TypeCombinator::removeNull($this->types->typeOf($expr, $frame, $read));
		if ($read !== $this->typedFiles) {
			$this->typedFiles = $read;
			$this->typedList = $this->memo->listOf(array_fill_keys($read, true));
		}

		$this->readList($this->typedList);

		$classes = $type->getObjectClassReflections();

		return count($classes) === 1 ? $this->named($classes[0]) : null;
	}

	private function nameOf(Name $name, Frame $frame): ?ClassReflection
	{
		$lower = strtolower($name->toString());
		if ($lower === 'self') {
			return $frame->isFree() ? null : $frame->getLexicalClass();
		}

		if ($lower === 'static') {
			return $frame->isFree() ? null : $frame->getEntryClass();
		}

		if ($lower === 'parent') {
			return $frame->isFree() ? null : $frame->getLexicalClass()->getParentClass();
		}

		return $this->reflectionProvider->hasClass($name->toString())
			? $this->reflectionProvider->getClass($name->toString())
			: null;
	}

	private function single(Type $type, ClassReflection $owner): ?ClassReflection
	{
		$type = TypeCombinator::removeNull($type);
		if ($type instanceof StaticType) {
			return $owner;
		}

		$classes = $type->getObjectClassReflections();

		return count($classes) === 1 ? $this->named($classes[0]) : null;
	}

	private function named(?ClassReflection $class): ?ClassReflection
	{
		if ($class === null) {
			return null;
		}

		$this->read($class);
		foreach ($class->getAncestors() as $ancestor) {
			$this->read($ancestor);
		}

		return $class;
	}

	private function read(ClassReflection $class): void
	{
		$file = $class->getFileName();
		if ($file !== null) {
			$this->readFile($file);
		}
	}

	private function readFile(string $file): void
	{
		$this->readFiles[$file] = true;
		if ($this->recorded !== null) {
			$this->recorded[$file] = true;
		}
	}

	/** Records the list whole, whatever it holds. */
	private function readList(int $list): void
	{
		if ($list === 0) {
			return;
		}

		$this->readFiles[$list] = true;
		if ($this->recorded !== null) {
			$this->recorded[$list] = true;
		}
	}

}
