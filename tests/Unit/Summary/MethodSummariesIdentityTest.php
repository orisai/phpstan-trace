<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary;

use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use function assert;
use function spl_object_id;

final class MethodSummariesIdentityTest extends PHPStanTestCase
{

	public function testASummarisedNodeKeepsItsIdentityUntilTheRelease(): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$summaries = new MethodSummaries($parser);

		$node = new Function_(new Identifier('short'), ['stmts' => []]);
		$id = spl_object_id($node);
		$summaries->of($node);
		unset($node);

		$taken = 0;
		$probes = [];
		for ($i = 0; $i < 100; $i++) {
			$probe = new Function_(new Identifier('probe'), ['stmts' => []]);
			$probes[] = $probe;
			if (spl_object_id($probe) === $id) {
				$taken++;
			}
		}

		self::assertCount(100, $probes);
		self::assertSame(0, $taken);
	}

}
