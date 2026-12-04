<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Function_;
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
use PHPStan\Type\StaticType;
use PHPStan\Type\ThisType;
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

	private bool $treatPhpDocTypesAsCertain;

	public function __construct(
		ReflectionProvider $reflectionProvider,
		Container $container,
		bool $treatPhpDocTypesAsCertain = false
	)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->container = $container;
		$this->treatPhpDocTypesAsCertain = $treatPhpDocTypesAsCertain;
	}

	public function feed(Node $node, Scope $scope, VariableEffects $facts): void
	{
		$scoped = $facts->scope();
		$scoped->followPhpDocTypes($this->treatPhpDocTypesAsCertain);
		if ($this->ends($node, $facts->getNode())) {
			$class = $scope->isInTrait() ? $scope->getClassReflection() : null;
			$scoped->complete($class !== null ? $class->getName() : '');

			return;
		}

		$written = WriteBackAdapter::variableOf($node);
		if ($written !== null) {
			$scoped->feedWriteBack($written);

			return;
		}

		if ($node instanceof Expr) {
			$condition = $facts->conditionOf($node);
			if ($condition !== null) {
				[$value, $native] = $this->decision($node, $condition[0], $condition[1], $scope);
				$scoped->feedCondition($node, $value, $native);
			}

			if ($scoped->knowsLoop($node)) {
				// A foreach's iterated expression: the loop runs when it is not empty.
				$scoped->feedLoop(
					$node,
					...self::decided(
						self::iterates($scope->getType($node)),
						self::iterates($scope->getNativeType($node)),
					),
				);
			}
		}

		// Where the loop starts (before a for's initialisation, so only a for without one): its first iteration.
		$condition = null;
		if ($node instanceof While_) {
			$condition = $node->cond;
		} elseif ($node instanceof For_ && $node->init === [] && $node->cond !== []) {
			$condition = $node->cond[count($node->cond) - 1];
		}

		if ($condition !== null && $scoped->knowsLoop($node)) {
			$scoped->feedLoop(
				$node,
				...self::decided(
					self::value($scope->getType($condition)),
					self::value($scope->getNativeType($condition)),
				),
			);
		}

		if (
			$node instanceof FunctionCallableNode // @phpstan-ignore phpstanApi.instanceofAssumption (a first-class callable)
			|| $node instanceof MethodCallableNode // @phpstan-ignore phpstanApi.instanceofAssumption
			|| $node instanceof StaticMethodCallableNode // @phpstan-ignore phpstanApi.instanceofAssumption
			|| $node instanceof InstantiationCallableNode // @phpstan-ignore phpstanApi.instanceofAssumption
		) {
			$node = $node->getOriginalNode();
		}

		$cloned = $node instanceof Clone_ ? $node->expr : null;
		if ($node instanceof FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'clone') {
			$cloned = $node->getArgs()[0]->value ?? null;
		}

		if ($cloned !== null && $node instanceof Expr && $facts->flow()->knows($node)) {
			$effect = self::cloneEffect($scope->getType($cloned));
			if ($effect !== null) {
				$scoped->feedClone($node, $effect);
			}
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
		}
	}

	// The walk of a file's top level ended: PHPStan hands no node after it (FileNode comes before the walk;
	// ExecutionEndNode and the return statements nodes end function-likes only), so the consumer says it, once the walk
	// of the statements returned (its own processFileNodes() pass, or PHPStan's analysis of the file: a rule on the
	// collected data). What counts: the facts of the top level built over exactly these statements (a `{main}`
	// function holding them); the closures and arrow functions it declares, walked with it, complete with it; the
	// functions, methods and classes it declares are bodies of their own. False when the facts are not of these
	// statements.

	/**
	 * @param array<Node\Stmt> $stmts
	 */
	public function completeFile(array $stmts, VariableEffects $facts): bool
	{
		$body = $facts->getNode();
		if (!$body instanceof Function_ || $body->stmts !== $stmts) {
			return false;
		}

		$facts->scope()->complete();
		foreach ($facts->closures() as $closure) {
			$closure->scope()->complete();
		}

		return true;
	}

	// The condition's value in the scope it is evaluated in, as PHPStan's constant-condition rules read it: by the
	// PHPDoc-aware type and by the native type; a value only the PHPDoc types decide is fed as not native.

	/**
	 * @return array{bool|null, bool}
	 */
	private function decision(Expr $condition, string $how, ?Node $subject, Scope $scope): array
	{
		if ($how === VariableEffectsBuilder::CONDITION_COALESCE) {
			$set = self::isPlace($condition) ? new Isset_([$condition]) : null;

			return self::decided(
				$set !== null ? self::value($scope->getType($set)) : self::notNull($scope->getType($condition)),
				$set !== null ? self::value($scope->getNativeType($set)) : self::notNull(
					$scope->getNativeType($condition),
				),
			);
		}

		if ($subject instanceof Expr && $how === VariableEffectsBuilder::CONDITION_MATCH) {
			$condition = new Identical($subject, $condition);
		} elseif ($subject instanceof Expr && $how === VariableEffectsBuilder::CONDITION_SWITCH) {
			$condition = new Equal($subject, $condition);
		}

		return self::decided(
			self::value($scope->getType($condition)),
			self::value($scope->getNativeType($condition)),
		);
	}

	/**
	 * @return array{bool|null, bool}
	 */
	private static function decided(?bool $phpDoc, ?bool $native): array
	{
		return $native !== null ? [$native, true] : [$phpDoc, false];
	}

	private static function value(Type $type): ?bool
	{
		$value = $type->toBoolean();
		$true = $value->isTrue()->yes();
		$false = $value->isFalse()->yes();

		return $true === $false ? null : $true;
	}

	private static function notNull(Type $type): ?bool
	{
		$null = $type->isNull();

		return $null->maybe() ? null : $null->no();
	}

	private static function iterates(Type $type): ?bool
	{
		$iterates = $type->isIterableAtLeastOnce();

		return $iterates->maybe() ? null : $iterates->yes();
	}

	private static function isPlace(Expr $expr): bool
	{
		return $expr instanceof Variable
			|| $expr instanceof ArrayDimFetch
			|| $expr instanceof PropertyFetch
			|| $expr instanceof NullsafePropertyFetch
			|| $expr instanceof StaticPropertyFetch;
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
			return VariableEffects::sameBody($node->getClassMethod(), $body);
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

		return new CallScope(true, $returns, $arguments, false, self::effect($node, $callee, $acceptor));
	}

	// What PHPStan knows a call does to objects: a callee without side effects (pure, `@phpstan-pure`) modifies nothing;
	// a method of an immutable class (`@immutable`, `@readonly`, a readonly class) never modifies its receiver; a
	// method returning `$this` returns its receiver; a pure or immutable one returning `static` or its own class may
	// return a copy or the receiver (decided only by its body or a model). unserialize() returns new objects. Null when
	// nothing is known (the core's default: anything).

	/**
	 * @param FunctionReflection|ExtendedMethodReflection|null $callee
	 */
	private static function effect(Expr\CallLike $node, $callee, ParametersAcceptor $acceptor): ?CallEffect
	{
		if ($callee === null) {
			return null;
		}

		$pure = $callee->hasSideEffects()->no();
		$effect = $pure ? CallEffect::pure()->because('pure') : null;
		if ($callee instanceof FunctionReflection) {
			return $callee->getName() === 'unserialize'
				? CallEffect::unknown()->returning(CallEffect::RETURNS_FRESH)->because('unserialize')
				: $effect;
		}

		if ($node instanceof New_) {
			return $effect;
		}

		$class = $callee->getDeclaringClass();
		$immutable = $class->isImmutable() || $class->isReadOnly();
		if ($immutable) {
			$effect = ($effect ?? CallEffect::unknown())->withReceiver(Tier::NEVER)->because('immutable');
		}

		// The declaration's return type: the call's own has `$this` and `static` resolved to the receiver's class.
		$declared = $class->hasNativeMethod($callee->getName())
			? $class->getNativeMethod($callee->getName())->getVariants()
			: [];
		$returned = count($declared) === 1 ? $declared[0]->getReturnType() : $acceptor->getReturnType();
		if ($returned instanceof ThisType) {
			return ($effect ?? CallEffect::unknown())->returning(CallEffect::RETURNS_RECEIVER);
		}

		$own = $returned->getObjectClassNames() === [$class->getName()];
		if (
			($pure || $immutable)
			&& ($returned instanceof StaticType || $own)
		) {
			return $effect->returning(CallEffect::RETURNS_COPY_OR_RECEIVER);
		}

		return $effect;
	}

	// A clone of objects whose classes have no `__clone()` copies their fields as they are.
	private static function cloneEffect(Type $type): ?CallEffect
	{
		if (!$type->isObject()->yes()) {
			return null;
		}

		$classes = $type->getObjectClassReflections();
		if ($classes === []) {
			return null;
		}

		foreach ($classes as $class) {
			if ($class->hasNativeMethod('__clone')) {
				return null;
			}
		}

		return CallEffect::cloned([]);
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
