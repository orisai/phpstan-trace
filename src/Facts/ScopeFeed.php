<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use OriPhpstan\Trace\Hierarchy\Finality;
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
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\SideEffects;
use PHPStan\Type\FunctionParameterOutTypeExtension;
use PHPStan\Type\MethodParameterOutTypeExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\StaticMethodParameterOutTypeExtension;
use PHPStan\Type\StaticType;
use PHPStan\Type\ThisType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function count;
use function end;

/**
 * Feeds a body's scope tier from a PHPStan walk the consumer already runs: called with each node and its scope (a rule,
 * a collector or a node callback; PHPStan's first-class callable nodes stand for their calls), it answers the body's calls (callee resolved, a `never` call, each argument's read
 * and write by the parameter it binds: by value, by reference, promised by an out type, `@param-out`, a parameter-out
 * extension) and its conditions PHPStan decides. Nodes not of the body (a declared function-like's) are skipped. Only
 * PHPStan's public API: the scope's types and method reflections, the reflection provider, the parameter acceptor
 * selection, the parameter-out extensions by their tags.
 */
final class ScopeFeed
{

	/**
	 * The listed side effects touching no object a body holds: output and other I/O, reads of global state, time and
	 * randomness, sleeping, warnings, and the named parts of global state that hold no objects. PHPStan's own reading
	 * (a warning may reach an error handler, I/O a stream wrapper, output an output buffer's callback, as for its pure
	 * functions).
	 */
	private const OBJECTLESS_EFFECTS = [
		SideEffects::IO,
		SideEffects::NONDETERMINISTIC,
		SideEffects::READS_GLOBAL,
		SideEffects::SLEEP,
		SideEffects::WARNS,
		SideEffects::WRITES_GLOBAL_ERROR,
		SideEffects::WRITES_GLOBAL_STAT_CACHE,
		SideEffects::WRITES_GLOBAL_MBSTRING,
		SideEffects::WRITES_GLOBAL_RANDOM,
	];

	private const LISTED = 'sideEffects';

	/** Listed side effects of a callee bound only because the closed project declares no override (Hierarchy\Finality). */
	private const LISTED_CLOSED = 'sideEffectsClosedProject';

	private ReflectionProvider $reflectionProvider;

	private PhpstanCatchResolver $catches;

	private Container $container;

	/** @var array<string, array<mixed>> */
	private array $extensions = [];

	private bool $treatPhpDocTypesAsCertain;

	private ?Finality $finality;

	/**
	 * Without $finality, and in an open project (where no evidence proves the absence of an override), only the language
	 * binds a callee (the `final` keyword).
	 */
	public function __construct(
		ReflectionProvider $reflectionProvider,
		Container $container,
		bool $treatPhpDocTypesAsCertain = false,
		?Finality $finality = null
	)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->finality = $finality;
		$this->container = $container;
		$this->treatPhpDocTypesAsCertain = $treatPhpDocTypesAsCertain;
		$this->catches = new PhpstanCatchResolver($reflectionProvider);
	}

	/**
	 * $into: the scope tier fed instead of the facts' own (a ScopePass staging a walk it may not keep). A trait method's
	 * walk in a class using it feeds the tier of that class too (ScopeFacts::inContext()).
	 */
	public function feed(Node $node, Scope $scope, VariableEffects $facts, ?ScopeFacts $into = null): void
	{
		$class = $scope->isInTrait() ? $scope->getClassReflection() : null;
		$this->feedInto($into ?? $facts->scope(), $node, $scope, $facts);
		if ($into === null && $class !== null) {
			$this->feedInto($facts->scope()->ofContext($class->getName()), $node, $scope, $facts);
		}
	}

	private function feedInto(ScopeFacts $scoped, Node $node, Scope $scope, VariableEffects $facts): void
	{
		$scoped->followPhpDocTypes($this->treatPhpDocTypesAsCertain);
		$scoped->resolveCatchesWith($this->catches);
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

	/**
	 * The walk of a file's top level ended: PHPStan hands no node after it (FileNode comes before the walk;
	 * ExecutionEndNode and the return statements nodes end function-likes only), so the consumer says it, once the walk
	 * of the statements returned (its own processFileNodes() pass, or PHPStan's analysis of the file: a rule on the
	 * collected data). What counts: the facts of the top level built over exactly these statements (a `{main}`
	 * function holding them); the closures and arrow functions it declares, walked with it, complete with it; the
	 * functions, methods and classes it declares are bodies of their own. False when the facts are not of these
	 * statements.
	 *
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

	/**
	 * The condition's value in the scope it is evaluated in, as PHPStan's constant-condition rules read it: by the
	 * PHPDoc-aware type and by the native type; a value only the PHPDoc types decide is fed as not native.
	 *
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

		return new CallScope(
			true,
			$returns,
			$arguments,
			false,
			$this->effect($node, $callee, $acceptor, $args, $scope),
		);
	}

	/**
	 * What PHPStan knows a call does to objects: a callee without side effects (pure, `@phpstan-pure`) modifies nothing;
	 * a callee the call binds (listedEffect()) does only what its listed side effects say; a method of an immutable
	 * class (`@immutable`, `@readonly`, a readonly class) never modifies its receiver; a method returning `$this`
	 * returns its receiver; one never modifying its receiver and returning `static` or its own class may return a copy
	 * or the receiver (decided only by its body or a model). unserialize() returns new objects. Null when nothing is
	 * known (the core's default: anything).
	 *
	 * @param FunctionReflection|ExtendedMethodReflection|null $callee
	 * @param list<Arg> $args
	 */
	private function effect(
		Expr\CallLike $node,
		$callee,
		ParametersAcceptor $acceptor,
		array $args,
		Scope $scope
	): ?CallEffect
	{
		if ($callee === null) {
			return null;
		}

		$effect = $callee->hasSideEffects()->no()
			? CallEffect::pure()->because('pure')
			: $this->listedEffect($node, $callee, $acceptor, $args, $scope);
		if ($callee instanceof FunctionReflection) {
			return $callee->getName() === 'unserialize'
				? CallEffect::unknown()->returning(CallEffect::RETURNS_FRESH)->because('unserialize')
				: $effect;
		}

		if ($node instanceof New_) {
			return $effect;
		}

		$class = $callee->getDeclaringClass();
		if ($class->isImmutable() || $class->isReadOnly()) {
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

		if (
			$effect !== null
			&& $effect->getReceiver() === Tier::NEVER
			&& ($returned instanceof StaticType || $returned->getObjectClassNames() === [$class->getName()])
		) {
			return $effect->returning(CallEffect::RETURNS_COPY_OR_RECEIVER);
		}

		return $effect;
	}

	/**
	 * The side effects PHPStan lists of a callee the call binds, no subclass replacing it: a function, the constructor of
	 * a named class, a static call of a named class, a private or final method, a method of final classes. The effects
	 * of a callable the callee is handed are not its own (a called parameter, a parameter declared callable): null. Only
	 * effects touching no object the body holds (OBJECTLESS_EFFECTS): nothing modified, no unknown code run. Otherwise
	 * the receiver is never modified without `writes-this`, an argument never without a write of its parameter; unknown
	 * code still runs. Null when PHPStan's answer leaves every effect open.
	 *
	 * @param FunctionReflection|ExtendedMethodReflection $callee
	 * @param list<Arg> $args
	 */
	private function listedEffect(
		Expr\CallLike $node,
		$callee,
		ParametersAcceptor $acceptor,
		array $args,
		Scope $scope
	): ?CallEffect
	{
		$bound = $this->boundByCall($node, $callee, $scope);
		if ($bound === null) {
			return null;
		}

		$reason = $bound ? self::LISTED : self::LISTED_CLOSED;

		$sideEffects = $callee->getSideEffects();
		if ($sideEffects->getCalledParameters() !== []) {
			return null;
		}

		foreach ($acceptor->getParameters() as $parameter) {
			if (TypeCombinator::removeNull($parameter->getType())->isCallable()->yes()) {
				return null;
			}
		}

		if ($sideEffects->hasOnly(self::OBJECTLESS_EFFECTS)->yes()) {
			return CallEffect::pure()->because($reason);
		}

		$effect = null;
		if (!$callee instanceof FunctionReflection && $sideEffects->has(SideEffects::WRITES_THIS)->no()) {
			$effect = CallEffect::unknown()->withReceiver(Tier::NEVER);
		}

		foreach ($args as $position => $arg) {
			$parameter = self::parameter($acceptor, $arg, $position);
			if ($parameter !== null && $sideEffects->writesParameter($parameter->getName())->no()) {
				$effect = ($effect ?? CallEffect::unknown())->withArgument($position, Tier::NEVER);
			}
		}

		return $effect !== null ? $effect->because($reason) : null;
	}

	/**
	 * Whether no other code can replace the callee: true when the language binds it, false when only the closed project's
	 * class hierarchy does (Hierarchy\Finality), null when it may be replaced.
	 *
	 * @param FunctionReflection|ExtendedMethodReflection $callee
	 */
	private function boundByCall(Expr\CallLike $node, $callee, Scope $scope): ?bool
	{
		if ($callee instanceof FunctionReflection) {
			return true;
		}

		if ($node instanceof New_) {
			if (!$node->class instanceof Name || $node->class->toLowerString() !== 'static') {
				return true;
			}

			return $this->closedFinal($scope->isInClass() ? [$scope->getClassReflection()] : [], '__construct', $scope);
		}

		if ($node instanceof StaticCall && $node->class instanceof Name) {
			if ($node->class->toLowerString() !== 'static') {
				return true;
			}

			return $this->closedFinal(
				$scope->isInClass() ? [$scope->getClassReflection()] : [],
				$callee->getName(),
				$scope,
			);
		}

		if ($callee->isPrivate() || $callee->isFinalByKeyword()->yes()) {
			return true;
		}

		if (!$node instanceof MethodCall && !$node instanceof NullsafeMethodCall && !$node instanceof StaticCall) {
			return null;
		}

		$receiver = $node instanceof StaticCall ? $node->class : $node->var;

		return $this->closedFinal($scope->getType($receiver)->getObjectClassReflections(), $callee->getName(), $scope);
	}

	/**
	 * @param list<ClassReflection> $classes
	 */
	private function closedFinal(array $classes, string $method, Scope $scope): ?bool
	{
		if ($classes === []) {
			return null;
		}

		$bound = true;
		foreach ($classes as $class) {
			if ($class->isFinalByKeyword() || $class->isEnum() || $class->isAnonymous()) {
				continue;
			}

			if (
				$this->finality === null
				|| !$this->finality->isClosedProject()
				|| !$this->finality->ofMethod(
					$class,
					$method,
					$scope->getFile(),
					$scope,
				)->isFinal()
			) {
				return null;
			}

			$bound = false;
		}

		return $bound;
	}

	/** A clone of objects whose classes have no `__clone()` copies their fields as they are. */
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

	/**
	 * Where the callee's promise of the by-reference write comes from, in PHPStan's order: a parameter-out extension
	 * claiming the parameter, then an out type (`@param-out`, a stub's, the signature map's); null without one.
	 *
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
