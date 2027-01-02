<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\FilePaths;
use PHPUnit\Framework\TestCase;

/**
 * @group windows
 */
final class FilePathsTest extends TestCase
{

	/**
	 * @return iterable<string, array{string, string, string}>
	 */
	public static function provideRelative(): iterable
	{
		yield 'a file of the directory' => ['/app', '/app/src/a.php', 'src/a.php'];
		yield 'a directory named as the root' => ['/app', '/app/lib/app/a.php', 'lib/app/a.php'];
		yield 'a file outside' => ['/app', '/application/a.php', '/application/a.php'];
		yield 'another case' => ['/app', '/App/a.php', '/App/a.php'];
		yield 'steps up' => ['/app', '/app/src/../a.php', 'a.php'];
		yield 'a phar' => ['phar:///app.phar', 'phar:///app.phar/src/a.php', 'src/a.php'];
		yield 'a drive' => ['C:\\app', 'C:\\app\\src\\a.php', 'src/a.php'];
		yield 'a drive, mixed separators' => ['C:/app', 'C:\\app\\src/templates/../a.php', 'src/a.php'];
		yield 'a drive, another case' => ['C:\\App', 'c:\\app\\Src\\A.php', 'Src/A.php'];
		yield 'a drive, a file outside' => ['C:\\app', 'D:\\app\\a.php', 'D:/app/a.php'];
	}

	/**
	 * @dataProvider provideRelative
	 */
	public function testRelative(string $directory, string $file, string $expected): void
	{
		self::assertSame($expected, FilePaths::relative($directory, $file));
	}

	/**
	 * @return iterable<string, array{string, string, string, string}>
	 */
	public static function provideAbsolute(): iterable
	{
		yield 'a relative path' => ['/app', 'src/a.php', '/', '/app/src/a.php'];
		yield 'the directory' => ['/app', '', '/', '/app'];
		yield 'an absolute path' => ['/app', '/lib/a.php', '/', '/lib/a.php'];
		yield 'a drive, a relative path' => ['C:\\app', '../src/a.php', '\\', 'C:\\src\\a.php'];
		yield 'a drive, an absolute path' => ['C:\\app', 'D:/lib\\a.php', '\\', 'D:\\lib\\a.php'];
		yield 'a drive, a phar' => ['C:\\app', 'phar://C:/a.phar/a.php', '\\', 'phar://C:\\a.phar\\a.php'];
	}

	/**
	 * @dataProvider provideAbsolute
	 */
	public function testAbsolute(string $directory, string $path, string $separator, string $expected): void
	{
		self::assertSame($expected, FilePaths::absolute($directory, $path, $separator));
	}

	public function testIsAbsolute(): void
	{
		foreach (['/a.php', '\\a.php', 'C:\\a.php', 'c:/a.php', 'C:', 'phar:///a.phar/a.php'] as $path) {
			self::assertTrue(FilePaths::isAbsolute($path), $path);
		}

		foreach (['', 'a.php', './a.php', '../a.php', 'src/a:b.php', 'a:b.php'] as $path) {
			self::assertFalse(FilePaths::isAbsolute($path), $path);
		}
	}

	public function testInnermost(): void
	{
		$directories = ['outer' => '/app', 'inner' => '/app/lib', 'drive' => 'C:/app/lib'];

		self::assertSame('outer', FilePaths::innermost($directories, '/app/a.php'));
		self::assertSame('inner', FilePaths::innermost($directories, '/app/lib/a.php'));
		self::assertSame('inner', FilePaths::innermost($directories, '/app/lib'));
		self::assertSame('outer', FilePaths::innermost($directories, '/app/library/a.php'));
		self::assertSame('drive', FilePaths::innermost($directories, FilePaths::normalized('C:\\app\\lib\\a.php')));
		self::assertNull(FilePaths::innermost($directories, '/a.php'));
	}

}
