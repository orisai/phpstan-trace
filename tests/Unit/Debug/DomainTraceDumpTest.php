<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug;

use OriPhpstan\Trace\Debug\TraceDump;
use OriPhpstan\Trace\Debug\TraceDumpRule;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PHPStan\Parser\Parser;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function assert;
use function implode;

/**
 * A domain running its own trace for dumpTrace(): the dump shows what that trace did, the models, tags and skips that
 * answered and where the domain's answer opened; a value the domain does not trace gets the neutral dump.
 *
 * @extends RuleTestCase<TraceDumpRule>
 */
final class DomainTraceDumpTest extends RuleTestCase
{

	private const OWN = __DIR__ . '/Fixtures/Own';

	private const NS = 'Tests\\OriPhpstan\\Trace\\Unit\\Debug\\Fixtures\\';

	protected function getRule(): Rule
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$summaries = new MethodSummaries($parser, null, [self::OWN]);
		$reflectionProvider = $this->createReflectionProvider();

		return new TraceDumpRule(new TraceDump(
			$reflectionProvider,
			$summaries,
			[self::OWN],
			[],
			[new BoxDomain($reflectionProvider, $summaries, VendorBoundary::ofPaths([self::OWN]))],
		));
	}

	// phpcs:disable SlevomatCodingStandard.Files.LineLength.LineTooLong

	/**
	 * The path cloning the box is cut by the domain's TerminatingOperations, so its label() call is not shown; a box the
	 * domain's trace does not hold (a parameter) gets the neutral dump.
	 */
	public function testTheDumpShowsWhatTheDomainsTraceDid(): void
	{
		$this->analyse([self::OWN . '/BoxBuilding.php'], [
			[
				self::text(
					'dumpTrace($box) in the box trace:',
					'Origin: created at line 13 (' . self::NS . 'Vendor\\Box)',
					'Events:',
					'  line 14: $box->fill() -> modelled by the domain: ' . self::NS . 'Vendor\\Box::fill(); on every path',
					'  line 16: handed to `$this->taped($box)` -> answered by a tag of ' . self::NS . 'Own\\BoxBuilding::taped(); only when `$big`',
					'  line 19: $box->skip() -> not entered, the domain accounts for it apart: ' . self::NS . 'Vendor\\Box::skip(); on every path',
					'  line 20: handed to `$this->wrap($box)` -> entered ' . self::NS . 'Own\\BoxBuilding::wrap(); on every path',
					'  line 45: $box->label(\'wrapped\') -> vendor, followed ' . self::NS . 'Vendor\\Box::label(); on every path (in ' . self::NS . 'Own\\BoxBuilding::wrap())',
					'Knowledge lost:',
					'  line 14: opens the answer: filled from a source the domain does not read; on every path',
					'Open at the call:',
					'  filled from a source the domain does not read',
				),
				26,
			],
			['dumpTrace($text): not an object the trace follows (string)', 32],
			[
				self::text(
					'dumpTrace(new self()):',
					'Origin: created at line 33 (' . self::NS . 'Own\\BoxBuilding)',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				33,
			],
			[
				self::text(
					'dumpTrace($given):',
					'Origin: arrived as parameter #1 $given of ' . self::NS . 'Own\\BoxBuilding::notTraced()',
					'Events: none',
					'Knowledge lost: nowhere',
				),
				34,
			],
		]);
	}
	// phpcs:enable

	private static function text(string ...$lines): string
	{
		return implode("\n", $lines);
	}

}
