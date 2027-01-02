<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Facts\ScopeFeed;
use OriPhpstan\Trace\Facts\ScopePass;
use OriPhpstan\Trace\Facts\ScopeWalks;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use PHPStan\Testing\PHPStanTestCase;

final class ExtensionTest extends PHPStanTestCase
{

	public function testTheExtensionLoadsWithItsParameters(): void
	{
		self::assertSame(
			[
				'trace' => [
					'testPaths' => null,
					'additionalTestPaths' => [],
					'traceModelledBodies' => false,
					'countTestDoubles' => true,
				],
			],
			self::getContainer()->getParameter('orisai'),
		);
	}

	public function testEveryServiceOfTheCoreIsCreated(): void
	{
		foreach ([
			'orisai.trace.analysedFilesParser',
			'orisai.trace.bodyModels',
			'orisai.trace.bodyModelsMeta',
			'orisai.trace.bootstrapFilesLoader',
			'orisai.trace.configuration',
			'orisai.trace.fileHashes',
			'orisai.trace.fileReplacement',
			'orisai.trace.forkedRunner',
			'orisai.trace.givenPaths',
			'orisai.trace.includeResolvers',
			'orisai.trace.includeResolversMeta',
			'orisai.trace.installedVersions',
			'orisai.trace.livingTrees',
			'orisai.trace.methodSummaries',
			'orisai.trace.modelTagRule',
			'orisai.trace.openQuestions',
			'orisai.trace.packageType',
			'orisai.trace.inferenceInputs',
			'orisai.trace.installedPackages',
			'orisai.trace.phpstanConfigSalt',
			'orisai.trace.projectPaths',
			'orisai.trace.rerunValues',
			'orisai.trace.scopeFeed',
			'orisai.trace.scopePass',
			'orisai.trace.scopeWalks',
			'orisai.trace.sharedRichParser',
			'orisai.trace.tokenFacts',
			'orisai.trace.traceDump',
			'orisai.trace.traceDumpRule',
		] as $name) {
			self::assertIsObject(self::getContainer()->getService($name), $name);
		}
	}

	public function testTheScopeFeedIsInjectedByNameOrByType(): void
	{
		self::assertSame(
			self::getContainer()->getService('orisai.trace.scopeFeed'),
			self::getContainer()->getByType(ScopeFeed::class),
		);
		self::assertSame(
			self::getContainer()->getService('orisai.trace.scopePass'),
			self::getContainer()->getByType(ScopePass::class),
		);
		self::assertSame(
			self::getContainer()->getService('orisai.trace.scopeWalks'),
			self::getContainer()->getByType(ScopeWalks::class),
		);
	}

	public function testTheInstallIsTheOneListingThisPackage(): void
	{
		$installed = self::getContainer()->getService('orisai.trace.installedVersions');
		self::assertInstanceOf(ProjectInstalledVersions::class, $installed);
		self::assertNotNull($installed->getInstallPath('orisai/phpstan-trace'));
	}

	public function testThePackageTypeFollowsPhpstansDefaultProjectType(): void
	{
		self::assertSame('open', self::getContainer()->getParameter('projectType'));
		$type = self::getContainer()->getService('orisai.trace.packageType');
		self::assertInstanceOf(PackageType::class, $type);
		self::assertSame(PackageType::LIBRARY, $type->get());
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../extension.neon'];
	}

}
