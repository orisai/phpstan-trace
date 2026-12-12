<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support\Spawned;

use OriPhpstan\Trace\Support\SpawnedJob;
use OriPhpstan\Trace\Support\SpawnedRunner;
use RuntimeException;
use function getenv;
use function getmypid;
use function ini_get;
use function strpos;

final class EchoJob implements SpawnedJob
{

	private string $tmpDir;

	public function __construct(string $tmpDir)
	{
		$this->tmpDir = $tmpDir;
	}

	/**
	 * @return array{string, int, string, string}
	 */
	public function run(string $job): array
	{
		$spawned = getenv(SpawnedRunner::ENVIRONMENT) !== false;
		if ($spawned && strpos($job, 'exit') === 0) {
			exit(3);
		}

		if ($spawned && strpos($job, 'throw') === 0) {
			throw new RuntimeException('a failing job');
		}

		return [$job, (int) getmypid(), $this->tmpDir, ini_get('memory_limit')];
	}

}
