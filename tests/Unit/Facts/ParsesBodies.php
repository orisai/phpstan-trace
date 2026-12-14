<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Place;
use OriPhpstan\Trace\Facts\PlaceStep;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Assert;
use function implode;
use function is_string;
use function sprintf;

trait ParsesBodies
{

	/**
	 * @return list<Stmt>
	 */
	private static function parse(string $code, bool $resolveNames = false): array
	{
		$stmts = (new ParserFactory())->createForVersion(PhpVersion::fromComponents(8, 5))->parse($code);
		Assert::assertNotNull($stmts);
		$list = [];
		foreach ($resolveNames ? (new NodeTraverser(new NameResolver()))->traverse($stmts) : $stmts as $stmt) {
			Assert::assertInstanceOf(Stmt::class, $stmt);
			$list[] = $stmt;
		}

		return $list;
	}

	/**
	 * The first function or method of the code, or its top level as `{main}` when it declares none.
	 *
	 * @return Function_|ClassMethod
	 */
	private static function bodyOf(string $code, bool $resolveNames = false)
	{
		$stmts = self::parse($code, $resolveNames);
		$body = (new NodeFinder())->findFirst(
			$stmts,
			static fn (Node $node): bool => $node instanceof Function_ || $node instanceof ClassMethod,
		);
		if ($body instanceof Function_ || $body instanceof ClassMethod) {
			return $body;
		}

		return new Function_('{main}', ['stmts' => $stmts]);
	}

	private static function mainOf(string $code): Function_
	{
		return new Function_('{main}', ['stmts' => self::parse($code)]);
	}

	private static function describe(VariableEffect $effect): string
	{
		$place = $effect->getPlace();

		return sprintf(
			'%s%s %s %s %s%s%s',
			$effect->isGlobal() ? 'global ' : '',
			$effect->getKind(),
			$effect->getName() !== null ? '$' . $effect->getName() : ($effect->isVariableVariable() ? '$$' : '*'),
			self::tierName($effect->getTier()),
			$effect->getReason()->getKind(),
			$effect->getReason()->getDetail() === '' ? '' : ':' . $effect->getReason()->getDetail(),
			$place !== null && $place->getSteps() !== [] || $place !== null && !$place->hasVariableRoot()
				? ' at ' . self::placeName($place)
				: '',
		);
	}

	private static function placeName(Place $place): string
	{
		$base = $place->getBase();
		$text = $base instanceof Variable && is_string($base->name)
			? '$' . $base->name
			: '(' . ($base instanceof Node\Expr ? (new Standard())->prettyPrintExpr(
				$base,
			) : ($base instanceof Name ? $base->toString() : '')) . ')';
		$steps = [];
		foreach ($place->getSteps() as $step) {
			$key = $step->isDynamic() ? '?' : ($step->getKey() === null ? '' : (string) $step->getKey());
			switch ($step->getKind()) {
				case PlaceStep::OFFSET:
				case PlaceStep::APPEND:
					$steps[] = '[' . $key . ']';

					break;
				case PlaceStep::PROPERTY:
					$steps[] = '->' . $key;

					break;
				case PlaceStep::NULLSAFE_PROPERTY:
					$steps[] = '?->' . $key;

					break;
				default:
					$steps[] = '::$' . $key;
			}
		}

		return $text . implode('', $steps);
	}

	private static function tierName(int $tier): string
	{
		return $tier === Tier::CERTAIN ? 'certain' : ($tier === Tier::POSSIBLE ? 'possible' : 'never');
	}

}
