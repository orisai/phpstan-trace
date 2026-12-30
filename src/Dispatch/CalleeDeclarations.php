<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Dispatch;

use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\TrinaryLogic;
use PHPStan\Type\NeverType;
use PHPStan\Type\TypeUtils;
use function array_key_exists;
use function strtolower;

/**
 * What traces ask of the declarations of the functions and methods they call, each read once per process.
 *
 * @phpstan-type BoundThis array{array<int, true>, array<string, true>}
 * @phpstan-type Invoked array{array<int, true>, array<string, true>, int|null}
 *
 * @internal
 */
final class CalleeDeclarations
{

	private ReflectionProvider $reflectionProvider;

	/** @var array<string, FunctionReflection|null> */
	private array $functions = [];

	/** @var array<string, bool> */
	private array $never = [];

	/** @var array<string, BoundThis> */
	private array $boundThis = [];

	/** @var array<string, Invoked> */
	private array $invoked = [];

	public function __construct(ReflectionProvider $reflectionProvider)
	{
		$this->reflectionProvider = $reflectionProvider;
	}

	public function reads(ReflectionProvider $reflectionProvider): bool
	{
		return $this->reflectionProvider === $reflectionProvider;
	}

	/**
	 * @return FunctionReflection|null null for a function named by an expression or not known
	 */
	public function functionOf(FuncCall $call): ?FunctionReflection
	{
		$name = $call->name;
		if (!$name instanceof Name) {
			return null;
		}

		$namespaced = $name->getAttribute('namespacedName');
		$namespaced = $namespaced instanceof Name ? $namespaced->toString() : null;
		$global = $name->toString();
		$key = $namespaced . "\0" . $global;
		if (array_key_exists($key, $this->functions)) {
			return $this->functions[$key];
		}

		$this->functions[$key] = null;
		foreach ($namespaced === null ? [$global] : [$namespaced, $global] as $candidate) {
			$candidate = new FullyQualified($candidate);
			if ($this->reflectionProvider->hasFunction($candidate, null)) {
				return $this->functions[$key] = $this->reflectionProvider->getFunction($candidate, null);
			}
		}

		return null;
	}

	/** Whether the method the class declares or inherits returns an explicit `never`. */
	public function returnsNever(string $className, string $methodName): bool
	{
		$key = $className . '::' . strtolower($methodName);
		if (isset($this->never[$key])) {
			return $this->never[$key];
		}

		if (!$this->reflectionProvider->hasClass($className)) {
			return $this->never[$key] = false; // @codeCoverageIgnore PHPStan internals: unknown declaring class
		}

		$class = $this->reflectionProvider->getClass($className);
		if (!$class->hasNativeMethod($methodName)) {
			return $this->never[$key] = false;
		}

		$returnType = $class->getNativeMethod($methodName)->getVariants()[0]->getReturnType();

		return $this->never[$key] = $returnType instanceof NeverType && $returnType->isExplicit();
	}

	/**
	 * The parameters of a function binding the `$this` of the closure they take (`@param-closure-this`).
	 *
	 * @return BoundThis by position and by name
	 */
	public function boundThisOfFunction(FunctionReflection $function): array
	{
		return $this->boundThis[strtolower($function->getName())]
			??= self::boundThis($function->getVariants()[0]->getParameters());
	}

	/**
	 * The parameters of a method binding the `$this` of the closure they take (`@param-closure-this`).
	 *
	 * @return BoundThis by position and by name, none for a method the class does not have
	 */
	public function boundThisOfMethod(ClassReflection $class, string $methodName): array
	{
		return $this->boundThis[$class->getName() . '::' . strtolower($methodName)]
			??= $class->hasNativeMethod($methodName)
				? self::boundThis($class->getNativeMethod($methodName)->getVariants()[0]->getParameters())
				: [[], []];
	}

	/**
	 * @param list<ParameterReflection> $parameters
	 * @return BoundThis
	 */
	private static function boundThis(array $parameters): array
	{
		$positions = [];
		$names = [];
		foreach ($parameters as $position => $parameter) {
			if ($parameter instanceof ExtendedParameterReflection && $parameter->getClosureThisType() !== null) {
				$positions[$position] = true;
				$names[$parameter->getName()] = true;
			}
		}

		return [$positions, $names];
	}

	/**
	 * The parameters of a function whose callable PHPStan takes as invoked before the function returns.
	 *
	 * @return Invoked by position and by name, with the position of a variadic one
	 */
	public function invokedByFunction(FunctionReflection $function): array
	{
		return $this->invoked[strtolower($function->getName())]
			??= self::invoked($function->getVariants()[0]->getParameters(), true);
	}

	/**
	 * The parameters of a method whose callable PHPStan takes as invoked before the method returns
	 * (`@param-immediately-invoked-callable`).
	 *
	 * @return Invoked by position and by name, with the position of a variadic one, none for a method the class lacks
	 */
	public function invokedByMethod(ClassReflection $class, string $methodName): array
	{
		return $this->invoked[$class->getName() . '::' . strtolower($methodName)]
			??= $class->hasNativeMethod($methodName)
				? self::invoked($class->getNativeMethod($methodName)->getVariants()[0]->getParameters(), false)
				: [[], [], null];
	}

	/**
	 * @param list<ParameterReflection> $parameters
	 * @return Invoked
	 */
	private static function invoked(array $parameters, bool $byFunction): array
	{
		$positions = [];
		$names = [];
		$variadic = null;
		foreach ($parameters as $position => $parameter) {
			$invoked = $parameter instanceof ExtendedParameterReflection
				? $parameter->isImmediatelyInvokedCallable()
				: TrinaryLogic::createMaybe();
			if (
				$invoked->no()
				|| (!$invoked->yes() && (!$byFunction || TypeUtils::findCallableType($parameter->getType()) === null))
			) {
				continue;
			}

			$positions[$position] = true;
			$names[$parameter->getName()] = true;
			$variadic = $parameter->isVariadic() ? $position : $variadic;
		}

		return [$positions, $names, $variadic];
	}

}
