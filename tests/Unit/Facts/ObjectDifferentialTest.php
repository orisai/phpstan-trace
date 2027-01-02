<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\CallEffect;
use OriPhpstan\Trace\Facts\HeldObjects;
use OriPhpstan\Trace\Facts\LocalObject;
use OriPhpstan\Trace\Facts\ObjectChange;
use OriPhpstan\Trace\Facts\ObjectFacts;
use OriPhpstan\Trace\Facts\Place;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use function array_slice;
use function count;
use function function_exists;
use function implode;
use function is_callable;
use function mt_rand;
use function mt_srand;
use function sprintf;
use function str_repeat;

/**
 * The identity facts of small generated object bodies against what they hold when run for every input: identitiesAt(),
 * mustAlias(), mayAlias() at each marker, modifiedBetween() between consecutive markers of a run.
 */
final class ObjectDifferentialTest extends TestCase
{

	use ParsesBodies;

	private const VARIABLES = ['a', 'b', 'c', 'd'];

	private const INPUT_BITS = 6;

	private int $site = 0;

	private int $marker = 0;

	/** @var array<string, ObjectChange> what changed between two markers, by variable and markers, asked once for all runs */
	private array $changes = [];

	public function testTheIdentityFactsHoldOnEveryRun(): void
	{
		$result = $this->compare(20_261_130, 120);

		self::assertSame(
			[],
			array_slice($result['differences'], 0, 20),
			count($result['differences']) . ' differences',
		);
		self::assertSame(120, $result['bodies']);
		self::assertSame(7_680, $result['runs']);
		self::assertGreaterThan(1_000_000, $result['checks']);
		self::assertGreaterThan(100_000, $result['certain']);
	}

	/**
	 * @return array{bodies: int, runs: int, checks: int, certain: int, differences: list<string>}
	 */
	public function compare(int $seed, int $count): array
	{
		mt_srand($seed);
		$names = [];
		$code = '';
		for ($index = 0; $index < $count; $index++) {
			$names[] = $name = sprintf('objects%d_%d', $seed, $index);
			$code .= $this->body($name);
		}

		$code = sprintf(
			"namespace GeneratedObjects;\n\nuse %s;\n\n%s\n\n%s",
			ObjectProbe::class,
			'function at0(int $marker, O ...$objects) { ObjectProbe::observe($marker, ...$objects); }'
			. ' final class O { public $p; public $q; public $site;'
			. ' public function __construct(int $site) { $this->site = $site; ObjectProbe::created($this); }'
			. ' public function __clone() { $this->site = -1; ObjectProbe::created($this); } }',
			$code,
		);
		if (!function_exists('GeneratedObjects\\' . $names[0])) {
			eval($code);
		}

		$functions = [];
		foreach ((new NodeFinder())->findInstanceOf(self::parse('<?php ' . $code), Function_::class) as $function) {
			$functions[$function->name->toString()] = $function;
		}

		$result = ['bodies' => 0, 'runs' => 0, 'checks' => 0, 'certain' => 0, 'differences' => []];
		foreach ($names as $name) {
			$result['bodies']++;
			$body = $functions[$name];
			$facts = VariableEffects::of($body);
			$assumptions = Assumptions::none()->withCallEffects($facts, new MarkerCallEffects());
			$byValue = Assumptions::none();
			$markers = [];
			foreach ((new NodeFinder())->findInstanceOf($body, FuncCall::class) as $call) {
				if ($call->name instanceof Name && $call->name->toString() === 'at0') {
					$id = $call->getArgs()[0]->value;
					self::assertInstanceOf(Int_::class, $id);
					$markers[$id->value] = $call;
					foreach (self::VARIABLES as $variable) {
						// A marker passes the variables by value.
						$assumptions = $assumptions->with($call, $variable, Tier::NEVER);
						$byValue = $byValue->with($call, $variable, Tier::NEVER);
					}
				}
			}

			foreach ((new NodeFinder())->findInstanceOf($body, Clone_::class) as $clone) {
				$assumptions = $assumptions->withCall($clone, CallEffect::cloned([]));
			}

			foreach ([$facts->objects($assumptions), $facts->objects($byValue)] as $tier => $objects) {
				$this->changes = [];
				for ($input = 0; $input < 2 ** self::INPUT_BITS; $input++) {
					$in = [];
					for ($bit = 0; $bit < self::INPUT_BITS; $bit++) {
						$in[] = ($input >> $bit & 1) === 1;
					}

					ObjectProbe::reset();
					$function = 'GeneratedObjects\\' . $name;
					self::assertTrue(is_callable($function));
					$function($in);
					$result['runs'] += $tier === 0 ? 1 : 0;
					$this->check(
						$result,
						$objects,
						$markers,
						$name . ($tier === 0 ? '' : ' (unknown markers)') . ' input ' . $input,
					);
				}
			}
		}

		return $result;
	}

	/**
	 * @param array{bodies: int, runs: int, checks: int, certain: int, differences: list<string>} $result
	 * @param array<int, FuncCall> $markers
	 */
	private function check(array &$result, ObjectFacts $objects, array $markers, string $where): void
	{
		$previous = null;
		foreach (ObjectProbe::$observations as $observation) {
			$marker = $markers[$observation['marker']];
			$at = $where . ' marker ' . $observation['marker'];
			foreach (self::VARIABLES as $x) {
				$this->checkHeld(
					$result,
					$objects->identitiesAt($x, $marker),
					$observation['objects'][$x],
					$at . ' $' . $x,
				);
				foreach (['p', 'q'] as $property) {
					$place = Place::of(new PropertyFetch(new Variable($x), $property));
					$this->checkHeld(
						$result,
						$objects->identitiesAt($place, $marker),
						$observation['fields'][$x][$property],
						$at . ' $' . $x . '->' . $property,
					);
				}

				foreach (self::VARIABLES as $y) {
					if ($x >= $y) {
						continue;
					}

					$same = $observation['objects'][$x]['id'] === $observation['objects'][$y]['id'];
					$result['checks'] += 2;
					if ($objects->mustAlias($x, $y, $marker)) {
						$result['certain']++;
						if (!$same) {
							$result['differences'][] = sprintf(
								'%s: $%s and $%s must alias, are different',
								$at,
								$x,
								$y,
							);
						}
					}

					if (!$objects->mayAlias($x, $y, $marker) && $same) {
						$result['differences'][] = sprintf('%s: $%s and $%s may not alias, are the same', $at, $x, $y);
					}
				}

				if ($previous === null) {
					continue;
				}

				$change = $this->changes[$x . ' ' . $previous['marker'] . ' ' . $observation['marker']]
					??= $objects->modifiedBetween($x, $markers[$previous['marker']], $marker);
				$before = $previous['objects'][$x]['id'];
				$result['checks'] += 2;
				if ($change->getSame() === Tier::CERTAIN && $before !== $observation['objects'][$x]['id']) {
					$result['differences'][] = sprintf(
						'%s: $%s certainly the same object since marker %d, is another',
						$at,
						$x,
						$previous['marker'],
					);
				}

				if ($change->getSame() === Tier::NEVER && $before === $observation['objects'][$x]['id']) {
					$result['differences'][] = sprintf(
						'%s: $%s never the same object since marker %d, is',
						$at,
						$x,
						$previous['marker'],
					);
				}

				if (
					$change->getModified() === Tier::NEVER
					&& $previous['states'][$before] !== $observation['states'][$before]
				) {
					$result['differences'][] = sprintf(
						'%s: $%s\'s object of marker %d never modified, is',
						$at,
						$x,
						$previous['marker'],
					);
				}
			}

			$previous = $observation;
		}
	}

	/**
	 * @param array{bodies: int, runs: int, checks: int, certain: int, differences: list<string>} $result
	 * @param array{id: int, site: int, latest: bool}|null $actual
	 */
	private function checkHeld(
		array &$result,
		HeldObjects $held,
		?array $actual,
		string $at
	): void
	{
		$result['checks']++;
		if ($actual === null) {
			$external = false;
			foreach ($held->objects() as $object) {
				$external = $external || !$object->isFresh();
			}

			if (!$held->mayHoldOther() && !$external) {
				$result['differences'][] = $at . ': holds no object, the facts say ' . self::names($held);
			}

			return;
		}

		$single = $held->single();
		if ($single !== null) {
			$result['certain']++;
		}

		if ($actual['site'] < 0) {
			return;
		}

		$found = false;
		foreach ($held->objects() as $object) {
			$node = $object->getNode();
			if (
				$object->getKind() === LocalObject::NEW
				&& $node instanceof New_
				&& $node->getArgs()[0]->value instanceof Int_
				&& $node->getArgs()[0]->value->value === $actual['site']
				&& $object->isSummary() !== $actual['latest']
			) {
				$found = true;
			}
		}

		if (!$found && !$held->mayHoldOther()) {
			$result['differences'][] = sprintf(
				'%s: holds %s of site %d, the facts say %s',
				$at,
				$actual['latest'] ? 'the latest' : 'an earlier',
				$actual['site'],
				self::names($held),
			);
		}

		if ($single !== null && !$found) {
			$result['differences'][] = sprintf(
				'%s: certainly %s, holds site %d',
				$at,
				self::names($held),
				$actual['site'],
			);
		}
	}

	private static function names(HeldObjects $held): string
	{
		$names = [];
		foreach ($held->objects() as $object) {
			$names[] = $object->getId();
		}

		return implode(' ', $names) . ($held->mayHoldOther() ? ' other' : '');
	}

	private function body(string $name): string
	{
		$this->marker = 0;
		$code = '';
		foreach (self::VARIABLES as $variable) {
			$code .= sprintf("\t\$%s = new O(%d);\n", $variable, $this->site++);
		}

		$code .= $this->marker(1) . $this->block(2, 1, 5);

		return sprintf("function %s(\$in) {\n%s%s}\n\n", $name, $code, $this->marker(1));
	}

	private function block(int $depth, int $indent, int $statements): string
	{
		$code = '';
		for ($index = 0; $index < $statements; $index++) {
			$code .= $this->statement($depth, $indent);
		}

		return $code;
	}

	private function statement(int $depth, int $indent): string
	{
		$tab = str_repeat("\t", $indent);
		$x = self::VARIABLES[mt_rand(0, 3)];
		$y = self::VARIABLES[mt_rand(0, 3)];
		$z = self::VARIABLES[mt_rand(0, 3)];
		$property = mt_rand(0, 1) === 0 ? 'p' : 'q';
		$choice = mt_rand(0, $depth > 0 ? 12 : 7);
		switch ($choice) {
			case 0:
				return sprintf("%s\$%s = new O(%d);\n", $tab, $x, $this->site++);
			case 1:
			case 2:
				return sprintf("%s\$%s = \$%s;\n", $tab, $x, $y);
			case 3:
				return sprintf("%s\$%s = clone \$%s;\n", $tab, $x, $y);
			case 4:
				return sprintf("%s\$%s->%s = \$%s;\n", $tab, $x, $property, $y);
			case 5:
				return sprintf("%s\$%s = \$%s->%s ?? \$%s;\n", $tab, $x, $y, $property, $z);
			case 6:
			case 7:
				return $this->marker($indent);
			case 8:
			case 9:
				return sprintf(
					"%sif (\$in[%d]) {\n%s%s} else {\n%s%s}\n",
					$tab,
					mt_rand(0, self::INPUT_BITS - 1),
					$this->block($depth - 1, $indent + 1, mt_rand(1, 3)),
					$tab,
					$this->block($depth - 1, $indent + 1, mt_rand(0, 2)),
					$tab,
				);
			default:
				return sprintf(
					"%sforeach (\$in[%d] ? [1, 2] : [] as \$_) {\n%s%s}\n",
					$tab,
					mt_rand(0, self::INPUT_BITS - 1),
					$this->block($depth - 1, $indent + 1, mt_rand(2, 4)),
					$tab,
				);
		}
	}

	private function marker(int $indent): string
	{
		return sprintf("%sat0(%d, \$a, \$b, \$c, \$d);\n", str_repeat("\t", $indent), ++$this->marker);
	}

}
