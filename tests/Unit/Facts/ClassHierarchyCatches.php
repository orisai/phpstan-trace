<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\CatchResolver;
use OriPhpstan\Trace\Facts\Tier;
use function is_a;

// A consumer's catches decided by the runtime's classes: a parent catches surely, a subclass possibly, others never.
final class ClassHierarchyCatches implements CatchResolver
{

	public function catches(string $thrown, string $caught): int
	{
		if (is_a($thrown, $caught, true)) {
			return Tier::CERTAIN;
		}

		return is_a($caught, $thrown, true) ? Tier::POSSIBLE : Tier::NEVER;
	}

	public function fingerprint(): string
	{
		return 'runtime classes';
	}

}
