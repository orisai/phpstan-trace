<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

/**
 * The work of a SpawnedRunner: a service, the only one of its class, which a subprocess booting the same configuration
 * finds by that class. A result is a scalar or an array.
 */
interface SpawnedJob
{

	/**
	 * @return mixed
	 */
	public function run(string $job);

}
