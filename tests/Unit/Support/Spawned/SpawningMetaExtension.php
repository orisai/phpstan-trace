<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support\Spawned;

use OriPhpstan\Trace\Support\SpawnedRunner;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use function copy;
use function file_put_contents;
use function getmypid;
use function json_encode;
use function putenv;
use function range;

/**
 * Runs the jobs of ContainerJob through the spawned runner when PHPStan's main process asks for the meta of its result
 * cache, before any file is analysed, as a pre-analysis build does, and logs what the main process and its jobs saw.
 * A variable put into the environment after the container was built stays out of the subprocesses'. With a replacement,
 * the configuration file changes before the jobs are spawned.
 */
// @phpstan-ignore class.implementsDeprecatedInterface (the only pre-analysis seam, as ClassHierarchyMetaExtension)
final class SpawningMetaExtension implements ResultCacheMetaExtension
{

	private const JOBS = 4;

	private SpawnedRunner $runner;

	private ContainerJob $job;

	private string $log;

	/** @var array{string, string}|null */
	private ?array $replacement;

	/**
	 * @param array{string, string}|null $replacement the configuration file and the file replacing it
	 */
	public function __construct(SpawnedRunner $runner, ContainerJob $job, string $log, ?array $replacement = null)
	{
		$this->runner = $runner;
		$this->job = $job;
		$this->log = $log;
		$this->replacement = $replacement;
	}

	public function getKey(): string
	{
		return 'orisai-trace-spawning';
	}

	public function getHash(): string
	{
		$jobs = [];
		foreach (range(1, self::JOBS) as $index) {
			$jobs[] = 'job-' . $index;
		}

		putenv('ORISAI_TRACE_TEST_PUT_AFTER_BOOT=1');
		if ($this->replacement !== null) {
			copy($this->replacement[1], $this->replacement[0]);
		}

		$results = $this->runner->run($jobs, $this->job, self::JOBS);
		file_put_contents($this->log, (string) json_encode([
			'pid' => getmypid(),
			'main' => $this->job->run('main'),
			'results' => $results,
			'spawns' => $this->runner->getSpawns(),
			'redone' => $this->runner->getRedone(),
			'failures' => $this->runner->getWorkerFailures(),
		]));

		return '';
	}

}
