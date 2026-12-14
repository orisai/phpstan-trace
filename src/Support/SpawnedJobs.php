<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\Command\Output;
use PHPStan\DependencyInjection\Container;
use PHPStan\Diagnose\DiagnoseExtension;

/**
 * Runs the jobs of a SpawnedRunner's subprocess, PHPStan's diagnose command with a share named on its command line, and
 * ends the process before any other extension prints; without a share, it prints nothing.
 *
 * @internal
 */
final class SpawnedJobs implements DiagnoseExtension
{

	private Container $container;

	public function __construct(Container $container)
	{
		$this->container = $container;
	}

	public function print(Output $output): void
	{
		$share = SpawnedRunner::share();
		if ($share === null) {
			return;
		}

		SpawnedRunner::work($this->container, $share);

		exit(0);
	}

}
