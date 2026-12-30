<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use Generator;
use OriPhpstan\Trace\Support\SentText;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function json_decode;
use function json_encode;
use const JSON_INVALID_UTF8_IGNORE;
use const JSON_THROW_ON_ERROR;

final class SentTextTest extends BaseTestCase
{

	/**
	 * @param mixed $data
	 *
	 * @dataProvider provideData
	 */
	public function testTheDataArriveAsSent($data, bool $isAsWritten): void
	{
		$encoded = SentText::encode($data);

		self::assertSame($isAsWritten, $encoded === $data);
		self::assertSame($data, SentText::decode(self::sent($encoded)));
	}

	/**
	 * @return Generator<string, array{mixed, bool}>
	 */
	public function provideData(): Generator
	{
		yield 'nothing' => [null, true];
		yield 'a number' => [1, true];
		yield 'a printable text' => ['Příliš', true];
		yield 'a list' => [['a', 1, true, null, ['b' => ['c']]], true];
		yield 'an unprintable text' => ["A\xE9", false];
		yield 'an unprintable text below' => [['a', ['b' => ["A\xE9", 2]]], false];
		yield 'an unprintable key' => [["A\xE9" => 'a', 3 => 'b'], false];
		yield 'a text written as an encoded one' => ["\0base64:QQ==", false];
	}

	/**
	 * @dataProvider provideTexts
	 */
	public function testAFindingShowsTheBytesItCannotPrint(string $text, string $readable): void
	{
		self::assertSame($readable, SentText::readable($text));
		self::assertSame($readable, self::sent(SentText::readable($text)));
	}

	/**
	 * @return Generator<string, array{string, string}>
	 */
	public function provideTexts(): Generator
	{
		yield 'nothing' => ['', ''];
		yield 'a printable text' => ["Příliš\n €", "Příliš\n €"];
		yield 'a byte of another encoding' => ["Variable \$m\xECsto\n", "Variable \$m\\xECsto\n"];
		yield 'beside printable ones' => ["\xE8ř\xF8€\xFF\u{1f600}\x80", "\\xE8ř\\xF8€\\xFF\u{1f600}\\x80"];
		yield 'a character cut in the middle' => ["a\xE2\x82", 'a\xE2\x82'];
		yield 'an overlong form and a surrogate' => ["\xC0\x80 \xED\xA0\x80", '\xC0\x80 \xED\xA0\x80'];
	}

	/**
	 * @dataProvider provideTexts
	 */
	public function testAPrintedTextLacksTheBytesPhpstanCannotSend(string $text): void
	{
		self::assertSame(self::sent($text), SentText::printable($text));
	}

	/**
	 * What the main process gets of the data a worker returns.
	 *
	 * @param mixed $data
	 * @return mixed
	 */
	private static function sent($data)
	{
		return json_decode(
			json_encode($data, JSON_INVALID_UTF8_IGNORE | JSON_THROW_ON_ERROR),
			true,
			512,
			JSON_THROW_ON_ERROR,
		);
	}

}
