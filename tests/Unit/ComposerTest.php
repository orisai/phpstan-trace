<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\Flow;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\OpaqueCall;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TraceHooks;
use OriPhpstan\Trace\Compose\TraceRecorder;
use OriPhpstan\Trace\Compose\ValueId;
use OriPhpstan\Trace\Compose\Values;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Includes\IncludeAnswer;
use OriPhpstan\Trace\Includes\IncludeResolver;
use OriPhpstan\Trace\Includes\IncludeResolvers;
use OriPhpstan\Trace\Includes\IncludeSite;
use OriPhpstan\Trace\Ir\Node;
use OriPhpstan\Trace\Model\BodyModelRegistry;
use OriPhpstan\Trace\Model\FileBodyModels;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeFinder;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Testing\PHPStanTestCase;
use ReflectionMethod;
use stdClass;
use Tests\OriPhpstan\Trace\Unit\Fixtures\ComposerBase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\ComposerChild;
use Tests\OriPhpstan\Trace\Unit\Fixtures\ComposerModelled;
use Tests\OriPhpstan\Trace\Unit\Fixtures\ComposerProduct;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Outside\ComposerOutside;
use function array_keys;
use function array_values;
use function assert;
use function basename;
use function explode;
use function file_get_contents;
use function implode;
use function in_array;
use function is_string;
use function realpath;
use function sort;
use function strlen;
use function strncmp;
use function strrpos;
use function strtolower;
use function substr;

final class ComposerTest extends PHPStanTestCase
{

	public function testBranchesJoinAndDecidedConditionsPrune(): void
	{
		self::assertSame(['after' => 'always', 'inElseif' => 'maybe', 'inIf' => 'maybe'], $this->marks('branches'));
	}

	public function testOperandsThatMayNotRunMakeTheirCallsMaybe(): void
	{
		self::assertSame(['helped' => 'maybe', 'otherHelped' => 'maybe'], $this->marks('operands'));
	}

	public function testReturnsRunOnInTheCallerAndThrowsLeave(): void
	{
		self::assertSame(['afterReturn' => 'maybe', 'afterThrow' => 'maybe'], $this->marks('exits'));
		self::assertSame(['afterReturn' => 'always'], $this->marks('exits', Flow::THROW));
	}

	public function testAnEnteredCallTheHooksTerminateLeavesByThrowing(): void
	{
		self::assertSame(['afterDeny' => 'always'], $this->marks('denials'));
		self::assertSame(['denied' => 'always'], $this->marks('denials', Flow::THROW));
	}

	public function testLoopsMayNotRunAndDoRunsOnce(): void
	{
		self::assertSame(['inDo' => 'always', 'inLoop' => 'maybe'], $this->marks('loops'));
	}

	public function testTryCatchAndFinally(): void
	{
		self::assertSame(['inCatch' => 'maybe', 'inFinally' => 'always', 'inTry' => 'maybe'], $this->marks('tries'));
	}

	public function testSwitchFallsThroughUntilABreak(): void
	{
		self::assertSame(['one' => 'maybe', 'other' => 'maybe', 'two' => 'maybe'], $this->marks('switches'));
	}

	/**
	 * A local holds what it was last assigned, an alias and a returned value the same object, and a value a loop's run
	 * leaves for the next one is held there.
	 */
	public function testLocalsHoldTheObjectsAssignedToThem(): void
	{
		self::assertSame(
			[
				'alias:made' => 'always',
				'carried:made' => 'maybe',
				'replaced:' => 'always',
				'returned:made' => 'always',
			],
			$this->marks('values'),
		);
	}

	/** A `new` reached through different calls of its body is another object for each, and a recursion names finitely many. */
	public function testAnObjectIsCreatedPerCallSiteOfItsBody(): void
	{
		self::assertSame(
			[
				'nested:new:ComposerProduct,new:ComposerProduct' => 'always',
				'oneCall:new:ComposerProduct' => 'always',
				'productConstructed' => 'always',
				'recursive:@unknown,new:ComposerProduct' => 'always',
				'twoCalls:new:ComposerProduct,new:ComposerProduct' => 'always',
			],
			$this->marks('callSiteAllocations'),
		);
	}

	/** Each call of a fluent chain is a call site of its own, though every call of the chain starts where the chain does. */
	public function testEachCallOfAChainCreatesItsOwnObject(): void
	{
		self::assertSame(
			[
				'chain:new:ComposerProduct,new:ComposerProduct,new:ComposerProduct' => 'always',
				'productConstructed' => 'always',
			],
			$this->marks('chainAllocations'),
		);
	}

	/** A local or a return that may be an object the trace does not know keeps it through a join with a known one. */

	/**
	 * A catch, an include, `eval()`, `extract()`, a variable variable or an unread by-reference parameter may rewrite
	 * a local; a closure's own local, a store into a property or another reference does not.
	 */
	public function testALocalMayHoldAnythingWhereCodeItDoesNotNameRewritesIt(): void
	{
		self::assertSame(
			[
				'arrowLocal:new:ComposerProduct' => 'always',
				'caught:@unknown,new:ComposerProduct' => 'always',
				'closureLocal:new:ComposerProduct' => 'always',
				'counted:new:ComposerProduct' => 'always',
				'evaluated:@unknown,new:ComposerProduct' => 'always',
				'extracted:@unknown,new:ComposerProduct' => 'always',
				'included:@unknown,new:ComposerProduct' => 'always',
				'keptOut:new:ComposerProduct' => 'always',
				'looped:@unknown,new:ComposerProduct' => 'always',
				'modified:new:ComposerProduct' => 'always',
				'named:new:ComposerProduct' => 'always',
				'passed:made' => 'always',
				'passedOut:@unknown,new:ComposerProduct' => 'always',
				'productConstructed' => 'always',
				'referenced:made' => 'always',
				'typed:@unknown,new:ComposerProduct' => 'always',
				'variableVariable:@unknown,new:ComposerProduct' => 'always',
				'viaClosure:@unknown,new:ComposerProduct' => 'always',
			],
			$this->marks('rewrittenLocals'),
		);
	}

	/** A callee the trace does not know leaves the local as it is, one it knows rewrites what it takes by reference. */
	public function testACalleeTheTraceDoesNotKnowLeavesTheLocalAsItIs(): void
	{
		self::assertSame(
			[
				'anonymous:new:ComposerProduct' => 'always',
				'anonymousReference:@unknown,new:ComposerProduct' => 'always',
				'counted:new:ComposerProduct' => 'always',
				'dynamic:new:ComposerProduct' => 'always',
				'dynamicClass:new:ComposerProduct' => 'always',
				'dynamicMethod:new:ComposerProduct' => 'always',
				'held:new:ComposerProduct' => 'always',
				'heldReference:@unknown,new:ComposerProduct' => 'always',
				'missing:new:ComposerProduct' => 'always',
				'named:new:ComposerProduct' => 'always',
				'offset:new:ComposerProduct' => 'always',
				'other:new:ComposerProduct' => 'always',
				'productConstructed' => 'always',
				'receiver:new:ComposerProduct' => 'always',
			],
			$this->marks('passedToUnknownCallees'),
		);
	}

	public function testAnObjectTheTraceDoesNotKnowSurvivesAJoin(): void
	{
		self::assertSame(
			[
				'afterLoop:@unknown,new:ComposerProduct' => 'always',
				'inLoop:@unknown' => 'maybe',
				'joined:@unknown,new:ComposerProduct' => 'always',
				'productConstructed' => 'always',
				'returned:@unknown,new:ComposerProduct' => 'always',
				'scalar:' => 'always',
			],
			$this->marks('unknownObjects'),
		);
	}

	/**
	 * A parameter of the entered body that may hold an object, an argument and an arm of a ternary, a coalesce or a match
	 * the trace knows no object of may be any object.
	 */
	public function testAValueWithoutIdentityMayBeAnyObject(): void
	{
		self::assertSame(
			[
				'assigned:@unknown,new:ComposerProduct' => 'always',
				'coalesced:@unknown,new:ComposerProduct' => 'always',
				'count:' => 'always',
				'either:' => 'always',
				'given:@unknown' => 'always',
				'matched:@unknown,new:ComposerProduct' => 'always',
				'maybe:@unknown' => 'always',
				'objectOr:@unknown' => 'always',
				'productConstructed' => 'always',
				'rest:' => 'always',
				'scalars:new:ComposerProduct' => 'always',
				'short:@unknown,new:ComposerProduct' => 'always',
				'taken:@unknown' => 'always',
				'ternary:@unknown,new:ComposerProduct' => 'always',
				'untyped:@unknown' => 'always',
			],
			$this->marks('unidentifiedValues'),
		);
	}

	public function testRecursionStopsAndCallsBindForTheTracedClass(): void
	{
		self::assertSame(
			['baseLexical' => 'always', 'childHook' => 'always', 'recursed' => 'always'],
			$this->marks('recursion'),
		);
	}

	public function testEachOfTwoBodiesOfOneLineRunsAsItsOwn(): void
	{
		require_once __DIR__ . '/Fixtures/ComposerOneLine.php';

		self::assertSame(
			['first' => 'always', 'firstFunction' => 'always', 'second' => 'always', 'secondFunction' => 'always'],
			$this->marks('oneLine'),
		);
	}

	public function testAFunctionIsEnteredOnceOnItsStackAndRefusedWhereItsBodyCannotRun(): void
	{
		require_once __DIR__ . '/Fixtures/ComposerFunctions.php';
		require_once __DIR__ . '/Fixtures/Outside/ComposerOutsideFunctions.php';
		$recorder = new class implements TraceRecorder {

			/** @var list<string> */
			public array $events = [];

			public function entered(Frame $frame, ?string $model): void
			{
				$this->events[] = 'entered ' . $frame->label();
			}

			public function recursionCut(string $callee, ?CallLike $call): void
			{
				$this->events[] = 'cut ' . $callee;
			}

			public function block(Node $node, ?int $arm, bool $entering, Frame $frame, PathState $state): PathState
			{
				return $state;
			}

		};

		self::assertSame(
			[
				'opaque:deferred:Tests\\OriPhpstan\\Trace\\Unit\\Fixtures\\composerGenerator()' => 'always',
				'opaque:limit:Tests\\OriPhpstan\\Trace\\Unit\\Fixtures\\Outside\\composerOutside9()' => 'always',
				'opaque:unreadable:Tests\\OriPhpstan\\Trace\\Unit\\Fixtures\\composerJumps()' => 'always',
				'recursiveFunction' => 'always',
			],
			$this->marks('functions', Flow::NEXT, null, $recorder),
		);
		$fixtures = 'Tests\\OriPhpstan\\Trace\\Unit\\Fixtures\\';
		$outside = [];
		for ($depth = 1; $depth <= 8; $depth++) {
			$outside[] = 'entered ' . $fixtures . 'Outside\\composerOutside' . $depth . '()';
		}

		self::assertSame(
			[
				'entered ' . ComposerBase::class . '::functions()',
				'entered ' . $fixtures . 'composerRecursive()',
				'cut ' . $fixtures . 'composerRecursive()',
				'entered ' . $fixtures . 'composerNever()',
				'entered ' . $fixtures . 'composerDeep()',
				...$outside,
			],
			$recorder->events,
		);
	}

	public function testAModelFileReplacesTheBodyOfTheMethodItModels(): void
	{
		self::assertSame(
			['model' => 'always'],
			$this->marks('modelledByFile', Flow::NEXT, new BodyModelRegistry([
				new FileBodyModels([ComposerModelled::class => __DIR__ . '/Fixtures/ComposerModelledModels.php']),
			])),
		);
	}

	public function testCallsWhoseBodyIsNotReadReachTheOpaqueHookAndModelsTakePrecedence(): void
	{
		self::assertSame(
			[
				'byReferenceEntered' => 'always',
				'followed' => 'always',
				'inCallback' => 'maybe',
				'opaque:limit:' . ComposerOutside::class . '::chain9()' => 'always',
				'opaque:unbound:?' => 'always',
				'opaque:unreadable:Closure::fromCallable()' => 'always',
				'opaque:unresolved:?' => 'always',
			],
			$this->marks('opaque'),
		);
	}

	public function testAnArgumentPastTheParametersIsUnboundOnlyWhereTheBodyMayReadIt(): void
	{
		self::assertSame(['declaresNone' => 'always'], $this->marks('pastTheParametersIgnored'));
		self::assertSame(['handler' => 'always'], $this->marks('pastTheParametersOfAClosure'));
		self::assertSame(
			['opaque:unbound:?' => 'always', 'readsWhatItIsPassed:' => 'always'],
			$this->marks('pastTheParametersRead'),
		);
		self::assertSame(
			['opaque:unbound:?' => 'always', 'readsOneOfWhatItIsPassed:' => 'always'],
			$this->marks('pastTheParametersReadOneByOne'),
		);
	}

	public function testAFieldOfAnObjectTheHooksSaySoOfIsKept(): void
	{
		self::assertSame(['field:made' => 'always'], $this->marks('fields'));
	}

	public function testACallAModelMakesIsHandedItsArgumentsAndItsResultIsTheModelledCallsValue(): void
	{
		self::assertSame(['calledBack:made' => 'always', 'given:made' => 'always'], $this->marks('calledBack'));
	}

	public function testAMethodWithoutABodyIsOfferedToTheModel(): void
	{
		self::assertSame(['bodiless:made' => 'always', 'given:made' => 'always'], $this->marks('bodiless'));
	}

	public function testAModelMayConstructAnObjectThatBecomesTheCallsValue(): void
	{
		self::assertSame(
			['constructed:new:ComposerProduct' => 'always', 'productConstructed' => 'always'],
			$this->marks('constructed'),
		);
	}

	public function testACallOfAMethodTheClassDoesNotDeclareIsOfferedToTheHooks(): void
	{
		self::assertSame(['undeclared:made' => 'always'], $this->marks('undeclared'));
	}

	public function testACallableParameterTheBodyNeverWritesRunsCertainlyWhereItIsInvoked(): void
	{
		self::assertSame(['ranMaybe' => 'maybe', 'ranNow' => 'always'], $this->marks('invokedParameter'));
	}

	public function testAForeachOverKnownItemsRunsOncePerItem(): void
	{
		self::assertSame(
			['bound:0' => 'always', 'bound:1' => 'always', 'bound:a' => 'always', 'bound:b' => 'always'],
			$this->marks('unrolledKnown'),
		);
		self::assertSame(
			['bound:a' => 'always', 'bound:b' => 'always', 'bound:c' => 'maybe'],
			$this->marks('unrolledVariants'),
		);
		self::assertSame(
			[
				'bound:1' => 'always',
				'bound:2' => 'always',
				'bound:fifth' => 'always',
				'bound:fourth' => 'always',
				'bound:second' => 'always',
				'bound:three' => 'always',
				'bound:two' => 'always',
				'bound:x' => 'always',
			],
			$this->marks('unrolledDuplicated'),
		);
		self::assertSame(
			[
				'bound:a' => 'always',
				'bound:b' => 'always',
				'bound:c' => 'always',
				'bound:e' => 'always',
				'bound:p' => 'always',
				'ran' => 'always',
			],
			$this->marks('unrolledDestructured'),
		);
		self::assertSame([], $this->marks('unrolledNot'));
		self::assertSame(
			[
				'bound:0' => 'always',
				'bound:1' => 'always',
				'bound:a' => 'always',
				'bound:b' => 'always',
				'bound:c' => 'always',
				'bound:d' => 'always',
			],
			$this->marks('unrolledCalls'),
			'an argument a callee may take by reference, by its declaration, may rewrite the loop variable',
		);
		self::assertSame(['bound:a' => 'always', 'bound:b' => 'always'], $this->marks('unrolledUnpacked'));
	}

	public function testAnIncludeLeavesOpenTheLocalsItsFilesMayWrite(): void
	{
		$includes = new IncludeResolvers([
			new class implements IncludeResolver {

				public function resolve(IncludeSite $site): IncludeAnswer
				{
					$source = (string) file_get_contents($site->getFile());
					$target = __DIR__ . '/Fixtures/Included/'
						. basename(explode("'", substr($source, $site->getPosition()), 3)[1]);

					return IncludeAnswer::of([$target], ['kept', 'replaced', 'copy', 'nested']);
				}

				public function fingerprint(): string
				{
					return 'files';
				}

			},
		]);

		self::assertSame(
			[
				'afterDeclares:new:ComposerProduct' => 'always',
				'afterNested:@unknown,new:ComposerProduct' => 'always',
				'afterReads:new:ComposerProduct' => 'always',
				'afterWrites:@unknown,new:ComposerProduct' => 'always',
				'productConstructed' => 'always',
				'untouched:new:ComposerProduct' => 'always',
			],
			$this->marks('resolvedIncludes', Flow::NEXT, null, null, $includes),
		);
	}

	public function testAClosureTheDriverRunsHasItsParametersBoundByPosition(): void
	{
		self::assertSame(['first:@unknown' => 'always', 'second:bound' => 'always'], $this->marks('boundClosure'));
	}

	/**
	 * @return array<string, 'always'|'maybe'>
	 */
	private function marks(
		string $method,
		string $bucket = Flow::NEXT,
		?BodyModelRegistry $models = null,
		?TraceRecorder $recorder = null,
		?IncludeResolvers $includes = null
	): array
	{
		$reflectionProvider = self::createReflectionProvider();
		$root = realpath(__DIR__ . '/Fixtures');
		self::assertNotFalse($root);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$composer = new Composer(
			$reflectionProvider,
			new MethodSummaries($parser, null, [], $models, $includes),
			new CallResolver(),
			new VendorBoundary(
				static fn (string $file): bool => strncmp($file, $root, strlen($root)) === 0
					&& strncmp($file, $root . '/Outside', strlen($root . '/Outside')) !== 0,
			),
			new class implements TraceHooks {

				public function leaf(Stmt $stmt, Frame $frame, PathState $state): PathState
				{
					$bound = $stmt instanceof Expression
						&& $stmt->expr instanceof FuncCall
						&& $stmt->expr->name instanceof Name
						&& $stmt->expr->name->toString() === 'mark'
						&& ($stmt->expr->args[0] ?? null) instanceof Arg
						&& $stmt->expr->args[0]->value instanceof Concat
						&& $stmt->expr->args[0]->value->left instanceof Variable
						&& is_string($stmt->expr->args[0]->value->left->name)
						? $frame->boundLocal($stmt->expr->args[0]->value->left->name)
						: null;
					if ($bound instanceof String_ || $bound instanceof Int_) {
						$domain = $state->getDomain();
						assert($domain instanceof MarkState);

						return $state->withDomain($domain->with('bound:' . $bound->value));
					}

					if (
						$stmt instanceof Expression
						&& $stmt->expr instanceof FuncCall
						&& $stmt->expr->name instanceof Name
						&& $stmt->expr->name->toString() === 'mark'
						&& ($stmt->expr->args[0] ?? null) instanceof Arg
						&& $stmt->expr->args[0]->value instanceof String_
					) {
						$domain = $state->getDomain();
						assert($domain instanceof MarkState);
						$mark = $stmt->expr->args[0]->value->value;
						$held = $stmt->expr->args[1] ?? null;
						if ($held instanceof Arg) {
							$ids = [];
							foreach (array_keys(Values::of($held->value, $frame, $state, $this)) as $id) {
								$ids[] = ValueId::isAllocation($id)
									? 'new:' . substr(
										ValueId::allocatedClass($id),
										(int) strrpos(ValueId::allocatedClass($id), '\\') + 1,
									)
									: $id;
							}

							sort($ids);
							$mark .= ':' . implode(',', $ids);
						}

						return $state->withDomain($domain->with($mark));
					}

					return $state;
				}

				public function skipsCall(ReflectionMethod $target, Frame $frame): bool
				{
					return false;
				}

				public function models(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
				{
					return in_array($target->getName(), ['modelled', 'constructed'], true);
				}

				public function value(Expr $expr, Frame $frame, PathState $state, ?string $assignedTo): array
				{
					return $expr instanceof New_
						&& !($expr->class instanceof Name && $expr->class->toString() === ComposerProduct::class)
						? ['made' => true]
						: [];
				}

				public function iterated(Expr $expr, Frame $frame, PathState $state): array
				{
					return [];
				}

				public function iteratedItems(Expr $expr, Frame $frame): ?array
				{
					if ($expr instanceof Array_ && $expr->items !== [] && $expr->items[0]->unpack) {
						$expr = $expr->items[0]->value;
					}

					$constant = $expr instanceof ClassConstFetch && $expr->name instanceof Identifier
						? $expr->name->toString()
						: null;
					$list = static function (string ...$values): array {
						$items = [];
						foreach (array_values($values) as $key => $value) {
							$items[] = [new Int_($key), new String_($value)];
						}

						return $items;
					};

					if ($constant === 'KNOWN') {
						return [$list('a', 'b')];
					}

					if ($constant === 'VARIANTS') {
						return [$list('a', 'b'), $list('b', 'a', 'c')];
					}

					if ($constant === 'DUPLICATED') {
						return [[
							[new String_('x'), new String_('one')],
							[new String_('2'), new String_('two')],
							[new String_('x'), new String_('three')],
						]];
					}

					if ($constant === 'PAIRS') {
						return [[
							[new Int_(0), new Array_([new ArrayItem(new String_('p'), new String_('k'))])],
							[new Int_(1), new String_('notAnArray')],
						]];
					}

					return null;
				}

				public function handsOver(CallLike $call, Frame $frame, PathState $state): bool
				{
					foreach ($call->getArgs() as $arg) {
						if ($arg->value instanceof Variable && in_array($arg->value->name, ['traced', 'value'], true)) {
							return true;
						}
					}

					return false;
				}

				public function escaped(array $ids, Frame $frame, PathState $state): PathState
				{
					return $state;
				}

				public function exposed(array $ids, Stmt $stmt, Frame $frame, PathState $state): PathState
				{
					return $state;
				}

				public function callsBack(ReflectionMethod $target, $call, Frame $frame, PathState $state): array
				{
					$first = $call->getArgs()[0]->value ?? null;
					if ($target->getName() === 'constructed') {
						return [[new New_(
							new FullyQualified(ComposerProduct::class),
							[],
							$call->getAttributes(),
						), '', [], true]];
					}

					return $target->getName() === 'modelled' && $first instanceof Variable && $first->name === 'value'
						? [[new Variable('this'), 'factory', [new New_(new Name(stdClass::class))], true]]
						: [];
				}

				public function holdsFields(string $id): bool
				{
					return $id === 'made';
				}

				public function opaqueCall(OpaqueCall $call, Frame $frame, PathState $state): PathState
				{
					$domain = $state->getDomain();
					assert($domain instanceof MarkState);

					return $state->withDomain(
						$domain->with('opaque:' . $call->getReason() . ':' . ($call->getCallee() ?? '?')),
					);
				}

				public function receiverClass(Expr $receiver, Frame $frame): ?ClassReflection
				{
					return null;
				}

				public function eventHandlers($call, ClassReflection $receiver, Frame $frame): ?array
				{
					return null;
				}

				public function boundaryCall(ReflectionMethod $target, $call, Frame $frame, PathState $state): ?array
				{
					return null;
				}

				public function undeclaredCall(ClassReflection $receiver, $call, Frame $frame, PathState $state): ?array
				{
					return $call->name instanceof Identifier && $call->name->toString() === 'notDeclared'
						? [Flow::NEXT, $state->withLocal(
							$frame->activation(),
							ValueId::result($call),
							['made' => true],
						)]
						: null;
				}

				public function mayTerminate(string $methodName): bool
				{
					return $methodName === 'deny';
				}

				public function terminates(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
				{
					return $target->getName() === 'deny';
				}

				public function condition(Expr $condition, Frame $frame, PathState $state): ?bool
				{
					if ($condition instanceof ConstFetch) {
						return strtolower($condition->name->toString()) === 'true';
					}

					return null;
				}

				public function allocation(
					New_ $call,
					ClassReflection $class,
					string $id,
					Frame $frame,
					PathState $state
				): ?PathState
				{
					return $class->getName() === ComposerProduct::class ? $state : null;
				}

				public function magicAccessor(ClassReflection $class, string $property, bool $write): ?string
				{
					return null;
				}

				public function beforeCall(CallLike $call, Frame $frame, PathState $state): PathState
				{
					return $state;
				}

				public function replaces(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
				{
					return false;
				}

				public function mayOverride(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
				{
					return false;
				}

				/**
				 * @param list<Stmt> $stmts
				 */
				public function unreachable(array $stmts, Frame $frame, PathState $state): PathState
				{
					return $state;
				}

			},
			$reflectionProvider->getClass(ComposerChild::class),
		);

		$composer->record($recorder);
		$states = [new PathState([], new MarkState([]))];
		if ($method === 'boundClosure') {
			$class = $reflectionProvider->getClass(ComposerChild::class);
			$native = $class->getNativeReflection()->getMethod($method);
			$file = $native->getFileName();
			self::assertIsString($file);
			$node = (new MethodSummaries($parser))->methodNode(
				$file,
				(int) $native->getStartLine(),
				$method,
				$native->getDeclaringClass()->getName(),
			);
			self::assertNotNull($node);
			$closure = (new NodeFinder())->findFirstInstanceOf($node->stmts ?? [], Closure::class);
			self::assertInstanceOf(Closure::class, $closure);
			$flow = $composer->invokeClosure(
				$closure,
				$reflectionProvider->getClass(ComposerBase::class),
				$file,
				$states,
				null,
				[1 => ['bound' => true]],
			);
		} else {
			$flow = $composer->invokeNamed($method, $states);
		}

		$states = $flow->states($bucket);
		self::assertCount(1, $states);
		$domain = $states[0]->getDomain();
		assert($domain instanceof MarkState);

		return $domain->getMarks();
	}

}
