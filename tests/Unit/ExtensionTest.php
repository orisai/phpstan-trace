<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use PHPStan\Testing\PHPStanTestCase;

final class ExtensionTest extends PHPStanTestCase
{

	public function testTheExtensionLoadsWithItsParameters(): void
	{
		self::assertSame(['trace' => []], self::getContainer()->getParameter('orisai'));
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../extension.neon'];
	}

}
