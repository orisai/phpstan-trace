<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Dispatch;

use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;
use function array_slice;
use function count;
use function is_string;
use function strtolower;

/**
 * Whether a call may take an argument by reference, by the callee's declaration: a function by its name, a method of
 * the receiver's class, a constructor of the class `new` names or writes.
 */
final class ArgumentPassing
{

	private ReflectionProvider $reflectionProvider;

	public function __construct(ReflectionProvider $reflectionProvider)
	{
		$this->reflectionProvider = $reflectionProvider;
	}

	/**
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass the class whose code makes the call (`self`, `static`, `parent`), null
	 *     in a function or a script's top level
	 * @param callable(Expr): (ClassReflection|null) $receiverOf the class of a method call's receiver, null where it is
	 *     not known
	 * @param callable(string): void $read told the file of each declaration read
	 * @return bool true also where the callee is not known
	 */
	public function byReference(
		CallLike $call,
		int $position,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		callable $receiverOf,
		callable $read
	): bool
	{
		return $this->declared($call, $position, $effects, $lexicalClass, $receiverOf, $read) ?? true;
	}

	/**
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass as for byReference()
	 * @param callable(Expr): (ClassReflection|null) $receiverOf
	 * @param callable(string): void $read
	 * @return bool|null null where the callee is not known
	 */
	public function declared(
		CallLike $call,
		int $position,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		callable $receiverOf,
		callable $read
	): ?bool
	{
		$arg = self::argument($call, $position);
		$signatures = $arg === null ? null : $this->signatures($call, $effects, $lexicalClass, $receiverOf, $read);
		if ($arg === null || $signatures === null) {
			return null;
		}

		foreach ($signatures as $parameters) {
			$last = $parameters === [] ? null : $parameters[count($parameters) - 1];
			$variadic = $last !== null && $last[2] ? $last : null;
			if ($arg->unpack) {
				$taken = array_slice($parameters, $position);
			} elseif ($arg->name !== null) {
				$taken = [$variadic];
				foreach ($parameters as $parameter) {
					if ($parameter[0] === $arg->name->toString()) {
						$taken = [$parameter];
					}
				}
			} else {
				$taken = [$parameters[$position] ?? $variadic];
			}

			foreach ($taken as $parameter) {
				if ($parameter !== null && $parameter[1]) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The callee's declaration and the name of its one parameter taking the argument, where the argument is not
	 * unpacked and the parameter is not variadic.
	 *
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass as for byReference()
	 * @param callable(Expr): (ClassReflection|null) $receiverOf
	 * @param callable(string): void $read
	 * @return array{FunctionReflection|ExtendedMethodReflection, string}|null null also where the callee is not known
	 */
	public function parameter(
		CallLike $call,
		int $position,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		callable $receiverOf,
		callable $read
	): ?array
	{
		$arg = self::argument($call, $position);
		$callee = $arg === null || $arg->unpack
			? null
			: $this->callee($call, $effects, $lexicalClass, $receiverOf, $read);
		if ($arg === null || $callee === null || $callee === false) {
			return null;
		}

		$variants = $callee->getVariants();
		if (count($variants) !== 1) {
			return null;
		}

		$parameters = $variants[0]->getParameters();
		$taken = $parameters[$position] ?? null;
		if ($arg->name !== null) {
			$taken = null;
			foreach ($parameters as $parameter) {
				if ($parameter->getName() === $arg->name->toString()) {
					$taken = $parameter;
				}
			}
		}

		return $taken === null || $taken->isVariadic() ? null : [$callee, $taken->getName()];
	}

	private static function argument(CallLike $call, int $position): ?Arg
	{
		$args = [];
		foreach ($call->getRawArgs() as $arg) {
			if ($arg instanceof Arg) {
				$args[] = $arg;
			}
		}

		return $args[$position] ?? null;
	}

	/**
	 * The parameters of each variant of the callee: the name, whether taken by reference, whether variadic.
	 *
	 * @param callable(Expr): (ClassReflection|null) $receiverOf
	 * @param callable(string): void $read
	 * @return list<list<array{string, bool, bool}>>|null null where the callee is not known
	 */
	private function signatures(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		callable $receiverOf,
		callable $read
	): ?array
	{
		if ($call instanceof New_ && $call->class instanceof Class_) {
			$constructor = $call->class->getMethod('__construct');
			if ($constructor !== null) {
				return [self::written($constructor)];
			}

			if ($call->class->getTraitUses() !== []) {
				return null;
			}

			if ($call->class->extends === null) {
				return [];
			}

			$call = new New_($call->class->extends, $call->args);
		}

		$callee = $this->callee($call, $effects, $lexicalClass, $receiverOf, $read);
		if ($callee === null) {
			return null;
		}

		$signatures = [];
		foreach ($callee === false ? [] : $callee->getVariants() as $variant) {
			$parameters = [];
			foreach ($variant->getParameters() as $parameter) {
				$parameters[] = [
					$parameter->getName(),
					!$parameter->passedByReference()->no(),
					$parameter->isVariadic(),
				];
			}

			$signatures[] = $parameters;
		}

		return $signatures;
	}

	/**
	 * @return list<array{string, bool, bool}>
	 */
	private static function written(ClassMethod $constructor): array
	{
		$parameters = [];
		foreach ($constructor->params as $param) {
			$name = $param->var instanceof Variable && is_string($param->var->name) ? $param->var->name : '';
			$parameters[] = [$name, $param->byRef, $param->variadic];
		}

		return $parameters;
	}

	/**
	 * The declaration a call runs.
	 *
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass as for byReference()
	 * @param callable(Expr): (ClassReflection|null) $receiverOf
	 * @param callable(string): void $read
	 * @return FunctionReflection|ExtendedMethodReflection|false|null false for a class without a constructor, null
	 *     where the callee is not known
	 */
	public function callee(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		callable $receiverOf,
		callable $read
	)
	{
		if ($call instanceof FuncCall) {
			$fact = $effects->callOf($call);

			return $fact === null ? null : $this->functionOf($fact->getFunctionCandidates(), $read);
		}

		if ($call instanceof New_) {
			if (!$call->class instanceof Name) {
				return null;
			}

			$class = $this->named($call->class, $lexicalClass);
			if (
				$class === null
				|| (strtolower(
					$call->class->toString(),
				) === 'static' && ($lexicalClass === null || !$lexicalClass->isFinal()))
			) {
				return null;
			}

			$constructor = $class->getNativeReflection()->getConstructor();
			if ($constructor === null) {
				self::readClass($class, $read);

				return false;
			}

			return $this->methodOf($class, $constructor->getName(), $read);
		}

		if ($call instanceof StaticCall) {
			if (!$call->class instanceof Name || !$call->name instanceof Identifier) {
				return null;
			}

			$class = $this->named($call->class, $lexicalClass);
			$constructor = strtolower($call->name->toString()) === '__construct';

			return $class === null || ($constructor && strtolower($call->class->toString()) === 'static')
				? null
				: $this->methodOf($class, $call->name->toString(), $read);
		}

		if (($call instanceof MethodCall || $call instanceof NullsafeMethodCall) && $call->name instanceof Identifier) {
			$class = $receiverOf($call->var);

			return $class === null ? null : $this->methodOf($class, $call->name->toString(), $read);
		}

		return null;
	}

	/**
	 * @param list<string> $candidates
	 * @param callable(string): void $read
	 */
	private function functionOf(array $candidates, callable $read): ?FunctionReflection
	{
		foreach ($candidates as $candidate) {
			$name = new Name($candidate);
			if (!$this->reflectionProvider->hasFunction($name, null)) {
				continue;
			}

			$function = $this->reflectionProvider->getFunction($name, null);
			$file = $function->getFileName();
			if ($file !== null) {
				$read($file);
			}

			return $function;
		}

		return null;
	}

	/**
	 * @param callable(string): void $read
	 */
	private function methodOf(ClassReflection $class, string $name, callable $read): ?ExtendedMethodReflection
	{
		if (!$class->hasNativeMethod($name)) {
			return null;
		}

		$method = $class->getNativeMethod($name);
		self::readClass($method->getDeclaringClass(), $read);

		return $method;
	}

	/**
	 * @param callable(string): void $read
	 */
	private static function readClass(ClassReflection $class, callable $read): void
	{
		$file = $class->getFileName();
		if ($file !== null) {
			$read($file);
		}
	}

	private function named(Name $name, ?ClassReflection $lexicalClass): ?ClassReflection
	{
		$lower = strtolower($name->toString());
		if ($lower === 'self' || $lower === 'static' || $lower === 'parent') {
			if ($lexicalClass === null) {
				return null;
			}

			return $lower === 'parent' ? $lexicalClass->getParentClass() : $lexicalClass;
		}

		return $this->reflectionProvider->hasClass($name->toString())
			? $this->reflectionProvider->getClass($name->toString())
			: null;
	}

}
