<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\HeldObjects;
use OriPhpstan\Trace\Facts\LocalObject;
use OriPhpstan\Trace\Facts\ObjectEvent;
use OriPhpstan\Trace\Facts\Tier;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPUnit\Framework\Assert;
use function array_map;
use function implode;
use function sort;

trait DescribesObjects
{

	/** The call `name()` of the body, a marker the facts are asked at. */
	private static function marker(Node $body, string $name): FuncCall
	{
		$found = (new NodeFinder())->findFirst(
			$body,
			static fn (Node $node): bool => $node instanceof FuncCall && $node->name instanceof Name
				&& $node->name->toString() === $name,
		);
		Assert::assertInstanceOf(FuncCall::class, $found);

		return $found;
	}

	private static function objectName(LocalObject $object): string
	{
		$node = $object->getNode();

		return $object->getKind() . ($object->getName() !== null ? ':' . $object->getName() : '')
			. ($node !== null ? '@' . $node->getStartLine() : '') . ($object->isSummary() ? '*' : '');
	}

	private static function held(HeldObjects $held): string
	{
		$names = [];
		foreach ($held->objects() as $object) {
			$names[] = self::objectName($object) . ($held->tierOf($object) === Tier::CERTAIN ? '' : '?');
		}

		sort($names);
		if ($held->mayHoldOther()) {
			$names[] = 'other';
		}

		return implode(' ', $names);
	}

	/**
	 * @param list<ObjectEvent> $events
	 */
	private static function events(array $events): string
	{
		$described = array_map(
			static fn (ObjectEvent $event): string => $event->getKind() . ' ' . self::objectName($event->getObject())
				. '@' . $event->getNode()->getStartLine() . ' '
				. ($event->getModification() === Tier::CERTAIN ? 'certain' : ($event->getModification() === Tier::POSSIBLE ? 'possible' : 'never')),
			$events,
		);
		sort($described);

		return implode(', ', $described);
	}

}
