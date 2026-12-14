<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Ir\Assignment;
use OriPhpstan\Trace\Ir\Branch;
use OriPhpstan\Trace\Ir\CallSite;
use OriPhpstan\Trace\Ir\Jump;
use OriPhpstan\Trace\Ir\Leaf;
use OriPhpstan\Trace\Ir\Loop;
use OriPhpstan\Trace\Ir\MagicCall;
use OriPhpstan\Trace\Ir\Node;
use OriPhpstan\Trace\Ir\Operation;
use OriPhpstan\Trace\Ir\PropertyAccess;
use OriPhpstan\Trace\Ir\TryNode;
use OriPhpstan\Trace\Summary\MethodSummary;
use OriPhpstan\Trace\Summary\SummaryBuilder;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function array_map;
use function implode;
use function str_repeat;
use function strlen;
use function substr;

final class SummaryBuilderTest extends BaseTestCase
{

	public function testStatementsAndCallsKeepSourceOrder(): void
	{
		self::assertSame(
			[
				'call $this->a()',
				'leaf $x = $this->a();',
				'call $this->b()',
				'call $this->c($this->b())',
				'leaf $this->c($this->b());',
			],
			self::program('$x = $this->a(); $this->c($this->b());'),
		);
	}

	public function testIfElseifElseArmsCarryTheirConditions(): void
	{
		self::assertSame(
			[
				'call $this->cond()',
				'leaf $this->cond();',
				'branch if',
				'  arm $this->cond()',
				'    leaf $a = 1;',
				'  arm $this->other()',
				'    test call $this->other()',
				'    test leaf $this->other();',
				'    leaf $b = 1;',
				'  arm else',
				'    leaf $c = 1;',
				'leaf $x;',
				'branch if',
				'  arm $x',
				'  arm else',
			],
			self::program(
				'if ($this->cond()) { $a = 1; } elseif ($this->other()) { $b = 1; } else { $c = 1; } if ($x) {}',
			),
		);
	}

	public function testSwitchCasesFallThroughUntilABreak(): void
	{
		self::assertSame(
			[
				'leaf $x;',
				'branch switch',
				'  arm $x == 1 (falls through)',
				'    leaf $a = 1;',
				'  arm $x == 2',
				'    leaf $b = 1;',
				'    jump break 1',
				'  arm else',
				'    leaf $c = 1;',
			],
			self::program('switch ($x) { case 1: $a = 1; case 2: $b = 1; break; default: $c = 1; }'),
		);
		self::assertSame(
			['leaf $x;', 'branch switch', '  arm $x == 1', '    leaf return;', '    jump return 1', '  arm else'],
			self::program('switch ($x) { case 1: return; }'),
		);
	}

	/** A foreach header runs the iterator methods of an object it iterates, when its class declares them. */
	public function testLoopsRunZeroOrMoreTimesAndDoAtLeastOnce(): void
	{
		self::assertSame(
			[
				'call $this->items()',
				'magic $this->items()->getIterator()',
				'magic $this->items()->rewind()',
				'magic $this->items()->valid()',
				'branch expression',
				'  arm else',
				'    magic $this->items()->current()',
				'    magic $this->items()->key()',
				'    magic $this->items()->next()',
				'  arm else',
				'leaf $this->items();',
				'loop',
				'  leaf $a = 1;',
				'  jump continue 2',
				'leaf $x;',
				'loop',
				'  leaf $b = 1;',
				'  step leaf $x;',
				'loop at least once',
				'  leaf $c = 1;',
				'  step call $this->more()',
				'  step leaf $this->more();',
				'call $this->init()',
				'leaf $this->init();',
				'call $this->check()',
				'leaf $this->check();',
				'leaf $i < 1;',
				'loop',
				'  leaf $d = 1;',
				'  step call $this->step()',
				'  step call $this->check()',
				'  step leaf $this->check();',
				'  step leaf $i < 1;',
				'loop',
				'  jump break 1',
			],
			self::program(
				'foreach ($this->items() as $i) { $a = 1; continue 2; } while ($x) { $b = 1; }'
				. ' do { $c = 1; } while ($this->more());'
				. ' for ($this->init(); $this->check(), $i < 1; $this->step()) { $d = 1; } for (;;) { break; }',
			),
			'the condition is evaluated before a while or for loop and again after each run, a do loop\'s only after',
		);
	}

	public function testTryBodiesCatchesAndFinallyAreKept(): void
	{
		self::assertSame(
			[
				'try',
				'  leaf $a = 1;',
				'catch',
				'  leaf $b = 1;',
				'  leaf throw $e;',
				'  jump throw 1',
				'finally',
				'  leaf $c = 1;',
			],
			self::program('try { $a = 1; } catch (\Exception $e) { $b = 1; throw $e; } finally { $c = 1; }'),
		);
	}

	public function testExitPointsEndTheProgramFlow(): void
	{
		self::assertSame(
			['leaf return 1;', 'jump return 1', 'leaf exit;', 'jump exit 1'],
			self::program('return 1; exit;'),
		);
	}

	/**
	 * A match arm runs when the subject is identical to one of its conditions, which only the paths no earlier arm took
	 * test; a match without default throws when no arm is taken.
	 */
	public function testOperandsThatMayNotRunAreBranches(): void
	{
		self::assertSame(
			[
				'call $this->a()',
				'branch expression',
				'  arm else',
				'    call $this->b()',
				'  arm else',
				'branch expression',
				'  arm else',
				'    call $this->c()',
				'  arm else',
				'    call $this->d()',
				'leaf $this->a() && $this->b() ? $this->c() : $this->d();',
				'call $this->e()',
				'branch match',
				'  arm $this->e() === 1',
				'    call $this->f()',
				'  arm else',
				'    jump throw 1',
				'leaf $x = match ($this->e()) {' . "\n" . '    1 => $this->f(),' . "\n" . '};',
			],
			self::program(
				'$this->a() && $this->b() ? $this->c() : $this->d(); $x = match ($this->e()) { 1 => $this->f() };',
			),
		);
	}

	/**
	 * A nullsafe call runs only when its receiver is not null, and so does a call a nullsafe operator in its chain may
	 * cut short; the arm says so for the hooks to decide.
	 */
	public function testNullsafeCallsMayNotRun(): void
	{
		self::assertSame(
			[
				'call $this->a()',
				'branch expression',
				'  arm $this->a() !== null',
				'    call $this->b()',
				'    call $this->a()?->c($this->b())',
				'  arm else',
				'leaf $this->a()?->c($this->b());',
				'read $p?->q',
				'branch expression',
				'  arm else',
				'    call $p?->q->d()',
				'  arm else',
				'leaf $p?->q->d();',
			],
			self::program('$this->a()?->c($this->b()); $p?->q->d();'),
		);
	}

	public function testClosuresAreSummarisedApartAndTheirCallsStillListed(): void
	{
		$summary = self::summary(
			'$f = function () { $this->inside(); }; $g = fn () => $this->arrow(); $this->outside();',
		);

		self::assertSame(
			[
				'leaf $f = function () {' . "\n" . '    $this->inside();' . "\n" . '};',
				'leaf $g = fn() => $this->arrow();',
				'call $this->outside()',
				'leaf $this->outside();',
			],
			self::render($summary->getProgram(), 0),
		);
		self::assertCount(2, $summary->getClosures());
		self::assertSame(
			['inside', 'arrow', 'outside'],
			array_map(
				static fn ($call): string => $call->name instanceof Identifier ? $call->name->toString() : '?',
				$summary->getAllCalls(),
			),
		);
		self::assertSame(
			['call $this->inside()', 'leaf $this->inside();'],
			self::render(SummaryBuilder::build($summary->getClosures()[0])->getProgram(), 0),
		);
	}

	public function testTheEffectsOfAStatementRunInPhpsOrder(): void
	{
		self::assertSame(
			[
				'operation clone $this',
				'call $this->detach()',
				'leaf split [clone $this, $this->detach()];',
				'operation clone $this',
				'call $this->keep(clone $this)',
				'leaf split $this->keep(clone $this);',
				'call $this->make()',
				'assign $a = $this->make()',
				'call $a->run()',
				'call $this->pair($a = $this->make(), $a->run())',
				'leaf split $this->pair($a = $this->make(), $a->run());',
			],
			self::program(
				'[clone $this, $this->detach()]; $this->keep(clone $this); $this->pair($a = $this->make(), $a->run());',
			),
		);
	}

	public function testAStatementWhoseEffectsComeLastIsNotSplit(): void
	{
		self::assertSame(
			[
				'read $this->form',
				'leaf $x = clone $this->form;',
				'call $this->make()',
				'leaf $a = $b = $this->make();',
				'call $this->a()',
				'leaf $this->a() + include \'a.php\';',
			],
			self::program('$x = clone $this->form; $a = $b = $this->make(); $this->a() + include \'a.php\';'),
		);
	}

	public function testAnOperationOrAnAssignmentInAnArmRunsOnlyThere(): void
	{
		self::assertSame(
			[
				'leaf $c;',
				'branch if',
				'  arm $c',
				'  arm else',
				'branch expression',
				'  arm else',
				'    operation include \'a.php\'',
				'  arm else',
				'leaf split $x = $c ? include \'a.php\' : null;',
				'call $this->find()',
				'assign $f = $this->find()',
				'branch expression',
				'  arm else',
				'    call $f->ok()',
				'  arm else',
				'leaf split ($f = $this->find()) && $f->ok();',
				'branch if',
				'  arm ($f = $this->find()) && $f->ok()',
				'  arm else',
			],
			self::program('if ($c) {} $x = $c ? include \'a.php\' : null; if (($f = $this->find()) && $f->ok()) {}'),
		);
	}

	public function testAThrowOrExitInsideAnExpressionEndsItsPath(): void
	{
		self::assertSame(
			[
				'branch expression',
				'  arm else',
				'    call new \\LogicException()',
				'    jump throw 1',
				'  arm else',
				'leaf $y = $x ?? throw new \\LogicException();',
				'call $this->ok()',
				'branch expression',
				'  arm else',
				'    jump exit 1',
				'  arm else',
				'leaf $this->ok() or exit;',
				'call new \\LogicException()',
				'leaf throw new \\LogicException();',
				'jump throw 1',
			],
			self::program(
				'$y = $x ?? throw new \\LogicException(); $this->ok() or exit; throw new \\LogicException();',
			),
		);
	}

	public function testAWrittenContainerIsFetchedAfterTheAssignedValue(): void
	{
		self::assertSame(
			[
				'call $this->i()',
				'call $this->k()',
				'call $this->j()',
				'magic $o->offsetGet($this->i())',
				'magic $o[$this->i()]->offsetSet($this->k(), $this->j())',
				'leaf $o[$this->i()][$this->k()] = $this->j();',
				'call $this->j()',
				'read $o->a',
				'write $o->a->b',
				'leaf $o->a->b = $this->j();',
				'call $this->i()',
				'call $this->j()',
				'magic $o->offsetGet($this->i())',
				'magic $this->j()->__toString()',
				'magic $o->offsetSet($this->i(), null)',
				'leaf $o[$this->i()] .= $this->j();',
				'call $this->rhs()',
				'call $this->i()',
				'magic $o->offsetSet($this->i(), null)',
				'write $this->p',
				'leaf [$o[$this->i()], $this->p] = $this->rhs();',
			],
			self::program(
				'$o[$this->i()][$this->k()] = $this->j(); $o->a->b = $this->j(); $o[$this->i()] .= $this->j();'
				. ' [$o[$this->i()], $this->p] = $this->rhs();',
			),
		);
	}

	public function testEachPartOfAnInterpolatedStringIsConvertedBeforeTheNext(): void
	{
		self::assertSame(
			[
				'magic $a->__toString()',
				'call $this->m()',
				'magic $this->m()->__toString()',
				'leaf "{$a}{$this->m()}";',
			],
			self::program('"{$a}{$this->m()}";'),
		);
	}

	/**
	 * The operands of a tested place first, then each container's test (offsetExists(), a property's isset test) and,
	 * on the arm where it holds, the read of the element; isset() does not read its place, empty() and `??` do.
	 */
	public function testAPresenceTestReadsOnlyOnTheArmItsTestHolds(): void
	{
		self::assertSame(
			[
				'call $this->i()',
				'call $this->k()',
				'magic $o->offsetExists($this->i())',
				'branch expression',
				'  arm else on isset($o[$this->i()]) true',
				'    magic $o->offsetGet($this->i())',
				'    magic $o[$this->i()]->offsetExists($this->k())',
				'  arm else on isset($o[$this->i()]) false',
				'leaf $x = isset($o[$this->i()][$this->k()]);',
				'isset $o->p',
				'branch expression',
				'  arm else on isset($o->p) true',
				'    readSet $o->p',
				'  arm else on isset($o->p) false',
				'leaf $y = empty($o->p);',
				'magic $o->offsetExists($i)',
				'branch expression',
				'  arm else on isset($o[$i]) true',
				'    magic $o->offsetGet($i)',
				'  arm else on isset($o[$i]) false',
				'branch expression',
				'  arm else on !isset($o[$i]) || $o[$i] === null true',
				'    call $this->x()',
				'  arm else on !isset($o[$i]) || $o[$i] === null false',
				'leaf $z = $o[$i] ?? $this->x();',
				'branch expression',
				'  arm else on !isset($v) true',
				'    call $this->x()',
				'  arm else on !isset($v) false',
				'leaf $w = $v ?? $this->x();',
			],
			self::program(
				'$x = isset($o[$this->i()][$this->k()]); $y = empty($o->p); $z = $o[$i] ?? $this->x();'
				. ' $w = $v ?? $this->x();',
				true,
			),
		);
	}

	public function testIssetOfSeveralCoalesceAssignmentAndUnsetRunInPhpsOrder(): void
	{
		self::assertSame(
			[
				'branch expression',
				'  arm else on isset($a) true',
				'    magic $b->offsetExists($i)',
				'  arm else on isset($a) false',
				'leaf isset($a, $b[$i]);',
				'magic $o->offsetExists($i)',
				'branch expression',
				'  arm else on isset($o[$i]) true',
				'    magic $o->offsetGet($i)',
				'    magic $o[$i]->offsetExists($k)',
				'    branch expression',
				'      arm else on isset($o[$i][$k]) true',
				'        magic $o[$i]->offsetGet($k)',
				'      arm else on isset($o[$i][$k]) false',
				'  arm else on isset($o[$i]) false',
				'branch expression',
				'  arm else on !isset($o[$i][$k]) || $o[$i][$k] === null true',
				'    call $this->x()',
				'    magic $o->offsetGet($i)',
				'    magic $o[$i]->offsetSet($k, $this->x())',
				'  arm else on !isset($o[$i][$k]) || $o[$i][$k] === null false',
				'leaf $o[$i][$k] ??= $this->x();',
				'read $o->a',
				'unset $o->a->b',
				'call $this->k()',
				'magic $o->offsetGet($i)',
				'magic $o[$i]->offsetUnset($this->k())',
				'leaf unset($o->a->b, $o[$i][$this->k()]);',
				'branch expression',
				'  arm else on !isset($_GET[\'a\'][\'b\']) true',
				'  arm else on !isset($_GET[\'a\'][\'b\']) false',
				'leaf $_GET[\'a\'][\'b\'] ?? 1;',
			],
			self::program(
				'isset($a, $b[$i]); $o[$i][$k] ??= $this->x(); unset($o->a->b, $o[$i][$this->k()]);'
				. ' $_GET[\'a\'][\'b\'] ?? 1;',
				true,
			),
		);
	}

	public function testLeavesFlattenWithTheirConditionality(): void
	{
		$leaves = self::summary(
			'$a = 1; if ($x) { $b = 1; } try { $c = 1; } catch (\Exception $e) { $d = 1; } finally { $e = 1; }'
			. ' foreach ($l as $i) { $f = 1; } { $g = 1; }',
		)->getLeaves();

		self::assertSame(
			[
				'$a = 1; no',
				'$x; no',
				'$b = 1; yes',
				'$c = 1; no',
				'$d = 1; yes',
				'$e = 1; no',
				'$l; no',
				'$f = 1; yes',
				'$g = 1; no',
			],
			array_map(
				static fn (array $leaf): string => (new Standard())->prettyPrint(
					[$leaf[0]],
				) . ($leaf[1] ? ' yes' : ' no'),
				$leaves,
			),
		);
	}

	/**
	 * @return list<string>
	 */
	private static function program(string $body, bool $outcomes = false): array
	{
		return self::render(self::summary($body)->getProgram(), 0, $outcomes);
	}

	private static function summary(string $body): MethodSummary
	{
		$stmts = (new ParserFactory())->createForNewestSupportedVersion()->parse(
			'<?php class C { function m() { ' . $body . ' } }',
		);
		self::assertNotNull($stmts);
		$method = (new NodeFinder())->findFirstInstanceOf($stmts, ClassMethod::class);
		self::assertNotNull($method);

		return SummaryBuilder::build($method);
	}

	/**
	 * @param list<Node> $program
	 * @return list<string>
	 */
	private static function render(array $program, int $depth, bool $outcomes = false): array
	{
		$printer = new Standard();
		$indent = str_repeat('  ', $depth);
		$lines = [];
		foreach ($program as $node) {
			if ($node instanceof Leaf) {
				$lines[] = $indent . 'leaf ' . ($node->isSplit() ? 'split ' : '') . $printer->prettyPrint(
					[$node->getStmt()],
				);
			} elseif ($node instanceof Operation) {
				$lines[] = $indent . 'operation ' . $printer->prettyPrintExpr($node->getOperation());
			} elseif ($node instanceof Assignment) {
				$lines[] = $indent . 'assign ' . $printer->prettyPrintExpr($node->getAssignment());
			} elseif ($node instanceof PropertyAccess) {
				$lines[] = $indent . $node->getKind() . ' ' . $printer->prettyPrintExpr($node->getFetch());
			} elseif ($node instanceof CallSite) {
				$lines[] = $indent . 'call ' . $printer->prettyPrintExpr($node->getCall());
			} elseif ($node instanceof MagicCall) {
				$lines[] = $indent . 'magic ' . $printer->prettyPrintExpr($node->getCall());
			} elseif ($node instanceof Jump) {
				$lines[] = $indent . 'jump ' . $node->getKind() . ' ' . $node->getLevels();
			} elseif ($node instanceof Branch) {
				$lines[] = $indent . 'branch ' . $node->getKind();
				foreach ($node->getArms() as $arm) {
					$condition = $arm->getCondition();
					$assumed = [];
					foreach ($outcomes ? $arm->getAssumed() : [] as [$expr, $outcome]) {
						$assumed[] = $printer->prettyPrintExpr($expr) . ($outcome ? ' true' : ' false');
					}

					$lines[] = $indent . '  arm ' . ($condition === null ? 'else' : $printer->prettyPrintExpr(
						$condition,
					))
						. ($arm->fallsThrough() ? ' (falls through)' : '')
						. ($assumed === [] ? '' : ' on ' . implode(', ', $assumed));
					foreach (self::render($arm->getTest(), $depth + 2, $outcomes) as $line) {
						$lines[] = $indent . '    test ' . substr($line, strlen($indent) + 4);
					}

					foreach (self::render($arm->getBody(), $depth + 2, $outcomes) as $line) {
						$lines[] = $line;
					}
				}
			} elseif ($node instanceof Loop) {
				$lines[] = $indent . 'loop' . ($node->runsAtLeastOnce() ? ' at least once' : '');
				foreach (self::render($node->getBody(), $depth + 1, $outcomes) as $line) {
					$lines[] = $line;
				}

				foreach (self::render($node->getStep() ?? [], $depth + 1, $outcomes) as $line) {
					$lines[] = $indent . '  step ' . substr($line, strlen($indent) + 2);
				}
			} elseif ($node instanceof TryNode) {
				$lines[] = $indent . 'try';
				foreach (self::render($node->getBody(), $depth + 1, $outcomes) as $line) {
					$lines[] = $line;
				}

				foreach ($node->getCatches() as $catch) {
					$lines[] = $indent . 'catch';
					foreach (self::render($catch, $depth + 1, $outcomes) as $line) {
						$lines[] = $line;
					}
				}

				$finally = $node->getFinally();
				if ($finally !== null) {
					$lines[] = $indent . 'finally';
					foreach (self::render($finally, $depth + 1, $outcomes) as $line) {
						$lines[] = $line;
					}
				}
			}
		}

		return $lines;
	}

}
