<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Model\Fixtures;

final class NoModel
{

	/**
	 * A mention of @orisai-trace-model-overrides is no tag.
	 */
	public function mentioned(): void
	{
	}

	/**
	 * Runs.
	 *
	 * @orisai-trace-model-overrides
	 */
	public function run(): void
	{
		/** @orisai-trace-model-overrides */
		$run = static fn (): int => 1;
		$run();
	}

}
