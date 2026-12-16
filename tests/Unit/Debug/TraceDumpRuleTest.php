<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug;

use OriPhpstan\Trace\Debug\TraceDump;
use OriPhpstan\Trace\Debug\TraceDumpRule;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PHPStan\Parser\Parser;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function assert;
use function implode;

/**
 * What dumpTrace() tells of a value's objects, from the neutral trace or a domain's own: origin, events, what answered
 * the calls and where knowledge was lost.
 *
 * @extends RuleTestCase<TraceDumpRule>
 */
final class TraceDumpRuleTest extends RuleTestCase
{

	private const OWN = __DIR__ . '/Fixtures/Own';

	private const NS = 'Tests\\OriPhpstan\\Trace\\Unit\\Debug\\Fixtures\\';

	protected function getRule(): Rule
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$summaries = new MethodSummaries($parser, null, [self::OWN]);
		$reflectionProvider = $this->createReflectionProvider();

		return new TraceDumpRule(new TraceDump(
			$reflectionProvider,
			$summaries,
			[self::OWN],
			[new BoxLabeller(), new BoxLabeller()],
			[new BoxDomain($reflectionProvider, $summaries, VendorBoundary::ofPaths([self::OWN]))],
		));
	}

	// phpcs:disable SlevomatCodingStandard.Files.LineLength.LineTooLong

	/**
	 * The path cloning the box is cut by the domain's TerminatingOperations, so its label() call is not shown; a box the
	 * domain's trace does not hold (a parameter, also one the domain binds by position) gets the neutral dump.
	 */
	public function testTheDumpShowsWhatTheDomainsTraceDid(): void
	{
		$this->analyse([self::OWN . '/BoxBuilding.php'], [
			[
				self::text(
					'dumpTrace($box) in the box trace:',
					'Origin: created at line 16 (' . self::NS . 'Vendor\\Box)',
					'Events:',
					'  line 17: $box->fill() [fills the box] -> modelled by the domain: ' . self::NS . 'Vendor\\Box::fill(); on every path',
					'  line 19: handed to `$this->taped($box)` -> answered by a tag of ' . self::NS . 'Own\\BoxBuilding::taped(); only when `$big`',
					'  line 22: $box->skip() -> not entered, the domain accounts for it apart: ' . self::NS . 'Vendor\\Box::skip(); on every path',
					'  line 23: handed to `$this->wrap($box)` -> entered ' . self::NS . 'Own\\BoxBuilding::wrap(); not followed (an override the trace does not read may run); on every path',
					'  line 104: $box->label(\'wrapped\') -> vendor, followed ' . self::NS . 'Vendor\\Box::label(); only on some paths (in ' . self::NS . 'Own\\BoxBuilding::wrap())',
					'Knowledge lost:',
					'  line 17: $box->fill() opens the answer: filled from a source the domain does not read; reached on every path, lost on only some of the paths from it to the dump',
					'  line 23: handed to `$this->wrap($box)`: what it does is not known; reached on every path, lost on only some of the paths from it to the dump',
					'Open at the call:',
					'  filled from a source the domain does not read',
				),
				29,
			],
			[
				self::text(
					'dumpTrace($text): not an object the trace follows (string)',
				),
				35,
			],
			[
				self::text(
					'dumpTrace(new self()):',
					'Origin: created at line 36 (' . self::NS . 'Own\\BoxBuilding)',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				36,
			],
			[
				self::text(
					'dumpTrace($given):',
					'Origin: arrived as parameter #1 $given of ' . self::NS . 'Own\\BoxBuilding::notTraced()',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				37,
			],
			[
				self::text(
					'dumpTrace($box) in the box trace:',
					'Origin: created at line 43 (' . self::NS . 'Vendor\\Box); or an object of unknown origin',
					'Events:',
					'  line 44: $box->undeclared() -> answered by the domain, undeclared by ' . self::NS . 'Vendor\\Box; on every path',
					'  line 45: $box->onFill() -> not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); on every path',
					'  line 46: handed to `unknownFunction($box)` -> not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); on every path',
					'  line 47: $box->__get(\'magic\') -> vendor, followed ' . self::NS . 'Vendor\\Box::__get(); on every path',
					'  line 49: $box->label($item) -> vendor, followed ' . self::NS . 'Vendor\\Box::label(); only in a loop (body at line 49), zero or more times',
					'  line 54: $box->leak($early) -> vendor, followed ' . self::NS . 'Vendor\\Box::leak(); on every path',
					'  line 55: $box->list() -> vendor, followed ' . self::NS . 'Vendor\\Box::list(); on every path',
					'  line 56: $box->label($listed) -> vendor, followed ' . self::NS . 'Vendor\\Box::label(); only in a loop (body at line 56), zero or more times',
					'  line 59: handed to `(new BoxBuilding())->notTraced($box)` -> not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); on every path',
					'  line 61: $box->fill($this) [fills the box] -> modelled by the domain: ' . self::NS . 'Vendor\\Box::fill(); on every path',
					'  line 70: stored into `$wrapper->box`; on every path',
					'  line 71: $box->fill($wrapper) [fills the box] -> modelled by the domain: ' . self::NS . 'Vendor\\Box::fill(); on every path',
					'  line 72: handed to `$this->ends($box, $early)` -> entered ' . self::NS . 'Own\\BoxBuilding::ends(); on every path',
					'Knowledge lost:',
					'  line 45: $box->onFill(): what it does is not known; on every path',
					'  line 46: handed to `unknownFunction($box)`: what it does is not known; on every path',
					'  line 54: handed to `unreadVendorFunction($this)`, not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); only on some paths',
					'  line 59: handed to `(new BoxBuilding())->notTraced($box)`: what it does is not known; on every path',
					'  line 61: $box->fill($this) opens the answer: filled from a source the domain does not read; reached on every path, lost on only some of the paths from it to the dump',
					'  line 40: left the trace\'s sight from ' . self::NS . 'Own\\BoxBuilding::more() (returned outside or handed to a modelled call); on every path',
					'  line 73: exposed to code the trace does not read: `include __DIR__ . \'/missing.php\';`; on every path',
					'Open at the call:',
					'  filled from a source the domain does not read',
				),
				74,
			],
			[
				self::text(
					'dumpTrace($filled) in the box trace:',
					'Origin: returned by `$box->fill($this)` at line 61, as the domain answers it; or an object of unknown origin',
					'Events: none',
					'Knowledge lost:',
					'  line 73: exposed to code the trace does not read: `include __DIR__ . \'/missing.php\';`; on every path',
					'Open at the call: no',
				),
				75,
			],
			[
				self::text(
					'dumpTrace($given):',
					'Origin: arrived as parameter #1 $given of ' . self::NS . 'Own\\BoxBuilding::bound()',
					'Events:',
					'  line 82: $given->label(\'bound\') -> vendor, not read by the dump: ' . self::NS . 'Vendor\\Box::label(); on every path',
					'Knowledge lost: nowhere',
				),
				83,
			],
			[
				self::text(
					'dumpTrace($box) in the box trace:',
					'Origin: created at line 109 (' . self::NS . 'Vendor\\Box)',
					'Events:',
					'  line 110: handed to `$contract->handle($box)` -> not followed (its body cannot be read; an override the trace does not read may run); on every path',
					'Knowledge lost:',
					'  line 110: handed to `$contract->handle($box)`: what it does is not known; on every path',
					'Open at the call: no',
				),
				111,
			],
			[
				self::text(
					'dumpTrace($box) in the box trace:',
					'Origin: created at line 116 (' . self::NS . 'Vendor\\Box)',
					'Events:',
					'  line 117: handed to `$contract->pass($box)` -> not followed (its body cannot be read); on every path',
					'  line 117: handed to `$contract->pass($box)->handle($box)` -> not followed (its body cannot be read; an override the trace does not read may run); on every path',
					'Knowledge lost:',
					'  line 117: handed to `$contract->pass($box)`: what it does is not known; on every path',
					'  line 117: handed to `$contract->pass($box)->handle($box)`: what it does is not known; on every path',
					'Open at the call: no',
				),
				118,
			],
			[
				self::text(
					'dumpTrace($box) in the box trace:',
					'Origin: created at line 123 (' . self::NS . 'Vendor\\Box)',
					'Events:',
					'  line 124: handed to `$contract->pass($box)` -> not followed (its body cannot be read); on every path',
					'  line 124: handed to `$contract->pass($box)->pass($box)` -> not followed (its body cannot be read); on every path',
					'Knowledge lost:',
					'  line 124: handed to `$contract->pass($box)`: what it does is not known; on every path',
					'  line 124: handed to `$contract->pass($box)->pass($box)`: what it does is not known; on every path',
					'Open at the call: no',
				),
				125,
			],
		]);
	}

	/**
	 * An object the domain names by an id of its own, with no object of the dumped class the core knows: the dump follows
	 * it, and a call on it the domain resolves no receiver for is not followed but labelled as a call of the dumped class.
	 */
	public function testAnObjectTheDomainNamesByItsOwnIdIsFollowed(): void
	{
		$this->analyse([self::OWN . '/Shelving.php'], [
			[
				self::text(
					'dumpTrace($shelf) in the box trace:',
					'Origin: named by the domain for `$this->shelf` at line 20',
					'Events:',
					'  line 21: $shelf->shelve() [puts the box on a shelf] -> not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); on every path',
					'Knowledge lost:',
					'  line 21: $shelf->shelve(): what it does is not known; on every path',
					'Open at the call: no',
				),
				22,
			],
		]);
	}

	/**
	 * A fluent builder no domain traces: each call with the paths it is on, a call made in a helper, a value of a
	 * parameter, of a property, a call the trace does not follow, stores, writes and an include.
	 */
	public function testTheNeutralTraceShowsTheCallsOfABuilderWithTheirCertainty(): void
	{
		$this->analyse([self::OWN . '/QueryBuilding.php'], [
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: created at line 17 (' . self::NS . 'Own\\QueryBuilder)',
					'Events:',
					'  line 18: $qb->select(\'a\') -> entered ' . self::NS . 'Own\\QueryBuilder::select(); on every path',
					'  line 20: $qb->where(\'x\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); only when `$onlyActive`',
					'  line 24: $qb->orderBy($column) -> entered ' . self::NS . 'Own\\QueryBuilder::orderBy(); only in a loop (body at line 24), zero or more times',
					'Knowledge lost: nowhere',
				),
				27,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: arrived as parameter #1 $qb of ' . self::NS . 'Own\\QueryBuilding::arrived()',
					'Events:',
					'  line 34: handed to `$this->filter($qb, $flag)` -> entered ' . self::NS . 'Own\\QueryBuilding::filter(); on every path',
					'  line 65: $qb->where(\'flagged\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); only when `$flag` (in ' . self::NS . 'Own\\QueryBuilding::filter())',
					'  line 67: $qb->orderBy(\'b\') -> entered ' . self::NS . 'Own\\QueryBuilder::orderBy(); only when not `$flag` (in ' . self::NS . 'Own\\QueryBuilding::filter())',
					'  line 35: handed to `unknownFunction($qb)` -> not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); on every path',
					'Knowledge lost:',
					'  line 35: handed to `unknownFunction($qb)`: what it does is not known; on every path',
				),
				36,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: read from property ' . self::NS . 'Own\\QueryBuilding::$stored, what was stored there before is not traced',
					'Events:',
					'  line 42: $qb->where(\'stored\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path',
					'Knowledge lost: nowhere',
				),
				43,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: created at line 52 (' . self::NS . 'Own\\QueryBuilder); or an object of unknown origin',
					'Events:',
					'  line 58: $qb->select(\'b\') -> not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); on every path',
					'Knowledge lost:',
					'  line 58: $qb->select(\'b\'): what it does is not known; on every path',
				),
				59,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: created at line 73 (' . self::NS . 'Own\\QueryBuilder); or an object of unknown origin',
					'Events:',
					'  line 74: stored into `$this->stored`; on every path',
					'  line 75: writes `$qb->tags[]`; on every path',
					'  line 76: handed to `self::helper($qb)` -> entered ' . self::NS . 'Own\\QueryBuilding::helper(); on every path',
					'Knowledge lost:',
					'  line 77: exposed to code the trace does not read: `include __DIR__ . \'/missing.php\';`; on every path',
				),
				78,
			],
		]);
	}

	/**
	 * Where the neutral trace finds an object: a vendor call's return it does not read, a property, \$this; the arms and
	 * loops an event is inside, a helper in another file, and a dump no path reaches.
	 */
	public function testTheNeutralTraceShowsWhereAnObjectCameFrom(): void
	{
		require_once __DIR__ . '/Fixtures/Vendor/functions.php';
		require_once __DIR__ . '/Fixtures/Own/functions.php';
		$this->analyse([self::OWN . '/NeutralBuilding.php'], [
			[
				self::text(
					'dumpTrace($box):',
					'Origin: arrived as parameter #1 $box of ' . self::NS . 'Own\\NeutralBuilding::vendor()',
					'Events:',
					'  line 22: $box->fill() [fills the box] -> vendor, not read by the dump: ' . self::NS . 'Vendor\\Box::fill(); on every path',
					'Knowledge lost: nowhere',
				),
				23,
			],
			[
				self::text(
					'dumpTrace($this):',
					'Origin: the object the trace runs on ($this of ' . self::NS . 'Own\\NeutralBuilding)',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				29,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: returned by `$factory->create()` at line 38, whose body the trace did not read',
					'Events:',
					'  line 46: $qb->where(\'always\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (when `true`)',
					'  line 54: $qb->where(\'one\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); only when `$kind == 1`',
					'  line 51: $qb->where(\'default\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); only when not `$kind == 1`',
					'  line 59: $qb->orderBy(\'leaf\') -> entered ' . self::NS . 'Own\\QueryBuilder::orderBy(); only in a loop (body at line 58), zero or more times',
					'  line 64: $qb->orderBy(\'nested\') -> entered ' . self::NS . 'Own\\QueryBuilder::orderBy(); only in a loop (body at line 63), in a loop (body at line 64), zero or more times',
					'  line 70: $qb->orderBy(\'branch\') -> entered ' . self::NS . 'Own\\QueryBuilder::orderBy(); only in a loop (body at line 69), when `$kind === 2`, zero or more times',
					'  line 74: handed to `QueryHelper::narrow($qb)` -> entered ' . self::NS . 'Own\\QueryHelper::narrow(); on every path',
					'  QueryHelper.php:12: $qb->where(\'helper\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\QueryHelper::narrow())',
					'  line 76: handed to `QueryHelper::narrowAll($qb, \'extra\')` -> entered ' . self::NS . 'Own\\QueryHelper::narrowAll(); not followed (an argument is not bound to a parameter the body traces); on every path',
					'  QueryHelper.php:20: $qb->where(\'helper\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\QueryHelper::narrowAll())',
					'  line 77: handed to `narrowQuery($qb)` -> entered ' . self::NS . 'Own\\narrowQuery(); on every path',
					'  functions.php:7: $qb->where(\'function\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\narrowQuery())',
					'  line 80: $qb->orderBy(\'while\') -> entered ' . self::NS . 'Own\\QueryBuilder::orderBy(); only in a loop (body at line 79), in a loop (body at line 80), zero or more times',
					'  line 84: handed to `$this->contract->apply($qb)` -> not followed (its body cannot be read); on every path',
					'  line 85: handed to `self::generate($qb)` -> not followed (its body runs later, if at all); on every path',
					'Knowledge lost:',
					'  line 84: handed to `$this->contract->apply($qb)`: what it does is not known; on every path',
					'  line 85: handed to `self::generate($qb)`: what it does is not known; on every path',
				),
				90,
			],
			[
				self::text(
					'dumpTrace($other):',
					'Origin: returned by `QueryFactory::make()` at line 40, whose body the trace did not read',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				91,
			],
			[
				self::text(
					'dumpTrace($made):',
					'Origin: returned by `makeQuery()` at line 41, whose body the trace did not read',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				92,
			],
			[
				self::text(
					'dumpTrace($own):',
					'Origin: created at line 155 (' . self::NS . 'Own\\QueryBuilder)',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				93,
			],
			[
				self::text(
					'dumpTrace($list[0]):',
					'Origin: unknown origin: the trace holds no object it follows for the value here',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				94,
			],
			[
				self::text(
					'dumpTrace($ghost):',
					'Origin: unknown origin: the trace holds no object it follows for the value here',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				95,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'no path of the trace reaches the call',
				),
				109,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: created at line 116 (' . self::NS . 'Own\\QueryBuilder)',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				117,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: created at line 130 (' . self::NS . 'Own\\QueryBuilder)',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				131,
			],
		]);
	}

	/**
	 * A receiver whose objects are of more than one class is resolved by its declared type, a call on an unknown $this by
	 * the class of the body; a dump without a value tells nothing.
	 */
	public function testReceiversTheTraceHoldsNoSingleClassOfAreResolvedByTheirType(): void
	{
		$this->analyse([self::OWN . '/ReceiverBuilding.php'], [
			[
				self::text(
					'dumpTrace($holder->query):',
					'Origin: created at line 17 (' . self::NS . 'Own\\QueryBuilder)',
					'Events:',
					'  line 17: stored into `$holder->query`; only when not `$box`',
					'  line 20: handed to `$holder->run()` -> entered ' . self::NS . 'Own\\QueryHolder::run(); on every path',
					'  QueryHolder.php:12: $this->query->where(\'held\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\QueryHolder::run())',
					'Knowledge lost: nowhere',
				),
				21,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: returned by `$runner->run()` at line 26, whose body the trace did not read',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				27,
			],
		]);
	}

	/** Each unread call of a chain returns an object of its own, though every call of the chain starts where the chain does. */
	public function testEachUnreadCallOfAChainReturnsItsOwnObject(): void
	{
		$this->analyse([self::OWN . '/ChainedReturns.php'], [
			[
				self::text(
					'dumpTrace($again):',
					'Origin: returned by `$factory->again()->again()` at line 13, whose body the trace did not read',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				14,
			],
			[
				self::text(
					'dumpTrace($inner):',
					'Origin: returned by `$factory->again()` at line 19, whose body the trace did not read',
					'Events:',
					'  line 19: ($inner = $factory->again())->again() -> vendor, not read by the dump: '
						. self::NS . 'Vendor\\QueryFactory::again(); on every path',
					'Knowledge lost: nowhere',
				),
				20,
			],
			[
				self::text(
					'dumpTrace($outer):',
					'Origin: returned by `($inner = $factory->again())->again()` at line 19, whose body the trace did not read',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				21,
			],
		]);
	}

	/** A script that jumps is not traced, so no path reaches its dump. */
	public function testAScriptThatJumpsIsNotTraced(): void
	{
		$this->analyse([self::OWN . '/neutral-goto.php'], [
			[
				self::text(
					'dumpTrace($qb):',
					'no path of the trace reaches the call',
				),
				11,
			],
		]);
	}

	/** A body outside the first-party paths is not read. */
	public function testADumpInAVendorBodyIsNotTraced(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/Vendor/VendorBuilding.php'], [
			[
				self::text(
					'dumpTrace(new ArrayObject()): the trace cannot read the body holding the call',
				),
				13,
			],
		]);
	}

	/** A script's top level, and a function, which binds no parameter. */
	public function testAScriptAndAFunctionAreTraced(): void
	{
		$this->analyse([self::OWN . '/neutral-script.php'], [
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: created at line 7 (' . self::NS . 'Own\\QueryBuilder)',
					'Events:',
					'  line 8: $qb->select(\'script\') -> entered ' . self::NS . 'Own\\QueryBuilder::select(); on every path',
					'  line 9: handed to `narrowed($qb)` -> not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); on every path',
					'Knowledge lost:',
					'  line 9: handed to `narrowed($qb)`: what it does is not known; on every path',
				),
				10,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: created at line 7 (' . self::NS . 'Own\\QueryBuilder)',
					'Events:',
					'  line 8: $qb->select(\'script\') -> entered ' . self::NS . 'Own\\QueryBuilder::select(); on every path',
					'  line 9: handed to `narrowed($qb)` -> not followed (the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class); on every path',
					'  line 11: $qb->orderBy(\'script\') -> entered ' . self::NS . 'Own\\QueryBuilder::orderBy(); on every path',
					'Knowledge lost:',
					'  line 9: handed to `narrowed($qb)`: what it does is not known; on every path',
				),
				12,
			],
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: unknown origin: the trace holds no object it follows for the value here',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				17,
			],
		]);
	}

	/**
	 * A later round of a loop finds the reason at the loop's entry already: the step of the round that opened it is
	 * named once.
	 */
	public function testALoopNamesTheStepThatOpenedTheAnswer(): void
	{
		$this->analyse([self::OWN . '/BoxLoop.php'], [
			[
				self::text(
					'dumpTrace($box) in the box trace:',
					'Origin: created at line 16 (' . self::NS . 'Vendor\\Box)',
					'Events:',
					'  line 18: $box->label(\'round\') -> vendor, followed ' . self::NS . 'Vendor\\Box::label(); only in a loop (body at line 18), zero or more times',
					'  line 19: $box->fill() [fills the box] -> modelled by the domain: ' . self::NS . 'Vendor\\Box::fill(); only in a loop (body at line 18), zero or more times',
					'Knowledge lost:',
					'  line 19: $box->fill() opens the answer: filled from a source the domain does not read; only in a loop (body at line 18), zero or more times',
					'Open at the call:',
					'  filled from a source the domain does not read',
				),
				22,
			],
		]);
	}

	public function testATraceSpendingItsBudgetSaysSo(): void
	{
		$this->analyse([self::OWN . '/SpendingBuilder.php'], [
			[
				self::text(
					'dumpTrace($qb):',
					'Origin: created at line 14 (' . self::NS . 'Own\\QueryBuilder)',
					'Events:',
					'  line 15: $qb->select(\'a\') -> entered ' . self::NS . 'Own\\QueryBuilder::select(); on every path',
					'  line 16: handed to `$this->first($qb)` -> entered ' . self::NS . 'Own\\SpendingBuilder::first(); on every path',
					'  line 61: handed to `$this->second($qb)` -> entered ' . self::NS . 'Own\\SpendingBuilder::second(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::first())',
					'  line 81: $qb->where(\'a\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 82: $qb->where(\'b\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 83: $qb->where(\'c\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 84: $qb->where(\'d\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 85: $qb->where(\'e\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 86: $qb->where(\'f\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 87: $qb->where(\'g\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 88: $qb->where(\'h\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 89: $qb->where(\'i\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 90: $qb->where(\'j\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 91: $qb->where(\'k\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 92: $qb->where(\'l\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 93: $qb->where(\'m\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 94: $qb->where(\'n\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 95: $qb->where(\'o\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 96: $qb->where(\'p\') -> entered ' . self::NS . 'Own\\QueryBuilder::where(); not followed (the depth or the budget of the trace is spent); on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 62: handed to `$this->second($qb)` -> entered ' . self::NS . 'Own\\SpendingBuilder::second(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::first())',
					'  … 30 more',
					'Knowledge lost:',
					'  line 96: $qb->where(\'p\'): what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::second())',
					'  line 31: handed to `$this->first($qb)`: what it does is not known; on every path',
					'  line 32: $qb->orderBy(\'last\'): what it does is not known; on every path',
					'  the trace spent its budget (the trace entered 4096 bodies): no call past it was followed',
				),
				33,
			],
			[
				self::text(
					'dumpTrace($box) in the box trace:',
					'Origin: created at line 38 (' . self::NS . 'Vendor\\Box)',
					'Events:',
					'  line 39: handed to `$this->boxFirst($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxFirst(); on every path',
					'  line 101: handed to `$this->boxSecond($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxSecond(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 121: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 141: $box->label(\'third\') -> vendor, followed ' . self::NS . 'Vendor\\Box::label(); not followed (the depth or the budget of the trace is spent); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxThird())',
					'  line 122: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 123: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 124: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 125: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 126: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 127: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 128: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 129: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 130: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 131: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 132: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 133: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 134: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 135: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 136: handed to `$this->boxThird($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxThird(); not followed (the depth or the budget of the trace is spent); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 102: handed to `$this->boxSecond($box)` -> entered ' . self::NS . 'Own\\SpendingBuilder::boxSecond(); on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  … 30 more',
					'Knowledge lost:',
					'  line 141: $box->label(\'third\'): what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxThird())',
					'  line 136: handed to `$this->boxThird($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxSecond())',
					'  line 103: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 104: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 105: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 106: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 107: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 108: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 109: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 110: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 111: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 112: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 113: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 114: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 115: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 116: handed to `$this->boxSecond($box)`: what it does is not known; on every path (in ' . self::NS . 'Own\\SpendingBuilder::boxFirst())',
					'  line 53: handed to `$this->boxFirst($box)`: what it does is not known; on every path',
					'  line 54: handed to `$this->boxFirst($box)`: what it does is not known; on every path',
					'  line 55: $box->label(\'last\'): what it does is not known; on every path',
					'  the trace spent its budget (the trace entered 4096 bodies): no call past it was followed',
					'Open at the call: no',
				),
				56,
			],
		]);
	}

	// phpcs:enable

	private static function text(string ...$lines): string
	{
		return implode("\n", $lines);
	}

}
