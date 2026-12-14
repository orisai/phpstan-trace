<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\CatchResolver;
use OriPhpstan\Trace\Facts\ThrownClass;
use OriPhpstan\Trace\Facts\Tier;
use function interface_exists;
use function is_a;

/**
 * A consumer's catches decided by the runtime's classes: a parent catches surely; a subclass of a class thrown exactly
 * never, of one thrown with its subclasses possibly; others never (an interface on either side possibly).
 */
final class ClassHierarchyCatches implements CatchResolver
{

	public function catches(ThrownClass $thrown, string $caught): int
	{
		$name = $thrown->getName();
		if (is_a($name, $caught, true)) {
			return Tier::CERTAIN;
		}

		if ($thrown->isExact()) {
			return Tier::NEVER;
		}

		return is_a($caught, $name, true) || interface_exists($caught) || interface_exists($name)
			? Tier::POSSIBLE
			: Tier::NEVER;
	}

	public function fingerprint(): string
	{
		return 'runtime classes';
	}

}
