<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_merge;
use function constant;
use function count;
use function defined;
use function file_get_contents;
use function in_array;
use function is_array;
use function is_dir;
use function ltrim;
use function preg_match_all;
use function sort;
use function sprintf;
use function str_replace;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function substr_count;
use function token_get_all;
use const PREG_OFFSET_CAPTURE;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_DOC_COMMENT;
use const T_ENCAPSED_AND_WHITESPACE;
use const T_NS_SEPARATOR;
use const T_STRING;
use const T_USE;
use const T_WHITESPACE;

final class BoundaryTest extends TestCase
{

	private const Forbidden = [
		'Nette',
		'Latte',
		'Kdyby',
		'Symfony',
		'Doctrine',
		'OriPhpstan\Nette',
		'OriPhpstan\Spaghetti',
	];

	private const ForbiddenInText = '~(?<![\w\\\\])\\\\{0,2}((?:Nette|Latte|Kdyby|OriPhpstan\\\\{1,2}(?:Nette|Spaghetti))(?:\\\\{1,2}\w+)+)~i';

	public function testTheTracingCoreReferencesNoFrameworkAndNoDependent(): void
	{
		self::assertSame([], self::scan(__DIR__ . '/../../../src/'));
	}

	public function testTheConfigurationNamesNoFrameworkAndNoDependent(): void
	{
		$references = [];
		foreach (self::textReferences((string) file_get_contents(__DIR__ . '/../../../extension.neon'), 1) as [$line, $name]) {
			$references[] = sprintf('extension.neon:%d %s', $line, $name);
		}

		self::assertSame([], $references);
		self::assertStringNotContainsString('orisai.nette', (string) file_get_contents(__DIR__ . '/../../../extension.neon'));
	}

	public function testTheScanFindsEveryKindOfReference(): void
	{
		self::assertSame(
			[
				'References.php:5 Nette\Utils\Strings',
				'References.php:6 Latte',
				'References.php:7 Kdyby\Replicator',
				'References.php:9 OriPhpstan\Spaghetti\Seam\AnalysisRuntime',
				'References.php:12 OriPhpstan\Nette\Tracing\VendorBoundary',
				'References.php:18 Nette\Forms\Form',
				'References.php:21 Latte\Engine',
				'References.php:23 Nette\Application\UI\Presenter',
				'References.php:25 Nette\Http\Request',
			],
			self::scan(__DIR__ . '/Fixtures/'),
		);
	}

	/**
	 * @return list<string>
	 */
	private static function scan(string $directory): array
	{
		if (!is_dir($directory)) {
			return [];
		}

		$files = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
				$files[] = substr($file->getPathname(), strlen($directory));
			}
		}

		sort($files);

		$found = [];
		foreach ($files as $relative) {
			foreach (self::references((string) file_get_contents($directory . $relative)) as [$line, $name]) {
				$found[] = sprintf('%s:%d %s', $relative, $line, $name);
			}
		}

		return $found;
	}

	/**
	 * @return list<array{int, string}>
	 */
	private static function references(string $code): array
	{
		$nameTokens = [T_STRING, T_NS_SEPARATOR];
		foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE'] as $constant) {
			if (defined($constant)) {
				$nameTokens[] = constant($constant);
			}
		}

		$references = [];
		$tokens = token_get_all($code);
		$count = count($tokens);
		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			if (!is_array($token)) {
				continue;
			}

			[$type, $text, $line] = $token;
			if (in_array($type, [T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
				$references = array_merge($references, self::textReferences($text, $line));

				continue;
			}

			if (!in_array($type, $nameTokens, true)) {
				continue;
			}

			$name = '';
			while ($i < $count && is_array($tokens[$i]) && in_array($tokens[$i][0], $nameTokens, true)) {
				$name .= $tokens[$i][1];
				$i++;
			}

			$i--;
			$name = ltrim($name, '\\');
			if ((strpos($name, '\\') !== false || self::isImport($tokens, $i)) && self::isForbidden($name)) {
				$references[] = [$line, $name];
			}
		}

		return $references;
	}

	/**
	 * @param array<int, array{int, string, int}|string> $tokens
	 */
	private static function isImport(array $tokens, int $nameStart): bool
	{
		for ($i = $nameStart - 1; $i >= 0; $i--) {
			$token = $tokens[$i];
			if (is_array($token) && $token[0] === T_WHITESPACE) {
				continue;
			}

			return is_array($token) && $token[0] === T_USE;
		}

		return false;
	}

	private static function isForbidden(string $name): bool
	{
		$name = strtolower($name);
		foreach (self::Forbidden as $root) {
			$root = strtolower($root);
			if ($name === $root || strpos($name, $root . '\\') === 0) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<array{int, string}>
	 */
	private static function textReferences(string $text, int $line): array
	{
		$references = [];
		if (preg_match_all(self::ForbiddenInText, $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
			foreach ($matches[1] as [$match, $offset]) {
				$references[] = [
					$line + substr_count(substr($text, 0, $offset), "\n"),
					str_replace('\\\\', '\\', $match),
				];
			}
		}

		return $references;
	}

}
