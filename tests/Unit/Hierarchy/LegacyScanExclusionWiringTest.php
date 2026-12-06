<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use PHPStan\Testing\PHPStanTestCase;
use function array_filter;
use function array_values;
use function realpath;
use function strpos;

final class LegacyScanExclusionWiringTest extends PHPStanTestCase
{

	public function testTheScannedSetLeavesOutTheLegacyListAsAnalyseAndScan(): void
	{
		$files = self::getContainer()->getService('orisai.trace.scannedFiles');
		self::assertInstanceOf(ScannedFiles::class, $files);
		$root = (string) realpath(__DIR__ . '/Fixtures/Excludes');
		self::assertSame(
			[
				$root . '/lib/KeptLib.php',
				$root . '/src/AnalyseOnly/AnalyseOnlyChild.php',
				$root . '/src/Kept.php',
			],
			array_values(array_filter(
				$files->files(),
				static fn (string $file): bool => strpos($file, $root . '/') === 0,
			)),
		);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon', __DIR__ . '/Fixtures/Excludes/legacy.neon'];
	}

}
