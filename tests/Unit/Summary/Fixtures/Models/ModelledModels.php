<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary\Fixtures\Models;

final class ModelledModels
{

	/**
	 * @orisai-trace-model-overrides
	 */
	public function run(): void
	{
	}

	/**
	 * @trace-model-overrides
	 */
	public function stop(): void
	{
	}

}
