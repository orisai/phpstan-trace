<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Dispatch;

use OriPhpstan\Trace\Compose\ExpressionTypes;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Facts\Selection;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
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
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\Php\PhpPropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_keys;
use function array_slice;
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

	/** @var array<string, true> */
	private array $readFiles = [];

	/** @var array<string, array{ClassMethod|Function_|Closure|ArrowFunction, Expr|false|null, list<string>}> */
	private array $assigned = [];

	/** @var array<int, array<string, true>> */
	private array $recordings = [];

	private DeclarationMemo $memo;

	private ?ExpressionTypes $types;

	private ?VendorBoundary $boundary;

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
	}

	/**
	 * @return ClassReflection|null null where one class is not declared
	 */
	public function classOf(Expr $expr, Frame $frame, int $depth = 0): ?ClassReflection
	{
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
		$body = $frame->getNode();
		$key = $kind . "\0" . ($frame->isFree()
			? ''
			: $frame->getEntryClass()->getName() . "\0" . $frame->getLexicalClass()->getName())
			. "\0" . spl_object_id($body) . "\0" . spl_object_id($node);

		return $this->memoized($key, [$node, $body], $compute);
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
			foreach ($known[1] as $file) {
				$this->readFile($file);
			}

			return $known[0];
		}

		$recording = count($this->recordings);
		$this->recordings[$recording] = [];
		try {
			$value = $compute();
			$files = array_keys($this->recordings[$recording]);
		} finally {
			unset($this->recordings[$recording]);
		}

		$this->memo->set($key, $nodes, $value, $files);

		return $value;
	}

	private function resolved(Expr $expr, Frame $frame, int $depth): ?ClassReflection
	{
		if ($expr instanceof Variable && $expr->name === 'this') {
			return $frame->isFree() ? null : $frame->getEntryClass();
		}

		if ($depth > self::MAX_DEPTH) {
			return null;
		}

		if ($expr instanceof New_) {
			return $expr->class instanceof Name ? $this->named($this->nameOf($expr->class, $frame)) : null;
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
		$files = [];
		foreach ($this->readFiles as $file => $_) {
			$files[] = $file;
		}

		return $files;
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
		$key = ($frame->isFree() ? '' : $frame->getEntryClass()->getName() . "\0" . $frame->getLexicalClass()->getName())
			. "\0" . spl_object_id($node) . "\0" . $name . "\0" . $depth;
		$known = $this->assigned[$key] ?? null;
		if ($known !== null && $known[0] === $node) {
			foreach ($known[2] as $file) {
				$this->readFile($file);
			}

			return $known[1];
		}

		$effects = VariableEffects::of($node);
		$recording = count($this->recordings);
		$this->recordings[$recording] = [];
		try {
			$assigned = Selection::assignedOnceAsDeclaredClasses(
				$effects,
				$name,
				fn (CallLike $call, int $position): bool => $this->takesByReference(
					$call,
					$position,
					$effects,
					$frame,
					$depth,
				),
			);
			$files = array_keys($this->recordings[$recording]);
		} finally {
			unset($this->recordings[$recording]);
		}

		$this->assigned[$key] = [$node, $assigned, $files];

		return $assigned;
	}

	/**
	 * Whether the call may take its argument at the position by reference, by the callee's declaration (an override
	 * cannot change how a parameter is passed).
	 */
	private function takesByReference(
		CallLike $call,
		int $position,
		VariableEffects $effects,
		Frame $frame,
		int $depth
	): bool
	{
		$args = [];
		foreach ($call->getRawArgs() as $arg) {
			if ($arg instanceof Arg) {
				$args[] = $arg;
			}
		}

		$arg = $args[$position] ?? null;
		$variants = $arg === null ? null : $this->calleeVariants($call, $effects, $frame, $depth);
		if ($arg === null || $variants === null) {
			return true;
		}

		foreach ($variants as $variant) {
			$parameters = $variant->getParameters();
			$last = $parameters === [] ? null : $parameters[count($parameters) - 1];
			$variadic = $last !== null && $last->isVariadic() ? $last : null;
			if ($arg->unpack) {
				$taken = array_slice($parameters, $position);
			} elseif ($arg->name !== null) {
				$taken = [$variadic];
				foreach ($parameters as $parameter) {
					if ($parameter->getName() === $arg->name->toString()) {
						$taken = [$parameter];
					}
				}
			} else {
				$taken = [$parameters[$position] ?? $variadic];
			}

			foreach ($taken as $parameter) {
				if ($parameter !== null && !$parameter->passedByReference()->no()) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @return list<ParametersAcceptor>|null null where the callee is not known
	 */
	private function calleeVariants(CallLike $call, VariableEffects $effects, Frame $frame, int $depth): ?array
	{
		if ($call instanceof FuncCall) {
			foreach ($effects->calls() as $fact) {
				if ($fact->getNode() !== $call) {
					continue;
				}

				foreach ($fact->getFunctionCandidates() as $candidate) {
					$name = new Name($candidate);
					if (!$this->reflectionProvider->hasFunction($name, null)) {
						continue;
					}

					$function = $this->reflectionProvider->getFunction($name, null);
					$file = $function->getFileName();
					if ($file !== null) {
						$this->readFile($file);
					}

					return $function->getVariants();
				}
			}

			return null;
		}

		if ($call instanceof New_) {
			if (!$call->class instanceof Name) {
				return null;
			}

			$class = $this->nameOf($call->class, $frame);
			if (
				$class === null
				|| (strtolower($call->class->toString()) === 'static' && !$frame->getLexicalClass()->isFinal())
			) {
				return null;
			}

			$this->read($class);
			$constructor = $class->getNativeReflection()->getConstructor();

			return $constructor === null ? [] : $this->methodVariants($class, $constructor->getName());
		}

		if ($call instanceof StaticCall) {
			if (!$call->class instanceof Name || !$call->name instanceof Identifier) {
				return null;
			}

			$class = $this->nameOf($call->class, $frame);
			$constructor = strtolower($call->name->toString()) === '__construct';

			return $class === null || ($constructor && strtolower($call->class->toString()) === 'static')
				? null
				: $this->methodVariants($class, $call->name->toString());
		}

		if (($call instanceof MethodCall || $call instanceof NullsafeMethodCall) && $call->name instanceof Identifier) {
			$class = $this->classOf($call->var, $frame, $depth + 1);

			return $class === null ? null : $this->methodVariants($class, $call->name->toString());
		}

		return null;
	}

	/**
	 * @return list<ParametersAcceptor>|null
	 */
	private function methodVariants(ClassReflection $class, string $name): ?array
	{
		if (!$class->hasNativeMethod($name)) {
			return null;
		}

		$method = $class->getNativeMethod($name);
		$this->read($method->getDeclaringClass());

		return $method->getVariants();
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
		foreach ($read as $file) {
			$this->readFile($file);
		}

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
		foreach ($this->recordings as $index => $_) {
			$this->recordings[$index][$file] = true;
		}
	}

}
