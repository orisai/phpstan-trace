<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use Throwable;
use function array_keys;
use function count;
use function function_exists;
use function implode;
use function is_array;
use function is_callable;
use function is_string;
use function mt_srand;
use function sprintf;

// The control flow's answers against what the generated bodies do when run: for every combination of inputs up to a
// length, the writes each marker observes, the markers that ran before and after it and the writes between them. An
// observation the facts exclude is a wrong (unsound) answer; a certain answer an observation contradicts too.
final class ControlFlowDifferentialTest extends TestCase
{

	use ParsesBodies;

	private const SEED = 20_261_130;

	private const BODIES = 300;

	private const INPUT_BITS = 8;

	public function testTheFactsHoldOnEveryRunOfGeneratedBodies(): void
	{
		$result = self::compare(self::SEED, self::BODIES);
		self::assertSame([], $result['differences']);
		self::assertSame(self::BODIES, $result['bodies']);
		self::assertGreaterThan(50_000, $result['runs']);
		self::assertGreaterThan(5_000, $result['checks']);
	}

	/**
	 * @return array{bodies: int, runs: int, checks: int, imprecise: int, differences: list<string>}
	 */
	public static function compare(int $seed, int $count): array
	{
		mt_srand($seed);
		$generator = new GeneratedBodies();
		$names = [];
		$parts = [];
		for ($index = 0; $index < $count; $index++) {
			$names[] = $name = sprintf('generatedBody%d_%d', $seed, $index);
			$parts[] = $generator->body($name, 3);
		}

		$code = GeneratedBodies::code(GeneratedBodies::join($parts));
		if (!function_exists(GeneratedBodies::NAMESPACE . '\\' . $names[0])) {
			eval($code);
		}

		$functions = [];
		foreach ((new NodeFinder())->findInstanceOf(self::parse('<?php ' . $code), Function_::class) as $function) {
			$functions[$function->name->toString()] = $function;
		}

		$result = ['bodies' => 0, 'runs' => 0, 'checks' => 0, 'imprecise' => 0, 'differences' => []];
		foreach ($names as $name) {
			$result['bodies']++;
			$body = $functions[$name];
			$runs = self::runs(GeneratedBodies::NAMESPACE . '\\' . $name);
			$result['runs'] += count($runs);
			self::check($body, $runs, $generator->tokens, $result);
		}

		return $result;
	}

	/**
	 * @return list<list<string|array{string, string}>>
	 */
	private static function runs(string $function): array
	{
		if (!is_callable($function)) {
			return [];
		}

		$runs = [];
		for ($input = 0; $input < 2 ** self::INPUT_BITS; $input++) {
			Probe::$inputs = [];
			for ($bit = 0; $bit < self::INPUT_BITS; $bit++) {
				Probe::$inputs[] = ($input >> $bit & 1) === 1;
			}

			Probe::$log = [];
			try {
				$function();
			} catch (Throwable $e) {
				Probe::$log[] = 'thrown';
			}

			$runs[] = Probe::$log;
		}

		return $runs;
	}

	/**
	 * @param list<list<string|array{string, string}>> $runs
	 * @param array<string, string> $tokens
	 * @param array{bodies: int, runs: int, checks: int, imprecise: int, differences: list<string>} $result
	 */
	private static function check(Function_ $body, array $runs, array $tokens, array &$result): void
	{
		$flow = VariableEffects::of($body)->flow();
		$markers = [];
		foreach ((new NodeFinder())->findInstanceOf($body->stmts ?? [], Expression::class) as $stmt) {
			$marker = self::marker($stmt);
			if ($marker !== null) {
				$markers[$marker[0]] = [$stmt, $marker[1]];
			}
		}

		$name = $body->name->toString();
		foreach ($markers as $id => [, $variable]) {
			if (!is_string($variable->name)) {
				continue;
			}

			$result['checks']++;
			$writes = $flow->reachingWrites($variable, $variable->name);
			$predicted = [];
			foreach ($writes->getWrites() as $write) {
				$predicted[self::tokenOf($write->getEffect())] = true;
			}

			$certain = count($writes->getWrites()) === 1 && $writes->getWrites()[0]->getTier() === Tier::CERTAIN;
			$observed = [];
			foreach ($runs as $log) {
				foreach ($log as $entry) {
					if (is_array($entry) && $entry[0] === $id) {
						$observed[$entry[1]] = true;
					}
				}
			}

			foreach (array_keys($observed) as $token) {
				if (!isset($predicted[$token])) {
					$result['differences'][] = sprintf(
						'%s %s observed %s, facts: %s',
						$name,
						$id,
						$token,
						implode(',', array_keys($predicted)),
					);
				}
			}

			if ($certain && count($observed) > 1) {
				$result['differences'][] = sprintf(
					'%s %s certain, observed %s',
					$name,
					$id,
					implode(',', array_keys($observed)),
				);
			}

			if (count($predicted) > count($observed)) {
				$result['imprecise']++;
			}
		}

		foreach ($markers as $from => [$fromStmt]) {
			foreach ($markers as $to => [$toStmt]) {
				$result['checks'] += 4;
				self::checkOrder($name, $flow, $from, $fromStmt, $to, $toStmt, $runs, $result);
				foreach (['v0', 'v1'] as $variable) {
					self::checkChange($name, $flow, $from, $fromStmt, $to, $toStmt, $variable, $runs, $tokens, $result);
				}
			}
		}
	}

	/**
	 * @param list<list<string|array{string, string}>> $runs
	 * @param array{bodies: int, runs: int, checks: int, imprecise: int, differences: list<string>} $result
	 */
	private static function checkOrder(
		string $name,
		ControlFlow $flow,
		string $from,
		Node $fromStmt,
		string $to,
		Node $toStmt,
		array $runs,
		array &$result
	): void
	{
		$reaches = $flow->reaches($fromStmt, $toStmt);
		$ranBefore = $flow->ranBefore($fromStmt, $toStmt);
		foreach ($runs as $log) {
			$ids = [];
			foreach ($log as $entry) {
				if (is_array($entry)) {
					$ids[] = $entry[0];
				}
			}

			$thrown = $log !== [] && $log[count($log) - 1] === 'thrown';
			foreach ($ids as $position => $id) {
				if ($id === $from) {
					$later = false;
					for ($next = $position + 1; $next < count($ids); $next++) {
						$later = $later || $ids[$next] === $to;
					}

					if ($later && $reaches === Tier::NEVER) {
						$result['differences'][] = sprintf('%s %s reaches %s: never, it did', $name, $from, $to);
					}

					if (!$later && !$thrown && $reaches === Tier::CERTAIN) {
						$result['differences'][] = sprintf('%s %s reaches %s: certain, it did not', $name, $from, $to);
					}
				}

				if ($id === $to) {
					$earlier = false;
					for ($previous = 0; $previous < $position; $previous++) {
						$earlier = $earlier || $ids[$previous] === $from;
					}

					if ($earlier && $ranBefore === Tier::NEVER) {
						$result['differences'][] = sprintf('%s %s ran before %s: never, it did', $name, $from, $to);
					}

					if (!$earlier && $ranBefore === Tier::CERTAIN) {
						$result['differences'][] = sprintf(
							'%s %s ran before %s: certain, it did not',
							$name,
							$from,
							$to,
						);
					}
				}
			}
		}
	}

	/**
	 * @param list<list<string|array{string, string}>> $runs
	 * @param array<string, string> $tokens
	 * @param array{bodies: int, runs: int, checks: int, imprecise: int, differences: list<string>} $result
	 */
	private static function checkChange(
		string $name,
		ControlFlow $flow,
		string $from,
		Node $fromStmt,
		string $to,
		Node $toStmt,
		string $variable,
		array $runs,
		array $tokens,
		array &$result
	): void
	{
		$changed = $flow->changedBetween($fromStmt, $toStmt, $variable);
		foreach ($runs as $log) {
			$open = [];
			foreach ($log as $entry) {
				if (is_array($entry) && $entry[0] === $to) {
					foreach ($open as $wrote) {
						if ($wrote && $changed === Tier::NEVER) {
							$result['differences'][] = sprintf(
								'%s $%s between %s and %s: never, it did',
								$name,
								$variable,
								$from,
								$to,
							);
						}

						if (!$wrote && $changed === Tier::CERTAIN) {
							$result['differences'][] = sprintf(
								'%s $%s between %s and %s: certain, it did not',
								$name,
								$variable,
								$from,
								$to,
							);
						}
					}
				}

				if (is_string($entry) && ($tokens[$entry] ?? null) === '$' . $variable) {
					foreach ($open as $index => $_) {
						$open[$index] = true;
					}
				}

				if (is_array($entry) && $entry[0] === $from) {
					$open[] = false;
				}
			}
		}
	}

	/**
	 * @return array{string, Variable}|null
	 */
	private static function marker(Expression $stmt): ?array
	{
		$assign = $stmt->expr;
		if (
			!$assign instanceof Node\Expr\Assign
			|| !$assign->expr instanceof Node\Expr\Array_
			|| count($assign->expr->items) !== 2
		) {
			return null;
		}

		$id = $assign->expr->items[0]->value;
		$read = $assign->expr->items[1]->value;
		if (!$id instanceof String_ || !$read instanceof Coalesce || !$read->left instanceof Variable) {
			return null;
		}

		return [$id->value, $read->left];
	}

	private static function tokenOf(?VariableEffect $effect): string
	{
		if ($effect === null || $effect->getKind() === VariableEffect::UNSET) {
			return 'U';
		}

		$at = $effect->getPoint()->getNode();
		if (
			$effect->getKind() === VariableEffect::MAY_WRITE
			&& $at instanceof StaticCall
			&& isset($at->args[1])
			&& $at->args[1] instanceof Node\Arg
			&& $at->args[1]->value instanceof String_
		) {
			return $at->args[1]->value->value;
		}

		$value = $effect->getValue();
		if (
			$value instanceof StaticCall
			&& isset($value->args[0])
			&& $value->args[0] instanceof Node\Arg
			&& $value->args[0]->value instanceof String_
		) {
			return $value->args[0]->value->value;
		}

		return '?' . $effect->getKind();
	}

}
