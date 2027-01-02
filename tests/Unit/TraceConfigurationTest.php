<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use InvalidArgumentException;
use OriPhpstan\Trace\TraceConfiguration;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;

final class TraceConfigurationTest extends BaseTestCase
{

	private const DEFAULTS = [
		'additionalTestPaths' => [],
		'countTestDoubles' => true,
		'traceModelledBodies' => false,
	];

	public function testTheDefaultsAndValuesAreRead(): void
	{
		$defaults = new TraceConfiguration(self::DEFAULTS);
		self::assertSame([], $defaults->additionalTestPaths());
		self::assertFalse($defaults->traceModelledBodies());
		self::assertTrue($defaults->countTestDoubles());

		$set = new TraceConfiguration([
			'additionalTestPaths' => ['benchmarks'],
			'traceModelledBodies' => true,
			'countTestDoubles' => false,
		]);
		self::assertSame(['benchmarks'], $set->additionalTestPaths());
		self::assertTrue($set->traceModelledBodies());
		self::assertFalse($set->countTestDoubles());
	}

	/**
	 * @return iterable<string, array{array<string, mixed>, string}>
	 */
	public static function provideInvalid(): iterable
	{
		yield 'an unknown key' => [
			['buildWorkers' => 2] + self::DEFAULTS,
			"Unexpected item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}trace\u{a0}›\u{a0}buildWorkers'.",
		];

		yield 'a missing key' => [
			['traceModelledBodies' => false],
			"The mandatory item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}trace\u{a0}›\u{a0}additionalTestPaths' is missing.",
		];

		yield 'the removed package type' => [
			['packageType' => 'project'] + self::DEFAULTS,
			"The item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}trace\u{a0}›\u{a0}packageType' is removed, set PHPStan's "
				. "'parameters\u{a0}›\u{a0}projectType' instead: closed for a project, open for a library.",
		];

		yield 'a test path of a wrong type' => [
			['additionalTestPaths' => ['tests', 1]] + self::DEFAULTS,
			"The item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}trace\u{a0}›\u{a0}additionalTestPaths\u{a0}›\u{a0}1' expects to be string, 1 given.",
		];

		yield 'test paths of a wrong type' => [
			['additionalTestPaths' => null] + self::DEFAULTS,
			"The item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}trace\u{a0}›\u{a0}additionalTestPaths' expects to be list, NULL given.",
		];

		yield 'test paths by name' => [
			['additionalTestPaths' => ['unit' => 'tests']] + self::DEFAULTS,
			"The item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}trace\u{a0}›\u{a0}additionalTestPaths' expects to be list, array given.",
		];

		yield 'a flag of a wrong type' => [
			['traceModelledBodies' => 'yes'] + self::DEFAULTS,
			"The item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}trace\u{a0}›\u{a0}traceModelledBodies' expects to be bool, 'yes' given.",
		];

		yield 'the test doubles switch of a wrong type' => [
			['countTestDoubles' => null] + self::DEFAULTS,
			"The item 'parameters\u{a0}›\u{a0}orisai\u{a0}›\u{a0}trace\u{a0}›\u{a0}countTestDoubles' expects to be bool, NULL given.",
		];
	}

	/**
	 * @param array<string, mixed> $config
	 *
	 * @dataProvider provideInvalid
	 */
	public function testAnInvalidConfigurationIsRejected(array $config, string $message): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		new TraceConfiguration($config);
	}

}
