<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures;

final class ComposerOneLine { public static function run(int $value): void { mark('first'); } } final class ComposerOneLineToo { public static function run(int $value): void { mark('second'); ComposerOneLine::run($value); } }

function composerOneLine(int $value): void { mark('firstFunction'); } function composerOneLineToo(int $value): void { mark('secondFunction'); composerOneLine($value); }
