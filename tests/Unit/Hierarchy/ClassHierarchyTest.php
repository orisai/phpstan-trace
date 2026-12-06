<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use function array_column;
use function getmypid;
use function putenv;
use function sys_get_temp_dir;
use function uniqid;

final class ClassHierarchyTest extends BaseTestCase
{

	private string $dir;

	protected function setUp(): void
	{
		parent::setUp();

		$this->dir = sys_get_temp_dir() . '/class-hierarchy-' . getmypid() . '-' . uniqid();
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
		putenv(ClassHierarchy::ENVIRONMENT);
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
		self::assertTrue($base->isComplete());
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

	public function testEvalAndAnUnreadableAliasMakeTheIndexIncomplete(): void
	{
		$this->write('src/Evil.php', 'eval("class X extends Plain {}");');
		self::assertFalse($this->hierarchy()->answer('App\Plain', false)->isComplete());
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
			['files' => 17, 'directories' => 2, 'hashed' => 17, 'tokenised' => 17, 'snapshot' => false],
			$cold->stats(),
		);

		$warm = $this->hierarchy();
		$warm->answer('App\Base', false);
		self::assertSame(
			['files' => 17, 'directories' => 2, 'hashed' => 17, 'tokenised' => 0, 'snapshot' => false],
			$warm->stats(),
		);
	}

	public function testAnotherProcessReadsTheSnapshotOfThePreparingProcess(): void
	{
		$hierarchy = $this->hierarchy();
		$hierarchy->prepare();
		$own = $this->hierarchy();
		self::assertFalse($own->stats()['snapshot']);

		putenv(ClassHierarchy::ENVIRONMENT . '=1:' . $this->dir . '/var/hierarchy/snapshot-' . getmypid() . '.ser');
		$worker = $this->hierarchy();
		self::assertSame(
			['files' => 17, 'directories' => 0, 'hashed' => 0, 'tokenised' => 0, 'snapshot' => true],
			$worker->stats(),
		);
		self::assertSame(
			$hierarchy->answer('App\Base', false)->getDigest(),
			$worker->answer('App\Base', false)->getDigest(),
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function digests(bool $withTests = false): array
	{
		$hierarchy = $this->hierarchy();
		$digests = [];
		foreach (['App\Base', 'App\Plain', 'App\Mocked'] as $class) {
			$digests[$class] = $hierarchy->answer($class, $withTests)->getDigest();
		}

		return $digests;
	}

	private function hierarchy(): ClassHierarchy
	{
		$hashes = new FileHashes();

		return new ClassHierarchy(
			$this->scannedFiles(),
			new HierarchyFactsStore($this->dir . '/var/hierarchy', $hashes, 'test'),
			new TestCode(
				null,
				[$this->dir . '/tests'],
				new PackageType('closed'),
				ProjectInstalledVersions::fromRawData([], 'none'),
				$this->dir,
			),
			null,
			$this->dir . '/var/hierarchy',
		);
	}

	private function scannedFiles(): ScannedFiles
	{
		return ScannedFiles::create(
			[$this->dir . '/src', $this->dir . '/vendor', $this->dir . '/tmp'],
			[$this->dir . '/vendor/acme/VendorChild.php'],
			[],
			[$this->dir . '/tests'],
			['php'],
			$this->dir . '/tmp',
		);
	}

	private function write(string $file, string $code): void
	{
		FileSystem::write($this->dir . '/' . $file, "<?php\nnamespace App;\n" . $code . "\n");
	}

}
