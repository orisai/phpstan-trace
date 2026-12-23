<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use RuntimeException;
use function preg_replace;
use function sprintf;

/**
 * A worker of the build took longer over a job than PHPStan's parallel.processTimeout allows (ProcessTimeout).
 */
final class WorkerTimedOut extends RuntimeException
{

	/**
	 * @param string $label the runner's
	 * @param string $worker the kind of the worker
	 * @param string|null $job null before the first one
	 */
	public static function of(string $label, string $worker, ?string $job, float $seconds): self
	{
		return new self(sprintf(
			'%s: a %s worker did not %s within %.1f seconds.'
				. ' Try making it longer with PHPStan\'s parallel.processTimeout setting.',
			$label,
			$worker,
			$job === null
				? 'start its first job'
				: 'finish the job "' . preg_replace('~[\x00-\x1F]+~', ' ', $job) . '"',
			$seconds,
		));
	}

}
