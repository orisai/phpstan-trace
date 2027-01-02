<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\TestCode;
use PHPStan\Testing\PHPStanTestCase;
use function assert;
use function dirname;
use function realpath;

final class TestCodeOptionsTest extends PHPStanTestCase
{

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/Fixtures/additional-test-paths.php'];
	}

	public function testAdditionalPathsAreAddedToTheDetectedOnes(): void
	{
		$tests = self::getContainer()->getService('orisai.trace.testCode');
		assert($tests instanceof TestCode);

		$root = dirname(__DIR__, 3);
		self::assertContains(realpath($root . '/tests'), $tests->paths());
		self::assertContains(realpath($root . '/tools'), $tests->paths());
	}

}
