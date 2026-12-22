<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Architecture;

use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use Tests\OriPhpstan\Trace\Toolkit\SupportedVersionsTable;
use function array_keys;
use function array_map;
use function implode;
use function sprintf;
use function strpos;
use function version_compare;

final class SupportedVersionsTest extends BaseTestCase
{

	public function testComposerJsonAllowsExactlyTheLines(): void
	{
		$constraints = SupportedVersionsTable::constraints();
		$rows = SupportedVersionsTable::rows();

		self::assertSame(['phpstan/phpstan', 'nikic/php-parser'], array_keys($rows));
		foreach ($rows as $package => $lines) {
			self::assertSame(
				implode(' || ', array_map(static fn (array $row): string => '~' . $row['lowest'], $lines)),
				$constraints[$package],
				sprintf(
					'%s: composer.json allows exactly the lines of %s, each from its lowest supported release.',
					$package,
					SupportedVersionsTable::DOC,
				),
			);

			foreach ($lines as $row) {
				self::assertTrue(
					strpos($row['lowest'] . '.', $row['line'] . '.') === 0
					&& strpos($row['newest'] . '.', $row['line'] . '.') === 0
					&& version_compare($row['newest'], $row['lowest']) >= 0,
					sprintf(
						'%s %s: both releases are of the line, the newest not below the lowest.',
						$package,
						$row['line'],
					),
				);
			}
		}
	}

}
