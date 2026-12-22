<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Toolkit;

use function dirname;
use function file_get_contents;
use function json_decode;
use function preg_match_all;
use function usort;
use function version_compare;
use const PREG_SET_ORDER;

/**
 * The table of supported versions in the internal docs: each row is a package line with its lowest supported and
 * newest checked release and the day of that check.
 */
final class SupportedVersionsTable
{

	public const DOC = 'docs/internals/supported-versions.md';

	/**
	 * @return array<string, list<array{line: string, lowest: string, newest: string, day: string}>> the lines of each package,
	 *         lowest first
	 */
	public static function rows(): array
	{
		preg_match_all(
			'~^\| `(?<package>[a-z0-9_.-]+/[a-z0-9_.-]+)` +\| (?<line>\d+\.\d+) +\| (?<lowest>\d+\.\d+\.\d+) +\|'
			. ' (?<newest>\d+\.\d+\.\d+) +\| (?<day>\d{4}-\d{2}-\d{2}) +\|$~m',
			(string) file_get_contents(self::root() . '/' . self::DOC),
			$matches,
			PREG_SET_ORDER,
		);

		$rows = [];
		foreach ($matches as $match) {
			$rows[$match['package']][] = [
				'line' => $match['line'],
				'lowest' => $match['lowest'],
				'newest' => $match['newest'],
				'day' => $match['day'],
			];
		}

		foreach ($rows as $package => $lines) {
			usort($lines, static fn (array $a, array $b): int => version_compare($a['lowest'], $b['lowest']));
			$rows[$package] = $lines;
		}

		return $rows;
	}

	/**
	 * @return array<string, string> the constraints of require and require-dev of composer.json
	 */
	public static function constraints(): array
	{
		/** @var array{require: array<string, string>, require-dev: array<string, string>} $composer */
		$composer = json_decode((string) file_get_contents(self::root() . '/composer.json'), true);

		return $composer['require'] + $composer['require-dev'];
	}

	public static function root(): string
	{
		return dirname(__DIR__, 2);
	}

}
