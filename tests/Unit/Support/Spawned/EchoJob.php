<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support\Spawned;

use OriPhpstan\Trace\Support\SpawnedJob;
use OriPhpstan\Trace\Support\SpawnedRunner;
use RuntimeException;
use function getmypid;
use function ini_get;
use function strpos;

final class EchoJob implements SpawnedJob
{

	private string $tmpDir;

	private SpawnedRunner $runner;

	public function __construct(string $tmpDir, SpawnedRunner $runner)
	{
		$this->tmpDir = $tmpDir;
		$this->runner = $runner;
	}

	/**
	 * @return array{string, int, string, string, int}
	 */
	public function run(string $job): array
	{
		$spawned = SpawnedRunner::share() !== null;
		if ($spawned && strpos($job, 'exit') === 0) {
			exit(3);
		}

		if ($spawned && strpos($job, 'throw') === 0) {
			throw new RuntimeException('a failing job');
		}

		return [$job, (int) getmypid(), $this->tmpDir, ini_get('memory_limit'), $this->runner->getWorkers()];
	}

}
