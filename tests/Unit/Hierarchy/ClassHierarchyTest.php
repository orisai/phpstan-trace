<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\ClassHierarchyValueExtension;
use OriPhpstan\Trace\Hierarchy\Finality;
use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\FileReplacement;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\SentText;
use OriPhpstan\Trace\Support\TestCode;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\ScanExcluders;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function array_column;
use function file_get_contents;
use function getenv;
use function getmypid;
use function glob;
use function ksort;
use function putenv;
use function realpath;
use function str_replace;
use function strlen;
use function substr;
use function symlink;
use const PATH_SEPARATOR;

final class ClassHierarchyTest extends BaseTestCase
{

	private string $dir;

	/** @var string|false */
	private $scanDirectories;

	protected function setUp(): void
	{
		parent::setUp();
		$this->scanDirectories = getenv('PHP_INI_SCAN_DIR');

		$this->dir = TempDirectory::path('class-hierarchy');
		FileSystem::createDir($this->dir . '/src');
		FileSystem::createDir($this->dir . '/tests');
		$this->write('src/Base.php', 'class Base { public function helper() {} public function other() {} }');
		$this->write('src/Child.php', 'class Child extends Base { public function helper() {} }');
		$this->write('src/GrandChild.php', 'class GrandChild extends Child { use Helping; }');
		$this->write('src/Helping.php', 'trait Helping { use Deep; public function trait() {} }');
		$this->write('src/Deep.php', 'trait Deep { public function deep() {} }');
		$this->write('src/Plain.php', 'class Plain { public function helper() {} }');
		$this->write('src/Contract.php', 'interface Contract {} class Implementer implements Contract {}');
		$this->write(
			'src/Anonymous.php',
			'class Holder { public function make() { return new class extends Plain2 {}; } }',
		);
		$this->write('src/Plain2.php', 'class Plain2 {}');
		$this->write('src/Twice.php', 'class Twice {}');
		$this->write('src/Twice2.php', 'if (!class_exists(Twice::class)) { class Twice {} }');
		$this->write(
			'src/Aliased.php',
			'class Aliased {} class_alias(Aliased::class, \'App\AliasName\'); class ViaAlias extends AliasName {}',
		);
		$this->write(
			'src/Foreign.php',
			'class ForeignBase {} class ForeignUser extends ForeignBase { use \Vendor\SomeTrait; }',
		);
		$this->write('src/Faked.php', 'class Faked { public function helper() {} public function kept() {} }');
		$this->write('src/Mocked.php', 'class Mocked { public function helper() {} }');
		$this->write('tests/FakeFaked.php', 'final class FakeFaked extends Faked { public function helper() {} }');
		$this->write(
			'tests/MockedTest.php',
			'class MockedTest { public function t($case) { $case->createMock(Mocked::class); } }',
		);
		FileSystem::createDir($this->dir . '/vendor/composer');
		FileSystem::write($this->dir . '/vendor/composer/installed.php', '<?php return [];');
		$this->write('vendor/acme/VendorChild.php', 'class VendorChild extends Plain {}');
		$this->write('tmp/Generated.php', 'class Generated extends Plain {}');
	}

	protected function tearDown(): void
	{
		putenv(
			$this->scanDirectories === false ? 'PHP_INI_SCAN_DIR' : 'PHP_INI_SCAN_DIR=' . $this->scanDirectories,
		);
		FileSystem::delete($this->dir);

		parent::tearDown();
	}

	public function testDirectTransitiveAnonymousAndAliasedSubclasses(): void
	{
		$hierarchy = $this->hierarchy();

		$base = $hierarchy->answer('App\Base', false);
		self::assertTrue($base->isDeclaredOnce());
		self::assertSame(['App\Child', 'App\GrandChild'], array_column($base->getSubclasses(), 'name'));
		self::assertSame(['App\Child'], array_column($base->getOverriders('helper'), 'name'));
		self::assertSame([], $base->getOverriders('other'));
		self::assertSame(['App\GrandChild'], array_column($base->getOverriders('trait'), 'name'));
		self::assertSame(['App\GrandChild'], array_column($base->getOverriders('DEEP'), 'name'));

		self::assertSame([], $hierarchy->answer('App\Plain', false)->getSubclasses());
		self::assertSame(
			['class@anonymous'],
			array_column($hierarchy->answer('App\Plain2', false)->getSubclasses(), 'name'),
		);
		self::assertSame(
			['App\Implementer'],
			array_column($hierarchy->answer('App\Contract', false)->getSubclasses(), 'name'),
		);
		self::assertSame(
			['App\ViaAlias'],
			array_column($hierarchy->answer('App\Aliased', false)->getSubclasses(), 'name'),
		);
		self::assertSame(
			['App\ViaAlias'],
			array_column($hierarchy->answer('App\AliasName', false)->getSubclasses(), 'name'),
		);
		self::assertFalse($hierarchy->answer('App\Twice', false)->isDeclaredOnce());
		self::assertSame([], $hierarchy->answer('App\Unknown', false)->getFiles());
	}

	public function testTheAncestorsOfAClassDeclaredOnceOutsideTestCode(): void
	{
		$hierarchy = $this->hierarchy();

		self::assertSame(['Vendor\SomeTrait', 'App\ForeignBase'], $hierarchy->ancestorsOf('App\foreignuser'));
		self::assertSame(['App\Contract'], $hierarchy->ancestorsOf('App\Implementer'));
		self::assertSame([], $hierarchy->ancestorsOf('App\Base'));
		foreach (['App\Twice', 'App\FakeFaked', 'App\AliasName', 'App\VendorChild', 'App\Missing'] as $unknown) {
			self::assertNull($hierarchy->ancestorsOf($unknown), $unknown);
		}
	}

	public function testAnUnknownTraitMayDeclareAnyMethod(): void
	{
		$foreign = $this->hierarchy()->answer('App\ForeignBase', false);
		self::assertSame(['App\ForeignUser'], array_column($foreign->getOverriders('anything'), 'name'));
		self::assertSame(['vendor\sometrait'], $foreign->getSubclasses()[0]['foreignTraits']);
	}

	public function testTestDoublesAreKeptApartFromProductionSubclasses(): void
	{
		$hierarchy = $this->hierarchy();

		$faked = $hierarchy->answer('App\Faked', false);
		self::assertSame([], $faked->getSubclasses());
		self::assertSame(['App\FakeFaked'], array_column($faked->getTestSubclasses(), 'name'));
		$counted = $hierarchy->answer('App\Faked', true);
		self::assertSame(['App\FakeFaked'], array_column($counted->getOverriders('helper'), 'name'));
		self::assertSame([], $counted->getOverriders('kept'));

		$mocked = $hierarchy->answer('App\Mocked', true);
		self::assertSame([], $mocked->getSubclasses());
		self::assertCount(1, $mocked->getDoubles());
		self::assertSame('createmock', $mocked->getDoubles()[0][1]);
		self::assertTrue($mocked->getDoubles()[0][3]);
		self::assertSame([], $mocked->getUnknownDoubles());
	}

	public function testVendorAndTmpDirectoriesAreNotScanned(): void
	{
		$files = $this->scannedFiles()->files();
		foreach ($files as $file) {
			self::assertStringNotContainsString($this->dir . '/vendor/', $file);
			self::assertStringNotContainsString($this->dir . '/tmp/', $file);
		}

		self::assertCount(17, $files);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideAnalyseAndScanEntries(): iterable
	{
		yield 'directory' => ['/src/Excluded'];
		yield 'directory with a trailing separator' => ['/src/Excluded/'];
		yield 'file' => ['/src/Excluded/Late.php'];
		yield 'pattern' => ['/src/*/L?te.php'];
		yield 'pattern of a directory' => ['/src/Exclu*'];
	}

	/**
	 * @dataProvider provideAnalyseAndScanEntries
	 */
	public function testAFileExcludedFromAnalysisAndScanningIsNotPartOfTheHierarchy(string $entry): void
	{
		$this->write('src/Excluded/Late.php', 'class Late extends Plain { public function helper() {} }');

		$hierarchy = $this->hierarchy(['analyseAndScan' => [$this->dir . $entry]]);
		self::assertSame([], $hierarchy->answer('App\Plain', false)->getSubclasses());
		self::assertSame([], $hierarchy->answer('App\Late', false)->getFiles());
		self::assertSame(17, $hierarchy->stats()['files']);
	}

	public function testAFileExcludedFromAnalysisOnlyStaysInTheHierarchy(): void
	{
		$this->write('src/Excluded/Late.php', 'class Late extends Plain { public function helper() {} }');

		$hierarchy = $this->hierarchy(['analyse' => [$this->dir . '/src/Excluded']]);
		self::assertSame(['App\Late'], array_column($hierarchy->answer('App\Plain', false)->getSubclasses(), 'name'));
		self::assertSame(18, $hierarchy->stats()['files']);

		$both = $this->hierarchy([
			'analyse' => [$this->dir . '/src/Excluded'],
			'analyseAndScan' => [$this->dir . '/src/Excluded/Late.php'],
		]);
		self::assertSame([], $both->answer('App\Plain', false)->getSubclasses());
	}

	public function testTestPathsAndScanDirectoriesFollowTheExclusion(): void
	{
		$this->write('lib/LibChild.php', 'class LibChild extends Plain {}');
		$this->write('lib/Old/OldChild.php', 'class OldChild extends Plain2 {}');
		$excludePaths = ['analyseAndScan' => [$this->dir . '/tests/FakeFaked.php', $this->dir . '/lib/Old']];

		$hierarchy = $this->hierarchy($excludePaths, [], [$this->dir . '/lib']);
		self::assertSame([], $hierarchy->answer('App\Faked', true)->getTestSubclasses());
		self::assertSame(
			['App\LibChild'],
			array_column($hierarchy->answer('App\Plain', false)->getSubclasses(), 'name'),
		);
		self::assertSame(
			['class@anonymous'],
			array_column($hierarchy->answer('App\Plain2', false)->getSubclasses(), 'name'),
		);
		self::assertSame(17, $hierarchy->stats()['files']);
	}

	public function testAFileListedByNameStaysAsPhpstanScansIt(): void
	{
		$this->write('src/Excluded/Late.php', 'class Late extends Plain { public function helper() {} }');
		$excludePaths = ['analyseAndScan' => [$this->dir . '/src/Excluded']];

		$hierarchy = $this->hierarchy($excludePaths, [$this->dir . '/src/Excluded/Late.php']);
		self::assertSame(['App\Late'], array_column($hierarchy->answer('App\Plain', false)->getSubclasses(), 'name'));
	}

	public function testAnExclusionMatchesThePathAsPhpstanWalksIt(): void
	{
		$this->write('src/Excluded/Late.php', 'class Late extends Plain { public function helper() {} }');
		symlink($this->dir . '/src', $this->dir . '/linked');

		$files = (new ScannedFiles(
			[$this->dir . '/linked'],
			ScanExcluders::of(['analyseAndScan' => [$this->dir . '/linked/Excluded']]),
		))->files();
		self::assertNotContains(realpath($this->dir . '/src/Excluded/Late.php'), $files);
		self::assertCount(15, $files);
	}

	public function testAnExclusionChangeMovesTheDigestWithoutTokenising(): void
	{
		$before = $this->digests();
		$this->write('src/Excluded/Late.php', 'class Late extends Plain { public function helper() {} }');
		$included = $this->digests();
		self::assertNotSame($before['App\Plain'], $included['App\Plain']);

		$excludePaths = ['analyseAndScan' => [$this->dir . '/src/Excluded']];
		self::assertSame($before, $this->digests(false, $excludePaths));
		self::assertSame($included, $this->digests(false, ['analyse' => [$this->dir . '/src/Excluded']]));

		$warm = $this->hierarchy($excludePaths);
		$warm->answer('App\Plain', false);
		self::assertSame(
			['files' => 17, 'directories' => 3, 'hashed' => 17, 'tokenised' => 0, 'snapshot' => false, 'snapshotWritten' => false],
			$warm->stats(),
		);
		self::assertSame($included, $this->digests());
	}

	public function testEvalAndAnUnreadableAliasAreNotRead(): void
	{
		$before = $this->digests();

		$this->write('src/Evil.php', 'eval("class X extends Plain {}"); class_alias($name, \'App\Other\');');
		$hierarchy = $this->hierarchy();
		self::assertSame([], $hierarchy->answer('App\Plain', false)->getSubclasses());
		self::assertSame(
			['App\Child', 'App\GrandChild'],
			array_column($hierarchy->answer('App\Base', false)->getSubclasses(), 'name'),
		);
		self::assertSame($before, $this->digests());
	}

	public function testADeclarationThatNeverRunsBesideAnAliasIsTheOriginal(): void
	{
		$before = $this->digests();
		$compat = 'class_alias(Plain::class, OldPlain::class);'
			. ' if (false) { class OldPlain extends Plain { public function helper() {} } }';
		foreach (['src/Plain.php' => 'class Plain { public function helper() {} } ', 'src/Compat.php' => ''] as $file => $prefix) {
			$this->write($file, $prefix . $compat);
			$hierarchy = $this->hierarchy();
			self::assertSame('App\Plain', $hierarchy->canonicalName('App\OldPlain'));
			self::assertSame('App\Unknown', $hierarchy->canonicalName('App\Unknown'));
			self::assertSame([], $hierarchy->answer('App\Plain', false)->getSubclasses());
			self::assertSame([], $hierarchy->answer('App\Plain', false)->getOverriders('helper'));
			$old = $hierarchy->answer('App\OldPlain', false);
			self::assertSame([realpath($this->dir . '/src/Plain.php')], $old->getFiles());
			self::assertSame('App\Plain', ($old->getDeclaration() ?? [])['name'] ?? null);
		}

		$digests = $this->digests();
		$this->write(
			'src/Compat.php',
			str_replace('helper() {}', 'helper() { return 1; } public function more() {}', $compat),
		);
		self::assertSame($digests, $this->digests());
		self::assertSame($before['App\Base'], $digests['App\Base']);

		$this->write('src/Real.php', 'class Real extends OldPlain {}');
		self::assertSame(
			['App\Real'],
			array_column($this->hierarchy()->answer('App\Plain', false)->getSubclasses(), 'name'),
		);
	}

	public function testTheAliasDigestMovesWhenAnAliasForOrOfTheNameAppearsOrGoes(): void
	{
		$names = ['App\Plain', 'App\OldPlain', 'app\oldplain', 'App\Base', 'App\Aliased', 'App\AliasName'];
		$before = $this->aliasDigests($names);
		self::assertSame($before['App\OldPlain'], $before['app\oldplain']);

		$this->write('src/Compat.php', 'class_alias(Plain::class, OldPlain::class);');
		$added = $this->aliasDigests($names);
		self::assertNotSame($before['App\Plain'], $added['App\Plain']);
		self::assertNotSame($before['App\OldPlain'], $added['App\OldPlain']);
		self::assertSame($before['App\Base'], $added['App\Base']);
		self::assertSame($before['App\Aliased'], $added['App\Aliased']);
		self::assertSame($before['App\AliasName'], $added['App\AliasName']);

		$this->write('src/Compat2.php', 'class_alias(OldPlain::class, Older::class);');
		$chained = $this->aliasDigests([...$names, 'App\Older']);
		self::assertNotSame($added['App\Plain'], $chained['App\Plain']);
		self::assertNotSame($added['App\OldPlain'], $chained['App\OldPlain']);
		self::assertSame('App\Plain', $this->hierarchy()->canonicalName('App\Older'));
		FileSystem::delete($this->dir . '/src/Compat2.php');

		$this->write('src/Unrelated.php', 'class Unrelated { public function m() { return 1; } }');
		self::assertSame($added, $this->aliasDigests($names));

		FileSystem::delete($this->dir . '/src/Compat.php');
		self::assertSame($before, $this->aliasDigests($names));

		$extension = new ClassHierarchyValueExtension($this->hierarchy());
		self::assertSame($before['App\OldPlain'], $extension->getValue('app\oldplain' . Finality::ALIASES));
	}

	public function testADeclarationThatNeverRunsIsNoClass(): void
	{
		$this->write('src/Dead.php', 'if (false) { class Dead extends Plain {} } return; class Late extends Plain {}');
		$this->write('src/Live.php', 'class Live {} if (false) { class LiveDead {} } interface LiveContract {}');
		$hierarchy = $this->hierarchy();
		self::assertSame([], $hierarchy->answer('App\Dead', false)->getFiles());
		self::assertSame([], $hierarchy->answer('App\Late', false)->getFiles());
		self::assertSame([], $hierarchy->answer('App\Plain', false)->getSubclasses());
		self::assertSame([], $hierarchy->declaredIn($this->dir . '/src/Dead.php'));
		self::assertSame(['app\live', 'app\livecontract'], $hierarchy->declaredIn($this->dir . '/src/Live.php'));
		self::assertNull($hierarchy->declaredIn($this->dir . '/vendor/acme/VendorChild.php'));
	}

	public function testAnUnreadableDoubleIsReported(): void
	{
		$this->write('tests/Dynamic.php', '$case->createMock($class);');
		self::assertCount(1, $this->hierarchy()->answer('App\Plain', true)->getUnknownDoubles());
	}

	public function testTheDigestMovesWithANewSubclassInANewFileOnlyForItsAncestors(): void
	{
		$before = $this->digests();

		$this->write('src/Late.php', 'class Late extends Plain { public function helper() {} }');
		$added = $this->digests();
		self::assertNotSame($before['App\Plain'], $added['App\Plain']);
		self::assertSame($before['App\Base'], $added['App\Base']);
		self::assertSame($before['App\Mocked'], $added['App\Mocked']);

		FileSystem::delete($this->dir . '/src/Late.php');
		self::assertSame($before, $this->digests());
	}

	public function testABodyEditKeepsTheDigestsAndAMethodDeclarationMovesItsAncestors(): void
	{
		$before = $this->digests();

		$this->write('src/Child.php', 'class Child extends Base { public function helper() { return 1; } }');
		self::assertSame($before, $this->digests());

		$this->write(
			'src/Child.php',
			'class Child extends Base { public function helper() {} public function other() {} }',
		);
		$after = $this->digests();
		self::assertNotSame($before['App\Base'], $after['App\Base']);
		self::assertSame($before['App\Plain'], $after['App\Plain']);
	}

	public function testAConstantRedeclaredInASubclassOrATraitMovesItsAncestors(): void
	{
		$before = $this->digests();

		$this->write('src/Child.php', 'class Child extends Base { const NAME = 1; public function helper() {} }');
		$after = $this->digests();
		self::assertNotSame($before['App\Base'], $after['App\Base']);
		self::assertSame($before['App\Plain'], $after['App\Plain']);
		self::assertSame(
			['NAME' => ['public', false]],
			$this->hierarchy()->answer('App\Base', false)->getSubclasses()[0]['constants'],
		);
		self::assertSame([], $this->hierarchy()->answer('App\Base', false)->getRedeclarers('OTHER'));

		$this->write('src/Deep.php', 'trait Deep { const DEEP = 1; public function deep() {} }');
		self::assertSame(
			['App\GrandChild'],
			array_column($this->hierarchy()->answer('App\Base', false)->getRedeclarers('DEEP'), 'name'),
		);
		self::assertSame(
			['App\ForeignUser'],
			array_column($this->hierarchy()->answer('App\ForeignBase', false)->getRedeclarers('ANY'), 'name'),
		);
	}

	public function testTheConcreteSubclassesWithWhatEachDeclares(): void
	{
		$this->write(
			'src/Shapes.php',
			'abstract class Shape { protected const SIDES = 0; abstract protected function area(): float; }'
			. ' abstract class Polygon extends Shape { use Named; }'
			. ' final class Square extends Polygon { public const SIDES = 4; protected function area(): float { return 1; } }'
			. ' trait Named { private function name() {} final public const KIND = 1; }',
		);
		$hierarchy = $this->hierarchy();

		$shape = $hierarchy->answer('App\Shape', false);
		self::assertSame(['App\Polygon', 'App\Square'], array_column($shape->getSubclasses(), 'name'));
		self::assertSame(['App\Square'], array_column($shape->getConcreteSubclasses(), 'name'));
		self::assertSame(
			[realpath($this->dir . '/src/Shapes.php')],
			array_column($shape->getConcreteSubclasses(), 'file'),
		);
		[$polygon, $square] = $shape->getSubclasses();
		self::assertSame(['name' => ['name', 'private', false, false, false]], $polygon['methods']);
		self::assertSame(['KIND' => ['public', true]], $polygon['constants']);
		self::assertSame('App\Shape', $polygon['parent']);
		self::assertSame(['area' => ['area', 'protected', false, false, false]], $square['methods']);
		self::assertSame(['SIDES' => ['public', false]], $square['constants']);

		$declaration = $shape->getDeclaration();
		self::assertNotNull($declaration);
		self::assertTrue($declaration['abstract']);
		self::assertSame(['area' => ['area', 'protected', false, true, false]], $declaration['methods']);
		self::assertSame(['SIDES' => ['protected', false]], $declaration['constants']);
		self::assertNull($hierarchy->answer('App\Twice', false)->getDeclaration());
		self::assertSame(
			['App\Implementer'],
			array_column($hierarchy->answer('App\Contract', false)->getConcreteSubclasses(), 'name'),
		);
	}

	public function testATraitAdaptationChangesWhatTheClassDeclares(): void
	{
		$this->write(
			'src/Adapted.php',
			'abstract class Adapted {}'
			. ' trait Hidden { protected function m() {} private static function s() {} abstract public function a(); }'
			. ' class AdaptedChild extends Adapted { use Hidden, \\Vendor\\SomeTrait {'
			. ' m as public; s as protected aliased; m as copy; a as final; Hidden::m as private kept; foreign as other; } }',
		);

		$child = $this->hierarchy()->answer('App\Adapted', false)->getSubclasses()[0];
		self::assertSame(
			[
				'a' => ['a', 'public', true, true, false],
				'aliased' => ['aliased', 'protected', false, false, true],
				'copy' => ['copy', 'protected', false, false, false],
				'kept' => ['kept', 'private', false, false, false],
				'm' => ['m', 'public', false, false, false],
				'other' => ['other', 'public', false, false, false],
				's' => ['s', 'private', false, false, true],
			],
			$child['methods'],
		);
	}

	public function testWhetherConstructingASubclassRunsTheConstructor(): void
	{
		$this->write('src/Built.php', 'class Built { public function __construct() {} }');
		$this->write(
			'src/Calling.php',
			'class Calling extends Built { public function __construct() { parent::__construct(); } }',
		);
		$this->write('src/Inheriting.php', 'class Inheriting extends Calling {}');
		$this->write('src/Skipping.php', 'class Skipping extends Built { public function __construct() {} }');
		$this->write(
			'src/BelowSkipping.php',
			'class BelowSkipping extends Skipping { public function __construct() { parent::__construct(); } }',
		);
		$this->write('src/Traited.php', 'class Traited extends Built { use Constructing; }');
		$this->write(
			'src/Constructing.php',
			'trait Constructing { public function __construct() { parent::__construct(); } }',
		);
		$this->write(
			'src/Foreign.php',
			'class ForeignBase {} class ForeignUser extends ForeignBase { use \Vendor\SomeTrait; }',
		);
		$this->write('src/ForeignChild.php', 'class ForeignChild extends ForeignUser {}');
		$this->write('tests/BuiltTest.php', '$case->createMock(Built::class); $case->createTestProxy(Calling::class);');
		$hierarchy = $this->hierarchy();

		$built = $hierarchy->answer('App\Built', true);
		$runs = [];
		foreach ($built->getSubclasses() as $subclass) {
			$runs[$subclass['name']] = $subclass['runsConstructor'];
		}

		self::assertSame(
			[
				'App\BelowSkipping' => false,
				'App\Calling' => true,
				'App\Inheriting' => true,
				'App\Skipping' => false,
				'App\Traited' => false,
			],
			self::sorted($runs),
		);
		self::assertSame(
			['App\Skipping', 'App\Traited', 'App\BelowSkipping'],
			array_column($built->getConstructorSkippers(), 'name'),
		);
		self::assertSame(['createmock'], array_column($built->getConstructorSkippingDoubles(), 1));
		self::assertCount(2, $built->getDoubles());
		self::assertSame(
			['App\ForeignUser', 'App\ForeignChild'],
			array_column($hierarchy->answer('App\ForeignBase', false)->getConstructorSkippers(), 'name'),
		);
	}

	public function testThePropertiesSubclassesWriteMoveOnlyTheWritesDigest(): void
	{
		$this->write('src/Child.php', 'class Child extends Base { public function helper() { $this->written = 1; } }');
		$before = $this->hierarchy()->answer('App\Base', false);
		self::assertSame(['App\Child'], array_column($before->getWriters('written'), 'name'));
		self::assertSame([], $before->getWriters('other'));
		self::assertSame(
			['App\ForeignUser'],
			array_column($this->hierarchy()->answer('App\ForeignBase', false)->getWriters('x'), 'name'),
		);

		$this->write(
			'src/Child.php',
			'class Child extends Base { public function helper() { $this->written = 1; $this->other[] = 2; } }',
		);
		$after = $this->hierarchy()->answer('App\Base', false);
		self::assertSame($before->getDigest(), $after->getDigest());
		self::assertNotSame($before->getWritesDigest(), $after->getWritesDigest());
		self::assertSame(['App\Child'], array_column($after->getWriters('other'), 'name'));

		$hierarchy = $this->hierarchy();
		$values = new ClassHierarchyValueExtension($hierarchy);
		self::assertSame($after->getWritesDigest(), $values->getValue('app\base' . Finality::WRITES));
		self::assertSame($after->getDigest(), $values->getValue('app\base'));
		self::assertSame(
			$hierarchy->answer('App\Base', true)->getWritesDigest(),
			$values->getValue('app\base' . Finality::TESTS . Finality::WRITES),
		);

		$this->write('src/Child.php', 'class Child extends Base { public function helper() { $this->$name = 1; } }');
		self::assertSame(
			['App\Child'],
			array_column($this->hierarchy()->answer('App\Base', false)->getWriters('any'), 'name'),
		);
	}

	public function testAClassWhoseNameIsNotValidUtf8IsAskedAboutByItsKey(): void
	{
		$this->write('src/Mesto.php', "class M\xECsto {} class Msto {}");
		$key = SentText::encode("app\\m\xECsto");
		$before = (new ClassHierarchyValueExtension($this->hierarchy()))->getValue($key);

		$this->write('src/Praha.php', "class Praha extends M\xECsto {}");
		$hierarchy = $this->hierarchy();
		$after = (new ClassHierarchyValueExtension($hierarchy))->getValue($key);

		self::assertNotSame($before, $after);
		self::assertSame($hierarchy->answer("App\\M\xECsto", false)->getDigest(), $after);
	}

	public function testThePropertiesSubclassesAccessMoveOnlyTheWritesDigest(): void
	{
		$this->write(
			'src/Child.php',
			'class Child extends Base { public function helper() { $this->form->addText(); } }',
		);
		$this->write('src/Helping.php', 'trait Helping { use Deep; public function trait() { return $this->held; } }');
		$before = $this->hierarchy()->answer('App\Base', false);
		self::assertSame([], $before->getWriters('form'));
		self::assertSame(['App\Child'], array_column($before->getAccessors('form'), 'name'));
		self::assertSame(['App\GrandChild'], array_column($before->getAccessors('held'), 'name'));
		self::assertSame([], $before->getAccessors('addText'));
		self::assertSame(
			['App\ForeignUser'],
			array_column($this->hierarchy()->answer('App\ForeignBase', false)->getAccessors('x'), 'name'),
		);

		$this->write(
			'src/Child.php',
			'class Child extends Base { public function helper() { $this->form->addText(); return $this->other; } }',
		);
		$after = $this->hierarchy()->answer('App\Base', false);
		self::assertSame($before->getDigest(), $after->getDigest());
		self::assertNotSame($before->getWritesDigest(), $after->getWritesDigest());
		self::assertSame(['App\Child'], array_column($after->getAccessors('other'), 'name'));

		$this->write(
			'src/Child.php',
			'class Child extends Base { public function helper() { $this->form->addText(); } }',
		);
		self::assertSame($before->getWritesDigest(), $this->hierarchy()->answer('App\Base', false)->getWritesDigest());
	}

	/**
	 * @param array<string, bool> $map
	 * @return array<string, bool>
	 */
	private static function sorted(array $map): array
	{
		ksort($map);

		return $map;
	}

	public function testAMockMovesTheDigestOnlyWhenTestsCount(): void
	{
		$before = $this->digests();
		$beforeWithTests = $this->digests(true);

		$this->write('tests/PlainTest.php', '$case->createMock(Plain::class);');
		self::assertSame($before['App\Plain'], $this->digests()['App\Plain']);
		self::assertNotSame($beforeWithTests['App\Plain'], $this->digests(true)['App\Plain']);
	}

	public function testAWarmBuildTokenisesNothingAndHashesEveryScannedFile(): void
	{
		$cold = $this->hierarchy();
		$cold->answer('App\Base', false);
		self::assertSame(
			['files' => 17, 'directories' => 2, 'hashed' => 17, 'tokenised' => 17, 'snapshot' => false, 'snapshotWritten' => false],
			$cold->stats(),
		);

		$warm = $this->hierarchy();
		$warm->answer('App\Base', false);
		self::assertSame(
			['files' => 17, 'directories' => 2, 'hashed' => 17, 'tokenised' => 0, 'snapshot' => false, 'snapshotWritten' => false],
			$warm->stats(),
		);
	}

	public function testThePreparingProcessNamesTheSnapshotInAnIniFileOfTheScanDirectoriesAndReadsItNot(): void
	{
		$hierarchy = $this->hierarchy();
		$hierarchy->prepare();
		$reference = (string) $hierarchy->reference();
		self::assertStringStartsWith(getmypid() . ':', $reference);
		self::assertFileExists(substr($reference, strlen(getmypid() . ':')));

		$directory = $this->dir . '/var/hierarchy/orisai-trace-ini-' . getmypid();
		self::assertSame(
			ClassHierarchy::WORKER_SETTING . " = '" . $reference . "'\n",
			file_get_contents($directory . '/orisai-trace.ini'),
		);
		self::assertStringEndsWith($directory, (string) getenv('PHP_INI_SCAN_DIR'));
		self::assertFalse($this->hierarchy()->stats()['snapshot']);
	}

	/**
	 * @return iterable<string, array{string|false, string|null, string}>
	 */
	public static function provideScanDirectories(): iterable
	{
		$own = '/tmp/hierarchy/orisai-trace-ini-2';

		yield 'unset' => [false, null, 'PHP_INI_SCAN_DIR'];
		yield 'unset, the compiled-in directory kept' => [false, $own, 'PHP_INI_SCAN_DIR=' . PATH_SEPARATOR . $own];
		yield 'empty' => ['', null, 'PHP_INI_SCAN_DIR='];
		yield 'empty, nothing scanned besides' => ['', $own, 'PHP_INI_SCAN_DIR=' . $own];
		yield 'another process\'s replaced' => [
			PATH_SEPARATOR . '/tmp/other/orisai-trace-ini-1',
			$own,
			'PHP_INI_SCAN_DIR=' . PATH_SEPARATOR . $own,
		];

		yield 'another process\'s withdrawn' => [PATH_SEPARATOR . '/tmp/other/orisai-trace-ini-1', null, 'PHP_INI_SCAN_DIR'];
		yield 'the rest kept' => [
			'/etc/php' . PATH_SEPARATOR . '/tmp/other/orisai-trace-ini-1' . PATH_SEPARATOR . '/etc/orisai-trace-ini-x',
			null,
			'PHP_INI_SCAN_DIR=/etc/php' . PATH_SEPARATOR . '/etc/orisai-trace-ini-x',
		];
	}

	/**
	 * @param string|false $current
	 *
	 * @dataProvider provideScanDirectories
	 */
	public function testTheScanDirectoriesNameOneSnapshotOnly($current, ?string $own, string $expected): void
	{
		self::assertSame($expected, ClassHierarchy::scanDirectories($current, $own));
	}

	public function testARunWithTheSameInputsReusesTheSnapshot(): void
	{
		$first = $this->hierarchy();
		$first->prepare();
		$path = (string) $first->reference();
		self::assertTrue($first->stats()['snapshotWritten']);

		$digest = $first->answer('App\Base', true)->getDigest();
		foreach ((array) glob($this->dir . '/var/hierarchy/hierarchy-facts-*.ser') as $facts) {
			FileSystem::delete((string) $facts);
		}

		$second = $this->hierarchy();
		$second->prepare();
		self::assertSame(0, $second->stats()['tokenised']);
		self::assertSame($digest, $second->answer('App\Base', true)->getDigest());
		self::assertFalse($second->stats()['snapshotWritten']);
		self::assertSame($path, (string) $second->reference());

		$this->write('src/Added.php', 'class Added extends Base {}');
		$changed = $this->hierarchy();
		$changed->prepare();
		self::assertTrue($changed->stats()['snapshotWritten']);
		self::assertNotSame($path, (string) $changed->reference());
	}

	/**
	 * @param list<string> $names
	 * @return array<string, string>
	 */
	private function aliasDigests(array $names): array
	{
		$hierarchy = $this->hierarchy();
		$digests = [];
		foreach ($names as $name) {
			$digests[$name] = $hierarchy->aliasDigest($name);
		}

		return $digests;
	}

	/**
	 * @param array{analyse?: array<int, string>, analyseAndScan?: array<int, string>} $excludePaths
	 * @return array<string, string>
	 */
	private function digests(bool $withTests = false, array $excludePaths = []): array
	{
		$hierarchy = $this->hierarchy($excludePaths);
		$digests = [];
		foreach (['App\Base', 'App\Plain', 'App\Mocked'] as $class) {
			$digests[$class] = $hierarchy->answer($class, $withTests)->getDigest();
		}

		return $digests;
	}

	public function testTheEditedCopyOfAFileIsReadInsteadOfIt(): void
	{
		$this->write('editor/copy.php', 'class Child extends Plain { public function helper() {} }');
		$edited = $this->hierarchy([], [], [], $this->replacement('src/Child.php'));

		self::assertSame([], $edited->answer('App\Base', false)->getSubclasses());
		self::assertSame(
			['App\Child', 'App\GrandChild'],
			array_column($edited->answer('App\Plain', false)->getSubclasses(), 'name'),
		);
		self::assertSame(
			['App\Child', 'App\GrandChild'],
			array_column($this->hierarchy()->answer('App\Base', false)->getSubclasses(), 'name'),
			'the store holds the saved file for the run after',
		);
	}

	public function testTheDigestsOfAnEditedCopyAreThoseOfTheFileSavedWithIt(): void
	{
		$this->write('editor/copy.php', 'class Child extends Plain { public function helper() {} }');
		$this->write('editor/test.php', 'final class FakeFaked extends Faked { public function kept() {} }');
		$classes = ['App\Base', 'App\Plain', 'App\Child', 'App\Faked'];
		$child = $this->hierarchy([], [], [], $this->replacement('src/Child.php'));
		$childDigests = $this->digestsOf($child, $classes);
		$test = $this->hierarchy([], [], [], $this->replacement('tests/FakeFaked.php', 'editor/test.php'));
		$testDigests = $this->digestsOf($test, $classes);

		$saved = (string) file_get_contents($this->dir . '/src/Child.php');
		FileSystem::write($this->dir . '/src/Child.php', (string) file_get_contents($this->dir . '/editor/copy.php'));
		self::assertSame($this->digestsOf($this->hierarchy(), $classes), $childDigests);

		FileSystem::write($this->dir . '/src/Child.php', $saved);
		FileSystem::write(
			$this->dir . '/tests/FakeFaked.php',
			(string) file_get_contents($this->dir . '/editor/test.php'),
		);
		self::assertSame($this->digestsOf($this->hierarchy(), $classes), $testDigests);
	}

	/**
	 * @param list<string> $classes
	 * @return array<string, string>
	 */
	private function digestsOf(ClassHierarchy $hierarchy, array $classes): array
	{
		$digests = [];
		foreach ($classes as $class) {
			$digests[$class] = $hierarchy->answer($class, true)->getDigest();
		}

		return $digests;
	}

	private function replacement(string $file, string $copy = 'editor/copy.php'): FileReplacement
	{
		return new FileReplacement($this->dir . '/' . $file, $this->dir . '/' . $copy);
	}

	/**
	 * @param array{analyse?: array<int, string>, analyseAndScan?: array<int, string>} $excludePaths
	 * @param list<string> $scanFiles
	 * @param list<string> $scanDirectories
	 */
	private function hierarchy(
		array $excludePaths = [],
		array $scanFiles = [],
		array $scanDirectories = [],
		?FileReplacement $replacement = null
	): ClassHierarchy
	{
		$hashes = new FileHashes($replacement);

		return new ClassHierarchy(
			$this->scannedFiles($excludePaths, $scanFiles, $scanDirectories, $replacement),
			new HierarchyFactsStore($this->dir . '/var/hierarchy', $hashes, 'test'),
			new TestCode(
				null,
				[$this->dir . '/tests'],
				new PackageType('closed'),
				ProjectInstalledVersions::fromRawData([], 'none'),
				$this->dir,
				$replacement,
			),
			null,
			$this->dir . '/var/hierarchy',
			null,
			$replacement,
		);
	}

	/**
	 * @param array{analyse?: array<int, string>, analyseAndScan?: array<int, string>} $excludePaths
	 * @param list<string> $scanFiles
	 * @param list<string> $scanDirectories
	 */
	private function scannedFiles(
		array $excludePaths = [],
		array $scanFiles = [],
		array $scanDirectories = [],
		?FileReplacement $replacement = null
	): ScannedFiles
	{
		$scanFiles[] = $this->dir . '/vendor/acme/VendorChild.php';

		return ScannedFiles::create(
			[$this->dir . '/src', $this->dir . '/vendor', $this->dir . '/tmp'],
			$scanFiles,
			$scanDirectories,
			[$this->dir . '/tests'],
			['php'],
			$this->dir . '/tmp',
			ScanExcluders::of($excludePaths),
			$replacement,
		);
	}

	private function write(string $file, string $code): void
	{
		FileSystem::write($this->dir . '/' . $file, "<?php\nnamespace App;\n" . $code . "\n");
	}

}
