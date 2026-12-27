<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Compose\AssumedOutcomes;
use OriPhpstan\Trace\Compose\Flow;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\AbstractFields;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\BailOuts;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\BranchOutcomes;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\CallableValues;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\CatchEntries;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Catches;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Conditions;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\EventHolder;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Fields;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\FinallyBlocks;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\FirstClassCallables;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Generators;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Handlers;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\HandlerWrites;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\HookedFields;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Jumps;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\LaterCallables;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\LoopConditions;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\PresenceTests;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\PropertyHooks;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Rebinding;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\References;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\ScopeReach;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\SharedGlobalOutsideAScript;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\SharedVariables;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\StatementOrder;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\StoredCallables;
use function realpath;

/** Every construct the core reads, each method's whole result: the marks every way out of it carries, by how it leaves. */
final class SoundnessTest extends PHPStanTestCase
{

	use TracesFixtures;

	/**
	 * @requires PHP >= 8.1
	 */
	public function testAFirstClassCallableRunsWhereItIsInvokedOrHandedOver(): void
	{
		self::assertSame(['next' => 'afterCreating'], $this->trace(FirstClassCallables::class, 'createdOnly'));
		self::assertSame(
			['next' => 'afterInvoking, helper:T'],
			$this->trace(FirstClassCallables::class, 'invokedInPlace'),
		);
		self::assertSame(
			['next' => 'helper:T'],
			$this->trace(FirstClassCallables::class, 'invokedThroughALocal'),
		);
		self::assertSame(
			['next' => 'helperStatic (maybe), kept'],
			$this->trace(FirstClassCallables::class, 'handedToACall'),
		);
		self::assertSame(
			['next' => 'beforeInvoking, helper:T'],
			$this->trace(FirstClassCallables::class, 'invokedAfterItsEffectIsRead'),
		);
		self::assertSame(
			['next' => 'afterCreatingAStop'],
			$this->trace(FirstClassCallables::class, 'createdBeforeAStop'),
		);
	}

	public function testACallableValueRunsWhereItIsInvoked(): void
	{
		$class = CallableValues::class;
		self::assertSame(
			['next' => 'helper: (maybe), helper:T, opaque:unresolved:?:T, other: (maybe), other:T'],
			$this->trace($class, 'callUserFunc'),
		);
		self::assertSame(
			['next' => 'helper:, opaque:unbound:?:'],
			$this->trace($class, 'callUserFuncArrayOfAnUnreadArray'),
		);
		self::assertSame(
			['next' => 'compared (maybe), helper: (maybe), opaque:unreadable:array_map():, opaque:unreadable:usort():'],
			$this->trace($class, 'arrayMap'),
		);
		self::assertSame(['next' => 'inArrow:T, inClosure:T'], $this->trace($class, 'closureInALocal'));
		self::assertSame(
			['next' => 'first:T (maybe), second:T (maybe)'],
			$this->trace($class, 'closureInALocalWrittenTwice'),
		);
		self::assertSame(['next' => 'captured:T'], $this->trace($class, 'capturedWhereCreated'));
		self::assertSame(
			['next' => 'arrow:T, byValue:T'],
			$this->trace($class, 'capturedBeforeALaterArgument'),
		);
		self::assertSame(['next' => 'immediately:T'], $this->trace($class, 'immediatelyInvoked'));
		self::assertSame(['next' => 'invoked:T, opaque:unresolved:?:@unknown,T'], $this->trace($class, 'invokable'));
		self::assertSame(['next' => 'named:T, opaque:unresolved:?:T'], $this->trace($class, 'stringCallable'));
		self::assertSame(
			['next' => 'atShutdown:T (maybe), opaque:unreadable:register_shutdown_function():'],
			$this->trace($class, 'keptForLater'),
		);
		self::assertSame(
			['next' => 'byReference:T (maybe), escaped:T, opaque:unreadable:register_shutdown_function():T'],
			$this->trace($class, 'keptByReference'),
		);
		self::assertSame(
			[
				'next' => 'escaped:T,fn, opaque:unreadable:register_shutdown_function():T,fn, '
					. 'opaque:unresolved:?:T (maybe)',
			],
			$this->trace($class, 'keptUnreadable'),
		);
		self::assertSame(['next' => 'escaped:fn, returned:T (maybe)'], $this->trace($class, 'returned'));
	}

	public function testAClosureCapturesByValueWhereItIsCreated(): void
	{
		$class = CallableValues::class;
		self::assertSame(['next' => 'iteration:T (maybe)'], $this->trace($class, 'capturedInEachIteration'));
		self::assertSame(['next' => 'item:T (maybe)'], $this->trace($class, 'capturedBeforeALaterItem'));
		$hooks = new TracedValueHooks(['holder' => self::createReflectionProvider()->getClass(EventHolder::class)]);
		self::assertSame(
			['next' => 'byReference:T (maybe)'],
			$this->traceCounting($class, 'appendedByReferenceInAFrameThatReturned', null, $hooks)[0],
		);
	}

	public function testAHandlerOfAFrameTheTraceDoesNotRunCapturesWhatPhpCaptures(): void
	{
		foreach (
			[
				'appendingByValue' => 'byValue:T (maybe)',
				'appendingByReference' => 'byReference:N,T (maybe)',
				'appendingBesideAReference' => 'besideAReference:N,T (maybe)',
				'appendingBesideAGoto' => 'besideAGoto:N,T (maybe)',
				'appendingInAClosure' => 'inAClosure:T (maybe)',
			] as $method => $marks
		) {
			self::assertSame(['next' => $marks], $this->traceHandlerOf(Handlers::class, $method), $method);
		}
	}

	/**
	 * @dataProvider provideWritesOfAFrameTheTraceDoesNotRun
	 */
	public function testAHandlerOfAFrameTheTraceDoesNotRunCapturesEveryWrite(string $method, string $marks): void
	{
		self::assertSame(['next' => $marks], $this->traceHandlerOf(HandlerWrites::class, $method));
	}

	public function testWhatADomainKnowsAVariableToHoldReachesTheOthers(): void
	{
		self::assertSame(
			['next' => 'assignedFromAKnownVariable:@unknown,N (maybe)'],
			$this->traceHandlerOf(
				HandlerWrites::class,
				'assignedFromAKnownVariable',
				null,
				['known' => ['N' => true]],
			),
		);
	}

	public function testAFrameTheTraceDoesNotRunIsReadOnEachPath(): void
	{
		self::assertSame(
			['next' => 'between, readFromAField:N (maybe), readFromAField:T (maybe)'],
			$this->traceHandlerOf(HandlerWrites::class, 'readFromAField', 'firesTwice'),
		);
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideWritesOfAFrameTheTraceDoesNotRun(): iterable
	{
		foreach (
			[
				'throughAReference' => 'throughAReference:N,T (maybe)',
				'throughAReferenceOfAReference' => 'throughAReferenceOfAReference:N,T (maybe)',
				'referenceToAProperty' => 'referenceToAProperty:@unknown,N,T (maybe)',
				'storedByReference' => 'storedByReference:@unknown,T (maybe)',
				'foreachOfALiteral' => 'foreachOfALiteral:N,T (maybe)',
				'foreachOfUnknownItems' => 'foreachKey:@unknown (maybe), foreachOfUnknownItems:@unknown,T (maybe)',
				'foreachByReference' => 'foreachByReference:@unknown,T (maybe)',
				'destructured' => 'destructuredFirst:N (maybe), destructuredSecond:T (maybe), '
					. 'destructuredUnknown:@unknown (maybe)',
				'caught' => 'caught:@unknown,T (maybe)',
				'globalVariable' => 'globalVariable:@unknown,T (maybe)',
				'staticVariable' => 'staticVariable:@unknown,T (maybe)',
				'parameter' => 'parameter:@unknown (maybe), scalarParameter: (maybe)',
				'filledByACall' => 'filledByACall:@unknown,T (maybe), readByACall:T (maybe)',
				'extracted' => 'extracted:@unknown,T (maybe)',
				'included' => 'included:@unknown,T (maybe)',
				'assignedWhereNull' => 'assignedWhereNull:T (maybe)',
				'foreachOfNestedItems' => 'foreachOfNestedItems:N,T (maybe)',
				'foreachOfAProperty' => 'foreachOfAProperty:N (maybe)',
				'foreachOfACall' => 'foreachOfACall:@unknown (maybe)',
				'inAnArrowFunction' => 'inAnArrowFunction:T (maybe)',
				'takenByReference' => 'takenByReference:@unknown (maybe)',
				'variableVariable' => 'variableVariable:N,T (maybe)',
				'assignedACallResult' => 'assignedACallResult:@unknown,T (maybe)',
				'assignedByAClosure' => 'assignedByAClosure:N,T (maybe)',
				'writtenInAClosure' => 'otherOfAClosure:N (maybe), ownOfAClosure:T (maybe)',
				'anotherLocalOfAClosure' => 'anotherLocalOfAClosure:T (maybe)',
				'methodOfALocal' => 'opaque:unresolved:?:N (maybe)',
				'replaced' => 'replaced:T (maybe)',
				'unsetAndCounted' => 'counted: (maybe), unset: (maybe)',
			] as $method => $marks
		) {
			yield $method => [$method, $marks];
		}
	}

	/**
	 * @dataProvider provideVariablesClosuresShare
	 */
	public function testClosuresShareAVariableTheyCaptureByReference(string $method, string $marks): void
	{
		self::assertSame(['next' => $marks], $this->trace(SharedVariables::class, $method));
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideVariablesClosuresShare(): iterable
	{
		foreach (
			[
				'runTwice' => 'between, last: (maybe), last:T (maybe)',
				'writtenByAnother' => 'between, read:N (maybe), read:N,T (maybe)',
				'writtenThroughAnAlias' => 'read:N,T (maybe)',
				'writtenByANestedClosure' => 'after:N,T, before:N',
				'readByANestedClosure' => 'nested:N,T (maybe)',
				'writtenByANestedClosureOfAFrameThatReturned' => 'read:N,T (maybe)',
				'writtenWhileTheFrameRuns' => 'alias:T, value:T',
				'writtenByAnArgument' => 'alias:T, value:T',
				'anotherVariable' => 'read:N (maybe)',
			] as $method => $marks
		) {
			yield $method => [$method, $marks];
		}
	}

	public function testAFunctionReachesTheLocalsOfTheScriptTopLevelAsGlobals(): void
	{
		require_once __DIR__ . '/Fixtures/Soundness/GlobalFunctions.php';
		self::assertSame(
			['next' => 'assigned:T, global:T, globals:T, kept:T, replaced:, replacedThroughGlobals:'],
			$this->traceScript((string) realpath(__DIR__ . '/Fixtures/Soundness/globals.php')),
		);
	}

	public function testAGlobalIsOneVariableWithTheLocalOfTheScriptTopLevel(): void
	{
		require_once __DIR__ . '/Fixtures/Soundness/SharedGlobalFunctions.php';
		self::assertSame(
			[
				'next' => 'acrossRuns:T, afterBoundOnSomePaths:@unknown,T, afterGlobalsThenLocal:T, afterNested:T, afterNestedOnSomePaths:T,'
					. ' afterRecursive:T, afterRuns:T, aliased:T, boundOnSomePaths:T, globalsThenLocal:T, handed:T, localThenGlobals:T,'
					. ' method:T, nested:T, nestedOnSomePaths:T, rebound:, recursive: (maybe), thrown:T',
			],
			$this->traceScript((string) realpath(__DIR__ . '/Fixtures/Soundness/shared-globals.php')),
		);
	}

	public function testAGlobalOutsideAScriptHoldsNothingTheTraceKnows(): void
	{
		self::assertSame(['next' => 'outside:'], $this->trace(SharedGlobalOutsideAScript::class, 'bound'));
	}

	public function testAStoreReplacesWhatTheFieldOfOneKnownObjectHeld(): void
	{
		$class = Fields::class;
		self::assertSame(
			[['next' => 'value:new:Second'], 4],
			$this->traceCounting($class, 'replacedOnOneObject'),
			'was value:new:First,new:Second',
		);
		self::assertSame(
			['next' => 'a:new:Second'],
			$this->trace($class, 'twoNamesForOneObject'),
			'both names are the one object, was a:new:First,new:Second',
		);
		self::assertSame(['next' => 'value:new:Second'], $this->trace($class, 'thisReplaced'), 'was value:');
		self::assertSame(['next' => 'value:new:Second'], $this->trace($class, 'anotherNameForThis'), 'was value:');
		self::assertSame(
			['next' => 'value:new:First,new:Second'],
			$this->trace($class, 'writtenOnOneBranch'),
			'a join keeps both, was value:',
		);
		self::assertSame(
			[['next' => 'rendered:new:First'], 4],
			$this->traceCounting($class, 'writtenInOneMethodReadInAnother'),
			'the core keeps the fields of $this, was rendered:',
		);
		self::assertSame(['next' => 'value:new:Second'], $this->trace($class, 'writtenByATraitMethod'), 'was value:');
		self::assertSame(
			['next' => 'value:new:Second'],
			$this->trace($class, 'writtenByAClosureThatRuns'),
			'was value:',
		);
	}

	public function testAStoreAddsToAFieldItMayNotReplace(): void
	{
		$class = Fields::class;
		self::assertSame(
			[['next' => 'a:new:First,new:Second'], 5],
			$this->traceCounting($class, 'mayBeEitherObject'),
			'the receiver may be either object',
		);
		self::assertSame(
			[['next' => 'kept:new:First,new:Second'], 10],
			$this->traceCounting($class, 'aLoopCreatesManyObjects'),
			'a new in a loop is more than one object (was 7 bodies entered)',
		);
		self::assertSame(
			[['next' => 'a:new:First,new:Second, b:new:First,new:Second'], 8],
			$this->traceCounting($class, 'aLoopWritesEachObject'),
			'a loop variable is each object (was 7 bodies entered)',
		);
		self::assertSame(
			['next' => 'copy:new:First,new:Second, original:new:First'],
			$this->trace($class, 'aCloneIsAnotherObject'),
			'a clone is one id for every clone the statement makes',
		);
		self::assertSame(
			[['next' => 'value:new:First,new:Second'], 7],
			$this->traceCounting($class, 'aMagicSetter'),
			'__set() runs instead',
		);
		self::assertSame(['next' => 'value:new:First'], $this->trace($class, 'unsetKeepsWhatItHeld'));
		self::assertSame(
			['next' => 'named:N'],
			$this->trace($class, 'aFieldTheDomainNames'),
			'the domain names what the field of $this holds, was named:N,new:First',
		);
		self::assertSame(
			['next' => 'value:new:First,new:Second'],
			$this->trace($class, 'storedIntoAFieldTheDomainNames'),
			'held where the core keeps nothing, the object escaped',
		);
		self::assertSame(['next' => 'shared:'], $this->trace($class, 'aStaticProperty'), 'static fields are not kept');
		self::assertSame(['next' => 'value:'], $this->trace($class, 'readBeforeAnyWrite'), 'what the driver says');
		self::assertSame(
			[['next' => 'other:new:First,new:Second, value:new:First,new:Second'], 3],
			$this->traceCounting($class, 'aLoopSwapsTwoFields'),
			'a loop joins the heap it enters with each run\'s, so it ends',
		);
	}

	public function testNoStoreReplacesAFieldOfAnObjectCodeTheTraceDoesNotReadWasHanded(): void
	{
		$class = Fields::class;
		self::assertSame(
			['next' => 'later:new:First,new:Second, opaque:unresolved:?:@unknown,new:Box,new:First, value:new:First'],
			$this->trace($class, 'writtenByAnUnreadCallee'),
			'SplObjectStorage::attach() may keep it',
		);
		self::assertSame(
			['next' => 'opaque:unreadable:' . Fields::class . '::unreadable():@this,new:First, value:new:First,new:Second'],
			$this->trace($class, 'thisWrittenByAnUnreadMethod'),
			'was value:',
		);
		self::assertSame(
			['next' => 'value:new:First,new:Second'],
			$this->trace(AbstractFields::class, 'abstractHookMayWrite'),
			'an abstract method whose implementation is not read, was value:',
		);
		self::assertSame(
			['next' => 'opaque:unreadable:array_map():, value:new:First,new:Second'],
			$this->trace($class, 'writtenByAClosureThatMayRun'),
			'the closure may run or not, was value:',
		);
		self::assertSame(
			['next' => 'value:new:First,new:Second'],
			$this->trace($class, 'aReferenceToTheProperty'),
			'a reference to the field',
		);
		self::assertSame(
			['next' => 'value:new:First,new:Second'],
			$this->trace($class, 'storedWhereTheTraceKeepsNothing'),
			'a static field reaches it',
		);
	}

	public function testAReferenceOnEveryPathIsReplacedWithTheVariable(): void
	{
		$class = Fields::class;
		self::assertSame(
			['next' => 'a:new:Second'],
			$this->trace($class, 'aCertainReference'),
			'was a:new:First,new:Second',
		);
		self::assertSame(['next' => 'a:new:First,new:Second'], $this->trace($class, 'aPossibleReference'));
		self::assertSame(
			[['next' => 'a:new:First,new:Second'], 6],
			$this->traceCounting($class, 'aReferenceInALoop'),
			'was 5 bodies entered',
		);
	}

	/**
	 * @requires PHP >= 8.4
	 */
	public function testAStoreThroughASetHookAddsToTheField(): void
	{
		self::assertSame(
			[['next' => 'value:new:First,new:Second'], 6],
			$this->traceCounting(HookedFields::class, 'aHookedProperty'),
		);
	}

	/**
	 * @requires PHP >= 8.4
	 */
	public function testAPropertyHookRunsWhereThePropertyIsAccessed(): void
	{
		$class = PropertyHooks::class;
		self::assertSame(['next' => 'set:T'], $this->trace($class, 'write'));
		self::assertSame(['next' => 'get, read:@unknown'], $this->trace($class, 'read'));
		self::assertSame(['next' => 'virtual:T'], $this->trace($class, 'virtual'));
		self::assertSame(['next' => 'childGet, parentGet'], $this->trace($class, 'parentHook'));
		self::assertSame(['next' => 'shortSet:T'], $this->trace($class, 'shortSet'));
		self::assertSame(['next' => 'promotedSet:T'], $this->trace($class, 'promoted'));
		self::assertSame(['next' => 'held:T, holderGet:T'], $this->trace($class, 'onAnObject'));
		self::assertSame([['next' => 'get'], 2], $this->traceCounting($class, 'plainRead'));
		self::assertSame(
			[['next' => 'get'], 2],
			$this->traceCounting($class, 'issetOfAHookedProperty'),
			'isset() runs the get hook',
		);
		self::assertSame(
			[['next' => 'get'], 2],
			$this->traceCounting($class, 'coalescedHookedProperty'),
			'`??` runs the get hook once, at the test',
		);
	}

	public function testALaterConditionRunsOnlyWhenTheEarlierOnesDidNotMatch(): void
	{
		$class = Conditions::class;
		self::assertSame(
			['next' => 'a (maybe), b (maybe), first, second (maybe)'],
			$this->trace($class, 'elseifCondition'),
		);
		self::assertSame(['next' => 'a'], $this->trace($class, 'elseifAfterATrueCondition'));
		self::assertSame(
			['next' => 'afterMatch, second (maybe), third (maybe)'],
			$this->trace($class, 'matchArmCondition'),
		);
		self::assertSame(['throw' => '', 'next' => 'afterMatch, one'], $this->trace($class, 'matchWithoutDefault'));
		self::assertSame(
			['next' => 'one (maybe), second (maybe), two (maybe)'],
			$this->trace($class, 'switchCaseCondition'),
		);
	}

	public function testAGeneratorRunsWhereItsValueIsIterated(): void
	{
		$class = Generators::class;
		$deferred = 'opaque:deferred:' . Generators::class . '::rows():@this,T';
		self::assertSame(
			['next' => 'afterLoop, afterYield (maybe), beforeYield:T, inLoop (maybe)'],
			$this->trace($class, 'iteratedInPlace'),
		);
		self::assertSame(['next' => 'afterCall, ' . $deferred], $this->trace($class, 'notIterated'));
		self::assertSame(['next' => $deferred], $this->trace($class, 'discarded'));
		self::assertSame(['next' => 'afterYield (maybe), beforeYield:T'], $this->trace($class, 'delegated'));
		self::assertSame(['next' => 'afterYield (maybe), beforeYield:T'], $this->trace($class, 'toArray'));
		self::assertSame(['next' => 'escaped:T'], $this->trace($class, 'closureGenerator'));
	}

	public function testReferencesAreFollowed(): void
	{
		$class = References::class;
		self::assertSame(['next' => 'out:T'], $this->trace($class, 'outParameter'));
		self::assertSame(['next' => 'inKeep:T, kept:T'], $this->trace($class, 'inAndOutParameter'));
		self::assertSame(['next' => 'alias:, value:T'], $this->trace($class, 'alias'), 'was alias:T, value:T');
		self::assertSame(['next' => 'value:'], $this->trace($class, 'aliasBroken'));
		self::assertSame(['next' => 'escaped:T'], $this->trace($class, 'referenceToAProperty'));
		self::assertSame(['next' => 'escaped:T'], $this->trace($class, 'staticVariable'));
	}

	public function testWhatReachesTheScopeOpensAndCopiesKeepWhatTheyHold(): void
	{
		$class = ScopeReach::class;
		self::assertSame(['next' => 'exposed:@this,T'], $this->trace($class, 'included'));
		self::assertSame(['next' => 'exposed:@this,T'], $this->trace($class, 'evaluated'));
		self::assertSame(['next' => 'exposed:T'], $this->trace($class, 'extracted'));
		self::assertSame(['next' => 'exposed:T'], $this->trace($class, 'compacted'));
		self::assertSame(['next' => 'exposed:T'], $this->trace($class, 'variableVariable'));
		self::assertSame(['next' => 'cloneHolds:T'], $this->trace($class, 'clonedHolder'));
		self::assertSame(
			['next' => 'cloneHolds:@this,T, originalHolds:T'],
			$this->trace($class, 'clonedIsItsOwnObject'),
			'a clone is its own object: a store into it leaves the original',
		);
		self::assertSame(['next' => 'caught:T'], $this->trace($class, 'clonedThrows'));
		self::assertSame(
			['throw' => '', 'next' => 'after:T, caught:T'],
			$this->trace($class, 'clonedThrowsPastTheCatch'),
			'a catch the thrown class may not be of takes it or not',
		);
		self::assertSame(
			['throw' => '', 'next' => 'caught:T'],
			$this->trace($class, 'clonedThrowsEitherClass'),
			'each class of the clone goes its own way: the RuntimeException past the catch',
		);
		self::assertSame(
			['next' => 'caughtLogic:T (maybe), caughtRuntime:T (maybe)'],
			$this->trace($class, 'clonedThrowsEitherClassBothCaught'),
		);
		self::assertSame(
			['next' => 'caughtLogic:T'],
			$this->trace($class, 'clonedThrowsExactlyPastANarrowerCatch'),
			'a LogicException exactly is no DomainException',
		);
		self::assertSame(
			['next' => 'caughtDomain:T (maybe), caughtLogic:T (maybe)'],
			$this->trace($class, 'clonedThrowsASubclassIntoANarrowerCatch'),
			'a subclass of LogicException may be a DomainException',
		);
		self::assertSame(['next' => 'destructured:T'], $this->trace($class, 'destructuredLiteral'));
		self::assertSame(['next' => 'opaque:unbound:?:T'], $this->trace($class, 'extraArgument'));
	}

	public function testABodyWithGotoIsNotRead(): void
	{
		$class = Jumps::class;
		self::assertSame(
			['next' => 'afterForward, opaque:unreadable:' . Jumps::class . '::forward():@this,T'],
			$this->trace($class, 'skipping'),
		);
		self::assertSame(
			['next' => 'opaque:unreadable:' . Jumps::class . '::backward():@this,T'],
			$this->trace($class, 'looping'),
		);
		self::assertSame(['next' => 'escaped:@this,T'], $this->trace($class, 'inAClosure'));
	}

	public function testACatchIsEnteredFromThePositionsOfItsTryThatMayThrow(): void
	{
		$class = CatchEntries::class;
		self::assertSame(
			['throw' => 'caught, first (maybe), second (maybe)', 'next' => 'first, second'],
			$this->trace($class, 'afterEachCall'),
			'the catch sees what each call did before a later one throws',
		);
		self::assertSame(
			['throw' => 'caught:, first (maybe)', 'next' => 'first'],
			$this->trace($class, 'afterAQuietStatement'),
			'a statement that cannot throw is not where the catch is entered from',
		);
		self::assertSame(['next' => ''], $this->trace($class, 'nothingThrows'));
		self::assertSame(
			['next' => 'first (maybe), throwable (maybe)'],
			$this->trace($class, 'aThrowableCatchTakesEveryPosition'),
		);
		self::assertSame(
			['next' => 'logic'],
			$this->trace($class, 'aStatedThrowAtTheTryStart'),
			'the statement throws only what the domain states on the path',
		);
		self::assertSame(
			['throw' => 'first (maybe), inner (maybe), outer, second (maybe)', 'next' => 'first (maybe), inner (maybe), second'],
			$this->trace($class, 'nestedTries'),
		);
		self::assertSame(
			['throw' => 'finally (maybe), first (maybe), outer, second (maybe)', 'next' => 'finally, first (maybe), second (maybe)'],
			$this->trace($class, 'aPositionOfACatchThrowsThroughTheFinally'),
		);
		self::assertSame(
			['next' => 'finally, first (maybe), second (maybe)'],
			$this->trace($class, 'aFinallyReturningSwallowsAPositionsThrow'),
		);
		self::assertSame(
			['next' => 'finally, first'],
			$this->trace($class, 'aFinallyAloneLetsAPositionsThrowGo'),
			'a position throws to no catch outside its tries',
		);
		self::assertSame(
			['throw' => 'caught, finally (maybe), first (maybe), second (maybe)', 'next' => 'finally (maybe), first (maybe), second'],
			$this->trace($class, 'aLoopBreakingThroughAFinally'),
		);
	}

	public function testThePathsEnteringACatchJoinAsTheWaysOutOfANodeDo(): void
	{
		$class = CatchEntries::class;
		self::assertSame(
			1 + 8 + 1,
			$this->traceCounting($class, 'manyPositions')[1],
			'the method, the eight calls, handled() by one joined path',
		);
		self::assertSame(
			1 + 8 + 3,
			$this->traceCounting($class, 'manyPositions', new PartitionedMarkState([]))[1],
			'handled() by the paths of three partitions: no mark, first, first and second',
		);
		self::assertSame(
			1 + 4,
			$this->traceCounting($class, 'fewPartitions', new PartitionedMarkState([]))[1],
			'the paths before and after the three marks, of four partitions',
		);
		self::assertSame(
			1 + 6,
			$this->traceCounting($class, 'manyPartitions', new PartitionedMarkState([]))[1],
			'thirteen partitions joined past ' . Flow::MAX_PARTITIONS,
		);
		self::assertSame(
			1 + 1 + 4,
			$this->traceCounting($class, 'aCalleesPositions', new PartitionedMarkState([]))[1],
			'handled() by the paths before the call and after each mark in the callee',
		);
		self::assertSame(
			[1 + 1 + 1 + 8, 1 + 1 + 1 + 1],
			[
				$this->traceCounting($class, 'aCalleesPositionsPastItsOwnTry', new PartitionedMarkState([]))[1],
				$this->traceCounting($class, 'aCalleesPositionsWithNoTryOpen', new PartitionedMarkState([]))[1],
			],
			'each mark with and without the callee\'s finally (its own call may throw too); with no try open, nowhere',
		);
	}

	/**
	 * TracedValueHooks marks a condition naming known() with the outcome it is entered on and enters no code on the
	 * other outcome of one the path holds for certain.
	 */
	public function testCodeIsEnteredOnTheOutcomeOfItsCondition(): void
	{
		$class = BranchOutcomes::class;
		$partitioned = fn (string $method): array => $this->traceCounting(
			$class,
			$method,
			new PartitionedMarkState([]),
		)[0];
		self::assertSame(
			['throw' => "known('a')=true", 'next' => "after, known('a')=false"],
			$this->trace($class, 'thenAndElse'),
		);
		self::assertSame(
			"known('a')=false, known('b')=true",
			$this->trace($class, 'elseifAfterAFalseCondition')['throw'],
		);
		self::assertSame(
			['next' => "guarded (maybe), known('a')=false (maybe), known('a')=true (maybe)"],
			$this->trace($class, 'earlyReturnGuard'),
			'the rest of the body is entered on the guard: no impossible',
		);
		self::assertSame(
			['throw' => "known('a')=true, known('b')=true", 'next' => "known('a')=false (maybe), known('a')=true (maybe), known('b')=false (maybe)"],
			$partitioned('bothOperandsOfATrueConjunction'),
		);
		self::assertSame(
			['next' => "impossible (maybe), known('a')=false (maybe), known('a')=true (maybe), known('b')=false (maybe), known('b')=true (maybe)"],
			$this->trace($class, 'eitherOperandOfAFalseConjunction'),
			'the two ways a conjunction is false join where the branch ends',
		);
		self::assertSame(
			['next' => "known('a')=false (maybe), known('a')=true (maybe), known('b')=false (maybe), known('b')=true (maybe)"],
			$partitioned('eitherOperandOfAFalseConjunction'),
			'kept apart by partitions, neither way enters the impossible arm',
		);
		self::assertSame(
			"known('a')=false, known('b')=false",
			$partitioned('bothOperandsOfAFalseDisjunction')['throw'],
		);
		self::assertSame(
			['throw' => "known('a')=true", 'next' => "known('a') === true=false, notExactlyTrue"],
			$this->trace($class, 'comparedWithABool'),
			'a strict comparison with true false is no outcome of the operand',
		);
		foreach (['ternaryArms', 'rightOperandOfAnd', 'rightOperandOfOr'] as $method) {
			self::assertSame(
				['next' => "known('a')=false (maybe), known('a')=true (maybe), ran (maybe)"],
				$this->trace($class, $method),
				$method,
			);
		}

		self::assertSame(
			['next' => "isset(known('a'))=false (maybe), isset(known('a'))=true (maybe), ran (maybe)"],
			$this->trace($class, 'rightOperandOfCoalesce'),
		);
		self::assertSame(['next' => "known('a')=true"], $this->trace($class, 'asserted'));
		self::assertSame(
			['next' => "known('a')=true (maybe), ran (maybe), true === known('a')=false (maybe)"],
			$this->trace($class, 'matchTrue'),
		);
		self::assertSame(
			['throw' => '$value = known(\'a\')=true', 'next' => '$value = known(\'a\')=false'],
			$this->trace($class, 'sideEffects'),
			'a condition with side effects comes whole',
		);
		self::assertSame(
			'isset($this->known)=false (maybe), isset($this->known)=true (maybe), isset($this->known[\'a\'])=false (maybe), '
			. 'isset($this->known[\'a\'])=true, isset($this->known[\'b\'])=true',
			$this->trace($class, 'issetOfTwo')['throw'],
			'the tests of the containers and of the first place before the second are outcomes too, joined',
		);
		self::assertSame(
			'isset($this->known)=false (maybe), isset($this->known)=true (maybe), isset($this->known[\'a\'])=true, '
			. 'isset($this->known[\'b\'])=true',
			$partitioned('issetOfTwo')['throw'],
			'kept apart, the path on which the first place is not set does not enter',
		);
		self::assertStringStartsWith(
			"known('a') || known('b') || known('c') || known('d') || known('e') || known('f') || known('g') || known('h') || known('i')=true, ",
			$this->trace($class, 'tooManyAlternatives')['throw'],
			'more alternatives than ' . AssumedOutcomes::MAX_SPLIT . ' come whole',
		);
	}

	public function testALoopConditionIsEvaluatedAgainAfterEachRun(): void
	{
		$class = LoopConditions::class;
		self::assertSame(
			[['next' => 'more:@unknown, more:T (maybe)'], 4],
			$this->traceCounting($class, 'conditionAfterEachRun'),
			'the condition sees what a run left (was more: alone, 2 bodies entered)',
		);
		self::assertSame(
			[['next' => 'more:@unknown, more:T (maybe)'], 4],
			$this->traceCounting($class, 'conditionAfterAContinue'),
		);
		self::assertSame(
			[['next' => 'stepped:T (maybe)'], 3],
			$this->traceCounting($class, 'forStepAfterAContinue'),
			'a for loop\'s step runs after a continue too (was skipped)',
		);
		self::assertSame(
			[['next' => 'more:T'], 3],
			$this->traceCounting($class, 'doLoopConditionAfterAContinue'),
			'a do loop\'s condition runs after a continue too (was skipped)',
		);
		foreach (['whileTrueLeftByABreakOnly', 'endlessForLeftByABreakOnly'] as $method) {
			self::assertSame(
				['next' => "after, known('a')=true"],
				$this->trace($class, $method),
				$method . ': a condition the hooks hold true, or none, is left only by the break',
			);
		}

		self::assertSame(
			['next' => "body, known('a')=false"],
			$this->trace($class, 'doLoopLeftOnItsConditionFalse'),
			'a do loop is left on its condition false: no impossible',
		);
		self::assertSame(
			['next' => "known('a')=false"],
			$this->trace(BranchOutcomes::class, 'whileLoop'),
			'a run is followed by the condition again: where the path holds it true the loop goes on, never left by it',
		);
		self::assertSame(
			['next' => "afterBreak (maybe), known('a')=false (maybe), known('a')=true (maybe)"],
			$this->trace(BranchOutcomes::class, 'whileLoopLeftByABreak'),
			'a break leaves without the condition false',
		);
	}

	public function testAThrowNoCatchProvablyTakesLeavesTheTry(): void
	{
		$class = Catches::class;
		self::assertSame(['throw' => '', 'next' => 'afterTry, caught'], $this->trace($class, 'notMatching'));
		self::assertSame(['next' => 'afterTry, caught'], $this->trace($class, 'matchingAParent'));
		self::assertSame(
			['next' => 'exception (maybe), logic (maybe), runtime (maybe)'],
			$this->trace($class, 'firstMatchingCatch'),
		);
		self::assertSame(['throw' => '', 'next' => 'afterTry, caught'], $this->trace($class, 'unknownClass'));
		self::assertSame(['next' => 'afterTry, caught'], $this->trace($class, 'throwableCatchesAll'));
		self::assertSame(['throw' => '', 'next' => 'afterTry, caught'], $this->trace($class, 'thrownByACallee'));
		self::assertSame(
			['throw' => '', 'next' => 'afterTry:@unknown, caught:@unknown'],
			$this->trace($class, 'catchVariableRebound'),
			'the catch assigns its variable the caught object (was afterTry:T, caught:T)',
		);
	}

	public function testAReboundClosureIsNotRunOnTheLexicalThis(): void
	{
		$class = Rebinding::class;
		self::assertSame(
			['next' => 'boundToThis:T (maybe), opaque:unreadable:Closure::bind():@this'],
			$this->trace($class, 'boundToThis'),
		);
		self::assertSame(
			['next' => 'escaped:T, opaque:unreadable:Closure::bind():T'],
			$this->trace($class, 'boundToAnother'),
		);
		self::assertSame(['next' => 'escaped:T'], $this->trace($class, 'scoped'));
		self::assertSame(['next' => 'plain:T (maybe)'], $this->trace($class, 'plain'));
	}

	/**
	 * A throw or exit nested in an expression ends the paths taking it, the others run on; a method PHP calls by itself
	 * runs on an object the trace keeps.
	 */
	public function testBailOutsAndMagicMethods(): void
	{
		$class = BailOuts::class;
		self::assertSame(['throw' => '', 'next' => 'afterThrow'], $this->trace($class, 'nestedThrow'));
		self::assertSame(['exit' => '', 'next' => 'afterExit'], $this->trace($class, 'nestedExit'));
		self::assertSame(['next' => 'toString:T'], $this->trace($class, 'stringConversion'));
		self::assertSame(['next' => 'count:T'], $this->trace($class, 'counted'));
		self::assertSame(['next' => 'iterator:T'], $this->trace($class, 'iterated'));
		self::assertSame(
			['next' => 'offsetExists:T, offsetGet:T, offsetSet:T, offsetUnset:T'],
			$this->trace($class, 'arrayAccess'),
		);
		self::assertSame(
			['next' => 'get:T, isset:T, opaque:unresolved:?:T,new:MagicHolder, set:T'],
			$this->trace($class, 'magicProperties'),
		);
	}

	/**
	 * @requires PHP >= 8.1
	 */
	public function testAFiberClosureRunsWhereTheFiberIsCreated(): void
	{
		self::assertSame(
			['next' => 'inFiber:T (maybe), opaque:unreadable:Fiber::__construct():'],
			$this->trace(BailOuts::class, 'fiber'),
		);
	}

	/**
	 * A callable whose body the trace reads, stored where the trace does not follow it, runs there as an arm; one stored
	 * into the traced object's own property runs where the class runs it.
	 */
	public function testAStoredCallableRunsWhereItIsStored(): void
	{
		$class = StoredCallables::class;
		self::assertSame(['next' => 'stored:T (maybe)'], $this->trace($class, 'intoAnUntrackedObject'));
		self::assertSame(['next' => 'static:T (maybe)'], $this->trace($class, 'intoAStatic'));
		self::assertSame(['next' => 'byReference:T (maybe)'], $this->trace($class, 'byReference'));
		self::assertSame(['next' => ''], $this->trace($class, 'unreadable'));
		self::assertSame(
			['next' => 'own:T (maybe)'],
			$this->trace($class, 'ownProperty'),
			'at the end of the path, not where it is stored',
		);
	}

	public function testACallableKeptForLaterRunsAtTheEndOfThePathToo(): void
	{
		$class = LaterCallables::class;
		self::assertSame(
			['next' => 'later: (maybe), later:T (maybe), opaque:unreadable:register_shutdown_function():'],
			$this->trace($class, 'handedToAnInternalFunction'),
		);
		self::assertSame(
			['next' => 'later: (maybe), later:T (maybe), opaque:unresolved:?:@unknown'],
			$this->trace($class, 'handedToAnUnknownMethod'),
		);
		self::assertSame(
			['next' => 'later: (maybe), later:T (maybe), opaque:unresolved:?:@unknown'],
			$this->trace($class, 'heldInALocal'),
		);
		self::assertSame(
			['next' => 'later: (maybe), later:T (maybe)'],
			$this->trace($class, 'handedToAMethodThatStoresIt'),
		);
		self::assertSame(['next' => 'later: (maybe), later:T (maybe)'], $this->trace($class, 'stored'));
		self::assertSame(['next' => 'later:T (maybe)'], $this->trace($class, 'storedInAnOwnProperty'));
		self::assertSame(['next' => 'later:T (maybe)'], $this->trace($class, 'storedInAnElement'));
		self::assertSame(
			['throw' => 'later: (maybe), later:T (maybe), opaque:unresolved:?:@unknown'],
			$this->trace($class, 'handedOnAPathThatThrows'),
		);
		self::assertSame(
			['next' => 'later: (maybe), later:T (maybe), opaque:unresolved:?:@unknown (maybe)'],
			$this->trace($class, 'handedOnSomePaths'),
		);
		self::assertSame(
			['next' => 'first: (maybe), first:@unknown,T (maybe), opaque:unresolved:?:@unknown'],
			$this->trace($class, 'eachMayRunAfterTheOther'),
			'the first one may run again after the second one',
		);
	}

	public function testACallableNotKeptForLaterDoesNotRunAtTheEndOfThePath(): void
	{
		$class = LaterCallables::class;
		self::assertSame(
			['next' => 'later: (maybe), opaque:unresolved:?:@unknown'],
			$this->trace($class, 'oneThatExits'),
			'no path goes on after it exits',
		);
		self::assertSame(['next' => ''], $this->trace($class, 'anEventsHandler'));
		self::assertSame(['next' => 'later: (maybe)'], $this->trace($class, 'handedToAMethodOfAHeldObjectKeepingIt'));
		self::assertSame(
			['next' => 'immediately: (maybe), opaque:unreadable:array_map():'],
			$this->trace($class, 'handedToAFunctionInvokingIt'),
		);
		self::assertSame(['next' => 'immediately:'], $this->trace($class, 'handedToAMethodInvokingIt'));
		self::assertSame(['next' => 'immediately:'], $this->trace($class, 'handedToAMethodOfAHeldObjectInvokingIt'));
		self::assertSame(
			['next' => 'opaque:unreadable:Closure::bind():@unknown'],
			$this->trace($class, 'reboundToAnotherObject'),
		);
	}

	public function testTheEffectsOfAStatementRunInPhpsOrder(): void
	{
		$class = StatementOrder::class;
		self::assertSame(['throw' => 'first'], $this->trace($class, 'aCloneAfterAnEarlierCall'));
		self::assertSame(
			['next' => 'after, first'],
			$this->trace($class, 'aCloneBeforeALaterCall'),
			'the clone runs before the call after it',
		);
		self::assertSame(['next' => 'after, first'], $this->trace($class, 'aCloneHandedToTheCall'));
		self::assertSame(
			['throw' => '', 'next' => 'after'],
			$this->trace($class, 'aCloneInAnArmNotTaken'),
			'the other arm runs on',
		);
		self::assertSame(['throw' => ''], $this->trace($class, 'anIncludeBeforeALaterCall'));
		self::assertSame(
			['next' => 'seen:T'],
			$this->trace($class, 'anAssignmentSeenByALaterOperand'),
			'a later operand reads what an earlier one assigned',
		);
		self::assertSame(
			['next' => 'seen:T'],
			$this->trace($class, 'anAssignmentInTheTakenArmOnly'),
		);
		self::assertSame(['throw' => '', 'next' => 'after'], $this->trace($class, 'aThrowInsideAnExpression'));
		self::assertSame(['exit' => '', 'next' => 'after'], $this->trace($class, 'anExitInsideAnExpression'));
	}

	/**
	 * isset() runs offsetExists() or __isset() alone; empty() and `??` read the element or property only on the paths
	 * its test held on, and the right operand of `??` runs where the test failed or the read gave null.
	 */
	public function testAPresenceTestRunsTheProtocolInPhpsOrder(): void
	{
		$class = PresenceTests::class;
		self::assertSame(['next' => 'offsetExists:T'], $this->trace($class, 'issetOfAnElement'));
		self::assertSame(['next' => 'offsetExists:T, offsetGet:T (maybe)'], $this->trace($class, 'emptyOfAnElement'));
		self::assertSame(
			['next' => 'fell (maybe), offsetExists:T, offsetGet:T (maybe)'],
			$this->trace($class, 'coalescedElement'),
		);
		self::assertSame(
			['next' => 'offsetExists:T, offsetGet:T (maybe), offsetSet:T (maybe)'],
			$this->trace($class, 'coalesceAssignedElement'),
		);
		self::assertSame(['next' => 'isset:T'], $this->trace($class, 'issetOfAProperty'));
		self::assertSame(['next' => 'get:T (maybe), isset:T'], $this->trace($class, 'emptyOfAProperty'));
		self::assertSame(['next' => 'fell (maybe), get:T (maybe), isset:T'], $this->trace($class, 'coalescedProperty'));
		self::assertSame(['next' => 'unset:T'], $this->trace($class, 'unsetProperty'));
		self::assertSame(
			['next' => 'isset:T (maybe), offsetExists:T'],
			$this->trace($class, 'issetOfTwo'),
			'the second place is tested only where the first is set',
		);
		self::assertSame(
			[
				[
					'throw' => "isset(\$known['a'])=false, offsetExists:T",
					'next' => "\$known['a'] === null=false (maybe), \$known['a'] === null=true (maybe), fell (maybe), "
						. "isset(\$known['a'])=true, offsetExists:T, offsetGet:T",
				],
				6,
			],
			$this->traceCounting($class, 'coalescedAfterASetTest'),
			'set: read; the right operand where the read gave null',
		);
		self::assertSame(
			[
				[
					'throw' => "isset(\$known['a'])=true, offsetExists:T",
					'next' => "fell, isset(\$known['a'])=false, offsetExists:T",
				],
				5,
			],
			$this->traceCounting($class, 'coalescedAfterAnUnsetTest'),
			'not set: no read, the right operand',
		);
	}

	public function testAFinallyBlockRunsOnEveryWayOutButExit(): void
	{
		self::assertSame(['next' => 'finally, tryEnd (maybe)'], $this->trace(FinallyBlocks::class, 'onReturn'));
		self::assertSame(['throw' => 'finally'], $this->trace(FinallyBlocks::class, 'onThrow'));
		self::assertSame(
			['next' => 'afterLoop, finally (maybe)'],
			$this->trace(FinallyBlocks::class, 'onBreakAndContinue'),
		);
		self::assertSame(['next' => 'finally'], $this->trace(FinallyBlocks::class, 'returnReplacesAThrow'));
		self::assertSame(['throw' => ''], $this->trace(FinallyBlocks::class, 'throwReplacesAReturn'));
		self::assertSame(['exit' => ''], $this->trace(FinallyBlocks::class, 'notOnExit'));
		self::assertSame(['next' => 'caught, finally'], $this->trace(FinallyBlocks::class, 'afterACatch'));
	}

}
