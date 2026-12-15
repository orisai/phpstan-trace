<?php declare(strict_types = 1);

$replaced = new stdClass();
settype($nested, 'array');
$closure = static function () use (&$nested): void {
};
