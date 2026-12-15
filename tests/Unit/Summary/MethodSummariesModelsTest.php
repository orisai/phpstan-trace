<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary;

use OriPhpstan\Trace\Model\BodyModelRegistry;
use OriPhpstan\Trace\Model\FileBodyModels;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use ReflectionMethod;
use Tests\OriPhpstan\Trace\Unit\Summary\Fixtures\Models\Modelled;
use Tests\OriPhpstan\Trace\Unit\Summary\Fixtures\Models\Overriding;
use function assert;

final class MethodSummariesModelsTest extends PHPStanTestCase
{

	public function testAModelReplacesTheMethodItsClassDeclares(): void
	{
		$model = $this->summaries()->modelOf(new ReflectionMethod(Modelled::class, 'stop'));

		self::assertNotNull($model);
		self::assertSame(__DIR__ . '/Fixtures/Models/ModelledModels.php', $model[0]);
		self::assertSame('stop', $model[1]->name->toString());
	}

	public function testAnOverridingMethodRunsTheModelOnlyWithTheOverridesTag(): void
	{
		$summaries = $this->summaries();

		$model = $summaries->modelOf(new ReflectionMethod(Overriding::class, 'run'));
		self::assertNotNull($model);
		self::assertSame('run', $model[1]->name->toString());
		self::assertSame($model, $summaries->modelOf(new ReflectionMethod(Overriding::class, 'run')));
		self::assertNull($summaries->modelOf(new ReflectionMethod(Overriding::class, 'stop')));
	}

	public function testEachModelOfOneLineIsAModel(): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$summaries = new MethodSummaries($parser, null, [], new BodyModelRegistry([
			new FileBodyModels([Modelled::class => __DIR__ . '/Fixtures/Models/OneLineModels.php']),
		]));

		$run = $summaries->modelOf(new ReflectionMethod(Modelled::class, 'run'));
		$stop = $summaries->modelOf(new ReflectionMethod(Modelled::class, 'stop'));
		self::assertNotNull($run);
		self::assertNotNull($stop);
		self::assertSame('run', $run[1]->name->toString());
		self::assertSame('stop', $stop[1]->name->toString());
	}

	public function testNoRegistryNoModel(): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);

		self::assertNull((new MethodSummaries($parser))->modelOf(new ReflectionMethod(Modelled::class, 'run')));
	}

	private function summaries(): MethodSummaries
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);

		return new MethodSummaries($parser, null, [], new BodyModelRegistry([
			new FileBodyModels([Modelled::class => __DIR__ . '/Fixtures/Models/ModelledModels.php']),
		]));
	}

}
