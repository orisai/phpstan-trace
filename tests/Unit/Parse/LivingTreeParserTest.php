<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Parse;

use OriPhpstan\Trace\Parse\LivingTreeParser;
use OriPhpstan\Trace\Parse\LivingTrees;
use OriPhpstan\Trace\Parse\SharedRichParser;
use PHPStan\Parser\CachedParser;
use PHPStan\Parser\Parser;
use PHPStan\Parser\PathRoutingParser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\CountingParser;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function realpath;

final class LivingTreeParserTest extends PHPStanTestCase
{

	private const First = __DIR__ . '/../Fixtures/Parse/First.php';

	private const Second = __DIR__ . '/../Fixtures/Parse/Second.php';

	private const Third = __DIR__ . '/../Fixtures/Parse/Third.php';

	private const Twin = __DIR__ . '/../Fixtures/Parse/Twin.txt';

	public function testAFileEvictedWhileItsTreeIsHeldIsServedAsTheSameNodes(): void
	{
		$counting = $this->counting();
		$parser = $this->living($counting);

		$held = $parser->parseFile(self::First);
		$parser->parseFile(self::Second);
		$parser->parseFile(self::Third);

		self::assertNotSame([], $held);
		self::assertSame($held, $parser->parseFile(self::First));
		self::assertSame($held, $parser->parseFile(__DIR__ . '/../Fixtures/Parse/../Parse/First.php'));
		self::assertSame(1, $counting->counts()[self::real(self::First)]);
	}

	public function testATreeNobodyHoldsIsParsedAgain(): void
	{
		$counting = $this->counting();
		$parser = $this->living($counting);

		$parser->parseFile(self::First);
		$parser->parseFile(self::Second);
		$parser->parseFile(self::First);

		self::assertSame([self::real(self::First) => 2, self::real(self::Second) => 1], $counting->counts());
	}

	public function testATreePartlyHeldIsParsedAgain(): void
	{
		$parser = $this->living($this->counting());

		$tree = $parser->parseFile(self::First);
		self::assertCount(2, $tree);
		$statement = $tree[1];
		unset($tree);
		$parser->parseFile(self::Second);
		$again = $parser->parseFile(self::First);

		self::assertCount(2, $again);
		self::assertNotSame($statement, $again[1]);
	}

	public function testAFileChangedWhileItsTreeIsHeldIsParsedAgain(): void
	{
		$dir = TempDirectory::path('living-trees');
		$file = $dir . '/Changing.php';
		try {
			FileSystem::write($file, "<?php\n\necho 1;\n");
			$parser = $this->living($this->counting());
			$held = $parser->parseFile($file);
			FileSystem::write($file, "<?php\n\necho 1;\necho 2;\n");

			self::assertCount(1, $held);
			self::assertCount(2, $parser->parseFile($file));
		} finally {
			FileSystem::delete($dir);
		}
	}

	public function testAFileWithoutStatementsIsParsedEachTime(): void
	{
		$dir = TempDirectory::path('living-trees');
		$file = $dir . '/Empty.php';
		try {
			FileSystem::write($file, '');
			$parser = $this->living($this->counting());

			self::assertSame([], $parser->parseFile($file));
			self::assertSame([], $parser->parseFile($file));
		} finally {
			FileSystem::delete($dir);
		}
	}

	public function testTwoFilesOfOneSourceNeverShareNodes(): void
	{
		$parser = $this->living($this->counting());

		$first = $parser->parseFile(self::First);
		$twin = $parser->parseFile(self::Twin);

		self::assertNotSame([], $twin);
		self::assertNotSame($first[0], $twin[0]);
		self::assertSame($twin, $parser->parseFile(self::Twin));
		self::assertSame($first, $parser->parseFile(self::First));
	}

	public function testTheFilePhpstanAnalysesIsReadAsTheTreeItAnalyses(): void
	{
		$routing = self::getContainer()->getService('pathRoutingParser');
		$shared = self::getContainer()->getService('orisai.trace.sharedRichParser');
		self::assertInstanceOf(PathRoutingParser::class, $routing);
		self::assertInstanceOf(SharedRichParser::class, $shared);
		$files = [self::real(self::First), self::real(self::Second), self::real(self::Third)];

		$early = $shared->parseFile($files[2]);
		$routing->setAnalysedFiles($files);
		self::assertSame($early, $routing->parseFile($files[2]));

		$analysed = $routing->parseFile($files[0]);
		$shared->parseFile($files[1]);
		self::assertSame($analysed, $shared->parseFile($files[0]));
		$shared->parseFile($files[1]);
		self::assertSame($analysed, $routing->parseFile($files[0]));
	}

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon', __DIR__ . '/one-cached-tree.neon'];
	}

	private function living(CountingParser $counting): LivingTreeParser
	{
		return new LivingTreeParser(new CachedParser($counting, 1), new LivingTrees(), $counting);
	}

	private function counting(): CountingParser
	{
		$rich = self::getContainer()->getService('currentPhpVersionRichParser');
		self::assertInstanceOf(Parser::class, $rich);

		return new CountingParser($rich);
	}

	private static function real(string $file): string
	{
		$real = realpath($file);
		self::assertNotFalse($real);

		return $real;
	}

}
