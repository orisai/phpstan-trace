<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Container;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\InstantiationCallableNode;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Node\PropertyHookReturnStatementsNode;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\FunctionParameterOutTypeExtension;
use PHPStan\Type\MethodParameterOutTypeExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\StaticMethodParameterOutTypeExtension;
use PHPStan\Type\Type;
use function count;
use function end;

// Feeds a body's scope tier from a PHPStan walk the consumer already runs: called with each node and its scope (a rule,
// a collector or a node callback; PHPStan's first-class callable nodes stand for their calls), it answers the body's calls (callee resolved, a `never` call, each argument's read
// and write by the parameter it binds: by value, by reference, promised by an out type, `@param-out`, a parameter-out
// extension) and its conditions PHPStan decides. Nodes not of the body (a declared function-like's) are skipped. Only
// PHPStan's public API: the scope's types and method reflections, the reflection provider, the parameter acceptor
// selection, the parameter-out extensions by their tags.
final class ScopeFeed
{

	private ReflectionProvider $reflectionProvider;

	private Container $container;

	/** @var array<string, array<mixed>> */
	private array $extensions = [];

	public function __construct(ReflectionProvider $reflectionProvider, Container $container)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->container = $container;
	}

	public function feed(Node $node, Scope $scope, VariableEffects $facts): void
	{
		$scoped = $facts->scope();
		if ($this->ends($node, $facts->getNode())) {
			$scoped->complete();

			return;
		}

		$written = WriteBackAdapter::variableOf($node);
		if ($written !== null) {
			$scoped->feedWriteBack($written);

			return;
		}

		if (
			$node instanceof FunctionCallableNode // @phpstan-ignore phpstanApi.instanceofAssumption (a first-class callable)
			|| $node instanceof MethodCallableNode // @phpstan-ignore phpstanApi.instanceofAssumption
			|| $node instanceof StaticMethodCallableNode // @phpstan-ignore phpstanApi.instanceofAssumption
			|| $node instanceof InstantiationCallableNode // @phpstan-ignore phpstanApi.instanceofAssumption
		) {
			$node = $node->getOriginalNode();
		}

		if (
			$node instanceof FuncCall
			|| $node instanceof MethodCall
			|| $node instanceof NullsafeMethodCall
			|| $node instanceof StaticCall
			|| $node instanceof New_
		) {
			$call = $scoped->callOf($node);
			if ($call !== null) {
				$scoped->feedCall($call, $this->call($call, $scope));
			}

			return;
		}

		$conditions = [];
		if ($node instanceof If_ || $node instanceof ElseIf_ || $node instanceof While_ || $node instanceof Ternary) {
			$conditions[] = $node->cond;
		} elseif ($node instanceof For_ && $node->cond !== []) {
			$conditions[] = $node->cond[count($node->cond) - 1];
		}

		foreach ($conditions as $condition) {
			$value = $scope->getType($condition)->toBoolean();
			if (($value->isTrue()->yes() || $value->isFalse()->yes()) && $scoped->knowsCondition($condition)) {
				$scoped->feedCondition($condition, $value->isTrue()->yes());
			}
		}
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction|PropertyHook $body
	 */
	private function ends(Node $node, $body): bool
	{
		if ($node instanceof FunctionReturnStatementsNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			return $node->getFunction() === $body;
		}

		if ($node instanceof MethodReturnStatementsNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			return $node->getClassMethod() === $body;
		}

		if ($node instanceof ClosureReturnStatementsNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			return $node->getClosureExpr() === $body;
		}

		return $node instanceof PropertyHookReturnStatementsNode // @phpstan-ignore phpstanApi.instanceofAssumption
			&& $node->getPropertyHookNode() === $body;
	}

	private function call(Call $call, Scope $scope): CallScope
	{
		$node = $call->getNode();
		[$callee, $variants, $namedVariants] = $this->callee($node, $scope);
		if ($node->isFirstClassCallable()) {
			return new CallScope($variants !== [], Tier::CERTAIN, []);
		}

		$type = $scope->getType($node);
		$returns = $type instanceof NeverType && $type->isExplicit() ? Tier::NEVER : Tier::CERTAIN;
		if ($variants === []) {
			return new CallScope(false, $returns, []);
		}

		$args = $call->getArguments();
		$acceptor = count($variants) === 1
			? $variants[0]
			: ParametersAcceptorSelector::selectFromArgs($scope, $args, $variants, $namedVariants);
		$arguments = [];
		foreach ($args as $position => $arg) {
			$parameter = self::parameter($acceptor, $arg, $position);
			if ($parameter === null) {
				if (!$arg->unpack && $arg->name === null) {
					// An argument no parameter takes is passed by value.
					$arguments[$position] = new ArgumentScope(
						Tier::CERTAIN,
						Tier::NEVER,
						false,
						ArgumentScope::BY_VALUE,
					);
				}

				continue;
			}

			$reference = $parameter->passedByReference();
			if ($reference->no()) {
				$arguments[$position] = new ArgumentScope(Tier::CERTAIN, Tier::NEVER, false, ArgumentScope::BY_VALUE);

				continue;
			}

			$source = $this->outTypeSource($node, $callee, $parameter);
			$arguments[$position] = new ArgumentScope(
				$reference->createsNewVariable() ? Tier::NEVER : Tier::CERTAIN,
				$source !== null ? Tier::CERTAIN : Tier::POSSIBLE,
				$source !== null,
				$reference->createsNewVariable() ? ArgumentScope::CREATES_VARIABLE : ArgumentScope::READS_ARGUMENT,
				$source,
			);
		}

		return new CallScope(true, $returns, $arguments);
	}

	/**
	 * @return array{FunctionReflection|ExtendedMethodReflection|null, list<ParametersAcceptor>, list<ParametersAcceptor>|null}
	 */
	private function callee(Expr\CallLike $node, Scope $scope): array
	{
		$callee = null;
		if ($node instanceof FuncCall) {
			if (!$node->name instanceof Name) {
				$type = $scope->getType($node->name);

				return [null, $type->isCallable()->yes() ? $type->getCallableParametersAcceptors($scope) : [], null];
			}

			if ($this->reflectionProvider->hasFunction($node->name, $scope)) {
				$callee = $this->reflectionProvider->getFunction($node->name, $scope);
			}
		} elseif (
			(
				$node instanceof MethodCall
				|| $node instanceof NullsafeMethodCall
			)
			&& $node->name instanceof Identifier
		) {
			$callee = self::method($scope, $scope->getType($node->var), $node->name->toString());
		} elseif ($node instanceof StaticCall && $node->name instanceof Identifier) {
			$callee = self::method(
				$scope,
				$node->class instanceof Name ? $scope->resolveTypeByName($node->class) : $scope->getType($node->class),
				$node->name->toString(),
			);
		} elseif ($node instanceof New_ && $node->class instanceof Name) {
			$class = $scope->resolveName($node->class);
			if ($this->reflectionProvider->hasClass($class)) {
				$reflection = $this->reflectionProvider->getClass($class);
				if ($reflection->hasConstructor()) {
					$callee = $reflection->getConstructor();
				} else {
					return [null, [], null];
				}
			}
		}

		if ($callee === null) {
			return [null, [], null];
		}

		return [$callee, $callee->getVariants(), $callee->getNamedArgumentsVariants()];
	}

	private static function method(Scope $scope, Type $type, string $name): ?ExtendedMethodReflection
	{
		return $type->isObject()->yes() && $type->hasMethod($name)->yes()
			? $scope->getMethodReflection($type, $name)
			: null;
	}

	private static function parameter(ParametersAcceptor $acceptor, Arg $arg, int $position): ?ParameterReflection
	{
		if ($arg->unpack) {
			return null;
		}

		$parameters = $acceptor->getParameters();
		if ($arg->name !== null) {
			foreach ($parameters as $parameter) {
				if ($parameter->getName() === $arg->name->toString()) {
					return $parameter;
				}
			}
		} elseif (isset($parameters[$position])) {
			return $parameters[$position];
		}

		$last = end($parameters);

		return $last !== false && $last->isVariadic() ? $last : null;
	}

	// Where the callee's promise of the by-reference write comes from, in PHPStan's order: a parameter-out extension
	// claiming the parameter, then an out type (`@param-out`, a stub's, the signature map's); null without one.

	/**
	 * @param FunctionReflection|ExtendedMethodReflection|null $callee
	 */
	private function outTypeSource(Expr\CallLike $node, $callee, ParameterReflection $parameter): ?string
	{
		if ($this->extended($node, $callee, $parameter)) {
			return ArgumentScope::OUT_EXTENSION;
		}

		if (!$parameter instanceof ExtendedParameterReflection || $parameter->getOutType() === null) {
			return null;
		}

		$builtin = $callee instanceof FunctionReflection
			? $callee->isBuiltin()
			: $callee !== null && $callee->getDeclaringClass()->isBuiltin();

		return $builtin ? ArgumentScope::OUT_BUILTIN : ArgumentScope::OUT_PARAM_OUT;
	}

	/**
	 * @param FunctionReflection|ExtendedMethodReflection|null $callee
	 */
	private function extended(Expr\CallLike $node, $callee, ParameterReflection $parameter): bool
	{
		if ($node instanceof FuncCall && $callee instanceof FunctionReflection) {
			foreach ($this->extensions('phpstan.functionParameterOutTypeExtension') as $extension) {
				if (
					$extension instanceof FunctionParameterOutTypeExtension
					&& $extension->isFunctionSupported($callee, $parameter)
				) {
					return true;
				}
			}
		} elseif (
			($node instanceof MethodCall || $node instanceof NullsafeMethodCall)
			&& $callee instanceof ExtendedMethodReflection
		) {
			foreach ($this->extensions('phpstan.methodParameterOutTypeExtension') as $extension) {
				if (
					$extension instanceof MethodParameterOutTypeExtension
					&& $extension->isMethodSupported($callee, $parameter)
				) {
					return true;
				}
			}
		} elseif ($node instanceof StaticCall && $callee instanceof ExtendedMethodReflection) {
			foreach ($this->extensions('phpstan.staticMethodParameterOutTypeExtension') as $extension) {
				if (
					$extension instanceof StaticMethodParameterOutTypeExtension
					&& $extension->isStaticMethodSupported($callee, $parameter)
				) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @return array<mixed>
	 */
	private function extensions(string $tag): array
	{
		return $this->extensions[$tag] ??= $this->container->getServicesByTag($tag);
	}

}
