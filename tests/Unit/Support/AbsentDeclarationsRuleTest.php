<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\AbsentDeclarationsRule;
use OriPhpstan\Trace\Support\AbsentSymbols;
use OriPhpstan\Trace\Support\InstalledPackages;
use PHPStan\Analyser\ResultCache\ClassResultCacheValueExtension;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Node\FileNode;
use PHPStan\Testing\PHPStanTestCase;

final class AbsentDeclarationsRuleTest extends PHPStanTestCase
{

	public function testWhatADeclarationMissesIsOfTheFilesDependingOnIt(): void
	{
		$parent = ValueDependencyCollector::getId(
			ClassResultCacheValueExtension::class,
			__NAMESPACE__ . '\Fixtures\AbsentParent',
		);
		$dependents = $this->dependentsOf(__DIR__ . '/Fixtures/Heir.php');
		self::assertSame([$parent], $dependents[__DIR__ . '/Fixtures/Heir.php']['declarations']);

		$dependents = $this->dependentsOf(__DIR__ . '/Fixtures/Held.php');
		self::assertSame([], $dependents[__DIR__ . '/Fixtures/Held.php']['declarations']);
	}

	/**
	 * @return array<string, array{analysis: list<string>, declarations: list<string>}>
	 */
	private function dependentsOf(string $file): array
	{
		$collector = self::getContainer()->getByType(ValueDependencyCollector::class);
		$rule = new AbsentDeclarationsRule(
			new AbsentSymbols(self::createReflectionProvider(), self::getParser(), new InstalledPackages()),
			$collector,
		);
		$collector->startFile($file);
		self::assertSame([], $rule->processNode(
			new FileNode(self::getParser()->parseFile($file)),
			self::getContainer()->getByType(ScopeFactory::class)->create(ScopeContext::create($file)),
		));

		return $collector->finishFile()['dependents'];
	}

}
