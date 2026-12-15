<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use FilesystemIterator;
use OriPhpstan\Trace\Facts\Reason;
use OriPhpstan\Trace\Facts\Selection;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\BodyNodes;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function file_get_contents;
use function getenv;
use function is_string;
use function sort;
use function sprintf;

/**
 * The write checks rewritten as selections over the variable effects answer as the walks they replaced, or open where
 * the walk was certain, on every body of the fixtures, the sources and the installed dependencies.
 */
final class SelectionDifferentialTest extends TestCase
{

	public function testTheSelectionsAnswerAsTheWalksTheyReplacedOrOpen(): void
	{
		$vendor = getenv('COMPOSER_VENDOR_DIR');
		$result = self::compare([
			__DIR__ . '/../Fixtures',
			__DIR__ . '/../../../src',
			__DIR__ . '/../../../' . (is_string($vendor) && $vendor !== '' ? $vendor : 'vendor'),
		]);

		self::assertSame([], $result['differences']);
		self::assertGreaterThan(2_000, $result['files']);
		self::assertGreaterThan(100_000, $result['decisions']);
	}

	/**
	 * @param list<string> $roots
	 * @return array{files: int, unparsed: int, bodies: int, decisions: int, foreachDecisions: int, differences: list<string>}
	 */
	public static function compare(array $roots): array
	{
		$parser = (new ParserFactory())->createForNewestSupportedVersion();
		$finder = new NodeFinder();
		$result = ['files' => 0, 'unparsed' => 0, 'bodies' => 0, 'decisions' => 0, 'foreachDecisions' => 0, 'differences' => []];
		foreach (self::files($roots) as $file) {
			$code = file_get_contents($file);
			try {
				$stmts = $code === false ? null : $parser->parse($code);
			} catch (Error $e) {
				$stmts = null;
			}

			if ($stmts === null) {
				$result['unparsed']++;

				continue;
			}

			$result['files']++;
			$bodies = [new Function_(new Identifier('{main}'), ['stmts' => $stmts])];
			foreach ($finder->find($stmts, static fn (Node $node): bool => $node instanceof ClassMethod
					|| $node instanceof Function_
					|| $node instanceof Closure
					|| $node instanceof ArrowFunction) as $body) {
				$bodies[] = $body;
			}

			foreach ($bodies as $body) {
				if (
					!$body instanceof ClassMethod
					&& !$body instanceof Function_
					&& !$body instanceof Closure
					&& !$body instanceof ArrowFunction
				) {
					continue;
				}

				$result['bodies']++;
				$effects = VariableEffects::of($body);
				$names = self::names($body);
				foreach ($names as $name) {
					$result['decisions'] += 2;
					$old = LegacyWriteChecks::callableCompositionAssignedOnce($body, $name);
					if ($old !== Selection::assignedOnceAsCallableComposition($effects, $name)) {
						$result['differences'][] = sprintf(
							'%s:%d callable composition $%s',
							$file,
							$body->getStartLine(),
							$name,
						);
					}

					$old = LegacyWriteChecks::declaredClassesAssignedOnce($body, $name);
					$new = Selection::assignedOnceAsDeclaredClasses($effects, $name);
					if (
						$new !== $old
						&& $new !== false
						&& !(
							$old === false
							&& self::namesScopeWithoutWriting($effects)
						)
					) {
						$result['differences'][] = sprintf(
							'%s:%d declared classes $%s',
							$file,
							$body->getStartLine(),
							$name,
						);
					}
				}

				$own = $body instanceof ArrowFunction ? [$body->expr] : ($body->stmts ?? []);
				foreach (BodyNodes::find(
					$own,
					static fn (Node $node): bool => $node instanceof Foreach_,
					true,
				) as $foreach) {
					if (!$foreach instanceof Foreach_) {
						continue;
					}

					foreach ([self::loopNames([$foreach->keyVar, $foreach->valueVar]), $names] as $asked) {
						$result['decisions']++;
						$result['foreachDecisions']++;
						$old = LegacyWriteChecks::summaryBuilderWritesAny($foreach->stmts, $asked);
						if ($old && !Selection::writesAnyAsForeachUnrolling($effects, $foreach->stmts, $asked)) {
							$result['differences'][] = sprintf('%s:%d foreach writes', $file, $foreach->getStartLine());
						}
					}
				}
			}
		}

		return $result;
	}

	/** The body names a scope function that writes no local: `compact()`, `get_defined_vars()`, `extract(...)`. */
	private static function namesScopeWithoutWriting(VariableEffects $effects): bool
	{
		foreach ($effects->effects() as $effect) {
			if (
				$effect->getReason()->is(Reason::SCOPE_BY_NAME)
				&& ($effect->getKind() === VariableEffect::READ || $effect->getTier() === Tier::NEVER)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $roots
	 * @return list<string>
	 */
	public static function files(array $roots): array
	{
		$files = [];
		foreach ($roots as $root) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
			);
			foreach ($iterator as $file) {
				if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
					$files[] = $file->getPathname();
				}
			}
		}

		sort($files);

		return $files;
	}

	/**
	 * @return list<string>
	 */
	private static function names(Node $body): array
	{
		$names = [];
		foreach ((new NodeFinder())->findInstanceOf([$body], Variable::class) as $variable) {
			if (is_string($variable->name)) {
				$names[$variable->name] = true;
			}
		}

		$list = [];
		foreach ($names as $name => $_) {
			$list[] = $name;
		}

		return $list;
	}

	/**
	 * @param array<Expr|null> $targets
	 * @return list<string>
	 */
	private static function loopNames(array $targets): array
	{
		$names = [];
		foreach ($targets as $target) {
			if ($target instanceof Variable && is_string($target->name)) {
				$names[] = $target->name;
			} elseif ($target instanceof List_) {
				$items = [];
				foreach ($target->items as $item) {
					$items[] = $item === null ? null : $item->value;
				}

				foreach (self::loopNames($items) as $name) {
					$names[] = $name;
				}
			}
		}

		return $names;
	}

}
