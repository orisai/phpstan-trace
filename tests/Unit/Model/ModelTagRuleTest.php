<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Model;

use OriPhpstan\Trace\Model\BodyModelRegistry;
use OriPhpstan\Trace\Model\FileBodyModels;
use OriPhpstan\Trace\Model\ModelTagRule;
use OriPhpstan\Trace\Support\FileReplacement;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Trace\Unit\Model\Fixtures\FinalModelled;
use Tests\OriPhpstan\Trace\Unit\Model\Fixtures\Modelled;

/**
 * @extends RuleTestCase<ModelTagRule>
 */
final class ModelTagRuleTest extends RuleTestCase
{

	private const Fixtures = __DIR__ . '/Fixtures/';

	private const Misplaced = '@orisai-trace-model-overrides has no effect: it is read on a method of a body model.';

	private bool $traceInFull = false;

	protected function getRule(): Rule
	{
		return new ModelTagRule(
			new BodyModelRegistry([
				new FileBodyModels([
					'\\' . Modelled::class => self::Fixtures . '../Fixtures/ModelledModels.php',
					FinalModelled::class => self::Fixtures . 'FinalModelledModels.php',
					'App\Absent' => self::Fixtures . 'AbsentModels.php',
				]),
			], $this->traceInFull),
			self::createReflectionProvider(),
			new FileReplacement(),
		);
	}

	/**
	 * @dataProvider provideModes
	 */
	public function testATagOfAModelIsReportedWhereNothingOverridesTheMethod(bool $traceInFull): void
	{
		$this->traceInFull = $traceInFull;
		$this->analyse([self::Fixtures . 'ModelledModels.php'], [
			[self::Misplaced, 6],
			[self::nothingOverrides(Modelled::class . '::stop()'), 16],
			[self::nothingOverrides(Modelled::class . '::reset()'), 21],
			[
				'Unknown PHPDoc tag @orisai-trace-model-override.',
				26,
				'The tag of this package is @orisai-trace-model-overrides.',
			],
			['@orisai-trace-model-overrides is written 2 times in one docblock; only the first is in effect.', 38],
			["@orisai-trace-model-overrides takes no operands, 'run' is written.", 44],
		]);
	}

	/**
	 * @return iterable<string, array{bool}>
	 */
	public static function provideModes(): iterable
	{
		yield 'modelled' => [false];
		yield 'traced in full' => [true];
	}

	public function testNothingOverridesAMethodOfAFinalClass(): void
	{
		$this->analyse([self::Fixtures . 'FinalModelledModels.php'], [
			[self::nothingOverrides(FinalModelled::class . '::run()'), 8],
		]);
	}

	public function testAModelOfAClassThatDoesNotExistIsNotJudged(): void
	{
		$this->analyse([self::Fixtures . 'AbsentModels.php'], []);
	}

	public function testATagOutsideAModelIsReported(): void
	{
		$this->analyse([self::Fixtures . 'no-model.php'], [
			[self::Misplaced, 18],
			[self::Misplaced, 22],
		]);
	}

	private static function nothingOverrides(string $method): string
	{
		return '@orisai-trace-model-overrides has no effect: nothing overrides ' . $method . '.';
	}

}
