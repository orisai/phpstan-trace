<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\Parallel\ParallelAnalyser;
use ReflectionClass;
use function is_float;
use function max;

/**
 * How long a worker of the build may take over one job: PHPStan's parallel.processTimeout.
 */
final class ProcessTimeout
{

	private float $seconds;

	public function __construct(float $seconds)
	{
		$this->seconds = $seconds;
	}

	/** The timeout PHPStan's analysis workers get from the setting, which has a least value. */
	public static function ofParallelAnalysis(float $processTimeout): self
	{
		$analyser = new ReflectionClass(ParallelAnalyser::class); // @phpstan-ignore phpstanApi.classConstant
		$least = $analyser->getConstant('DEFAULT_TIMEOUT');

		return new self(is_float($least) ? max($processTimeout, $least) : $processTimeout);
	}

	public function getSeconds(): float
	{
		return $this->seconds;
	}

}
