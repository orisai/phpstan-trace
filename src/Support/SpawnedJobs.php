<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\Command\Output;
use PHPStan\DependencyInjection\Container;
use PHPStan\Diagnose\DiagnoseExtension;

/**
 * A subprocess of a SpawnedRunner is PHPStan's diagnose command, the one command booting the project's container and
 * handing it to extensions without analysing: with its command line naming a share, its jobs run, and the process ends
 * before any other extension prints. Without, it prints nothing.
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
