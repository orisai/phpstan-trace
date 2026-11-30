<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PHPUnit\Framework\TestCase;
use function array_map;

final class PlaceTest extends TestCase
{

	use ParsesBodies;

	public function testAnEffectNamesThePathItActsOn(): void
	{
		self::assertSame(
			[
				'read $i certain value',
				'writeThrough $a certain assign at $a[k][?]',
				'writeThrough $o certain assign at $o->p->q',
				'writeThrough $a certain assign at $a[]',
				'read $b certain value at $b[1][-2]',
				'read $c certain value at $c->p',
				'read $c certain value at $c->?',
				'read $n certain value',
				'read $d certain value at $d?->p[x]',
				'read $e certain value at $e->p',
			],
			self::effectsOf('function f($a, $o, $i, $b, $c, $n, $d, $e) {
				$a["k"][$i] = 1;
				$o->p->q = 2;
				$a[] = 3;
				$b[1][-2];
				$c->p;
				$c->$n;
				$d?->p["x"];
				$e->p->m();
			}'),
		);
	}

	public function testAWriteIntoAPlaceNoLocalHoldsIsAStore(): void
	{
		self::assertSame(
			[
				'read $x certain value',
				'read $o certain value',
				'store * certain list at ($o->m())->p',
				'store * certain assign at (C)::$p[k]',
				'unset * never unset',
				'store * certain unset at (f())->p',
				'read $a certain value',
				'store * possible byReference:function at ([$a])[0]',
				'read $s certain value',
			],
			self::effectsOf('function f($x, $o, $a, $s) {
				[$o->m()->p] = $x;
				C::$p["k"] = 1;
				unset(f()->p);
				g([$a][0]);
				h(... [$s]);
			}', true),
		);
	}

	public function testGlobalsNameTheGlobalVariables(): void
	{
		$effects = VariableEffects::of(self::bodyOf('<?php function f($k, $v) {
			global $g;
			$GLOBALS["x"] = $v;
			$GLOBALS["y"]["z"] = 1;
			echo $GLOBALS["w"];
			isset($GLOBALS["i"]);
			unset($GLOBALS["u"]);
			$r = &$GLOBALS["r"];
			sort($GLOBALS["s"]);
			$GLOBALS[$k] = 2;
			foreach ($GLOBALS as $all) {}
		}'));
		self::assertSame(
			[
				'global bind $g certain global',
				'global write $x certain assign at $GLOBALS[x]',
				'global writeThrough $y certain assign at $GLOBALS[y][z]',
				'global read $w certain value at $GLOBALS[w]',
				'global guardedRead $i certain isset at $GLOBALS[i]',
				'global unset $u certain unset at $GLOBALS[u]',
				'global bind $r certain referenced:assign at $GLOBALS[r]',
				'global read $s certain value at $GLOBALS[s]',
				'global mayWrite $s possible byReference:function at $GLOBALS[s]',
				'global write $$ certain assign at $GLOBALS[?]',
				'global read * certain globals',
			],
			array_map(static fn (VariableEffect $effect): string => self::describe($effect), $effects->globals()),
		);
		self::assertSame(
			'x',
			$effects->globals()[1]->getPlace() !== null ? $effects->globals()[1]->getPlace()->getGlobalName() : null,
		);
	}

	/**
	 * @return list<string>
	 */
	private static function effectsOf(string $code, bool $withoutParameters = false): array
	{
		$described = [];
		foreach (VariableEffects::of(self::bodyOf('<?php ' . $code))->effects() as $effect) {
			if ($effect->getPoint()->isEntry() && $withoutParameters) {
				continue;
			}

			if (!$effect->getPoint()->isEntry()) {
				$described[] = self::describe($effect);
			}
		}

		return $described;
	}

}
