<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Outside;

function composerOutside1(int $value): void { composerOutside2($value); }
function composerOutside2(int $value): void { composerOutside3($value); }
function composerOutside3(int $value): void { composerOutside4($value); }
function composerOutside4(int $value): void { composerOutside5($value); }
function composerOutside5(int $value): void { composerOutside6($value); }
function composerOutside6(int $value): void { composerOutside7($value); }
function composerOutside7(int $value): void { composerOutside8($value); }
function composerOutside8(int $value): void { composerOutside9($value); }
function composerOutside9(int $value): void { mark('deepFunction'); }
