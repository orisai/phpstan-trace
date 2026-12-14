<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Toolkit;

use PHPStan\File\FileExcluder;
use PHPStan\File\FileExcluderFactory;
use PHPStan\File\FileExcluderRawFactory;
use PHPStan\File\FileHelper;

/** PHPStan's scan excluder (the service fileExcluderScan) for excludePaths as the container holds them. */
final class ScanExcluders
{

	/**
	 * @param array{analyse?: array<int, string>, analyseAndScan?: array<int, string>} $excludePaths
	 */
	public static function of(array $excludePaths = []): FileExcluder
	{
		$raw = new class implements FileExcluderRawFactory {

			/**
			 * @param array<string> $analyseExcludes
			 */
			public function create(array $analyseExcludes): FileExcluder
			{
				return new FileExcluder(new FileHelper(__DIR__), $analyseExcludes);
			}

		};

		return (new FileExcluderFactory($raw, $excludePaths))->createScanFileExcluder();
	}

}
