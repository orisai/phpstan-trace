<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support\Spawned;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Support\SpawnedJob;
use OriPhpstan\Trace\Support\SpawnedRunner;
use PHPStan\DependencyInjection\Container;
use function defined;
use function getmypid;
use function ini_get;

/**
 * What a job sees of the container it runs with: the parameters a command line sets, the class hierarchy, the settings
 * and the autoload file of the process.
 */
final class ContainerJob implements SpawnedJob
{

	private const PARAMETERS = [
		'analysedPaths',
		'analysedPathsFromConfig',
		'paths',
		'usedLevel',
		'generateBaselineFile',
		'cliAutoloadFile',
		'singleReflectionFile',
		'singleReflectionInsteadOfFile',
		'currentWorkingDirectory',
	];

	private Container $container;

	private ClassHierarchy $hierarchy;

	private SpawnedRunner $runner;

	public function __construct(Container $container, ClassHierarchy $hierarchy, SpawnedRunner $runner)
	{
		$this->container = $container;
		$this->hierarchy = $hierarchy;
		$this->runner = $runner;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function run(string $job): array
	{
		$seen = [];
		foreach (self::PARAMETERS as $name) {
			$seen[$name] = $this->container->getParameter($name);
		}

		$stats = $this->hierarchy->stats();

		return [
			'job' => $job,
			'pid' => getmypid(),
			'spawned' => SpawnedRunner::share() !== null,
			'workers' => $this->runner->getWorkers(),
			'parameters' => $seen,
			'hierarchy' => ['files' => $stats['files'], 'snapshot' => $stats['snapshot']],
			'memoryLimit' => ini_get('memory_limit'),
			'autoloaded' => defined('ORISAI_TRACE_SPAWNED_AUTOLOAD_FILE'),
		];
	}

}
