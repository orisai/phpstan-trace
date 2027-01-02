<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Model\Fixtures;

/**
 * @orisai-trace-model-overrides
 */
final class ModelledModels
{

	/** @orisai-trace-model-overrides */
	public function run(): void
	{
	}

	/** @orisai-trace-model-overrides */
	public function stop(): void
	{
	}

	/** @orisai-trace-model-overrides */
	private function reset(): void
	{
	}

	/** @orisai-trace-model-override */
	public function pause(): void
	{
	}

	/** @orisai-trace-model-overrides */
	public function declaredBySubclassesOnly(): void
	{
	}

	/**
	 * @orisai-trace-model-overrides
	 * @orisai-trace-model-overrides
	 */
	public function twice(): void
	{
	}

	/** @orisai-trace-model-overrides run */
	public function withAnOperand(): void
	{
	}

}
