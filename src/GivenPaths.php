<?php declare(strict_types = 1);

namespace OriPhpstan\Trace;

/**
 * The paths of the project: those of the configuration and those of the command line, PHPStan's editor mode included.
 *
 * @internal
 */
final class GivenPaths
{

	/** @var list<string> */
	private array $paths;

	/**
	 * @param list<string> $analysed the paths of the command line, without any those of the configuration
	 * @param list<string> $configured
	 */
	public function __construct(array $analysed, array $configured)
	{
		$boundary = VendorBoundary::ofPaths($configured);
		$this->paths = $configured;
		foreach ($analysed as $path) {
			if (!$boundary->isFirstParty($path)) {
				$this->paths[] = $path;
			}
		}
	}

	/**
	 * @return list<string> a path inside a configured one left out, so that a run over a part shares the stores
	 */
	public function get(): array
	{
		return $this->paths;
	}

}
