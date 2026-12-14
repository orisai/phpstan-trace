<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use function array_pop;
use function count;
use function implode;
use function mt_rand;
use function sprintf;
use function str_repeat;
use const PHP_VERSION_ID;

/**
 * Small function bodies of every construct the control flow models, generated from a seed. Conditions, subjects and
 * iterations come from inputs (`Probe`), each write's value is a token Probe logs before the write (a call, or a literal
 * written by a statement that cannot throw), each marker logs itself and the value of a variable.
 */
final class GeneratedBodies
{

	public const NAMESPACE = 'GeneratedFlow';

	/** @var array<string, string> token => variable it writes ('' for none) */
	public array $tokens = [];

	private int $id = 0;

	/** @var list<bool> whether each loop around is a switch */
	private array $loops = [];

	private int $tries = 0;

	private int $statements = 0;

	private bool $literals;

	/**
	 * With literals, some conditions, subjects and iterated arrays are literals PHPStan decides (`if (false)`,
	 * `foreach ([1, 2] …)`, `match (1)`), and some loops surely run once (`$f = true; while ($f || …) { $f = false; …`).
	 */
	public function __construct(bool $literals = false)
	{
		$this->literals = $literals;
	}

	public function body(string $name, int $depth): string
	{
		$this->loops = [];
		$this->tries = 0;
		$this->statements = 0;

		return sprintf("function %s() {\n%s}\n", $name, $this->block($depth, 1));
	}

	public static function code(string $functions): string
	{
		return sprintf("namespace %s;\n\nuse %s;\n\n%s", self::NAMESPACE, Probe::class, $functions);
	}

	private function block(int $depth, int $indent): string
	{
		$code = '';
		$count = mt_rand(1, 4);
		for ($index = 0; $index < $count && $this->statements < 40; $index++) {
			$this->statements++;
			$code .= str_repeat("\t", $indent) . $this->statement($depth, $indent) . "\n";
		}

		return $code;
	}

	private function statement(int $depth, int $indent): string
	{
		$choice = mt_rand(0, $depth > 0 ? 19 : 9);
		if ($choice === 8 || $choice === 9) {
			$variable = '$v' . mt_rand(0, 1);

			return $choice === 8
				? 'Probe::x();'
				: sprintf(
					'Probe::r(%s, \'%s\');',
					$variable,
					$this->refToken($variable),
				);
		}

		$choice = $choice >= 10 ? $choice - 2 : $choice;
		$variable = '$v' . mt_rand(0, 1);
		$php8 = PHP_VERSION_ID >= 80_000;
		switch ($choice) {
			case 0:
				return sprintf('%s = %s;', $variable, $this->token($variable));
			case 1:
				$token = 'w' . ++$this->id;
				$this->tokens[$token] = $variable;

				return sprintf('Probe::$log[] = \'%s\'; %s = \'%s\';', $token, $variable, $token);
			case 2:
			case 3:
				return sprintf('Probe::$log[] = [\'%s\', %s ?? \'U\'];', $this->marker(), $variable);
			case 4:
				return sprintf(
					'%s %s (%s = %s);',
					$this->condition(),
					mt_rand(0, 1) === 0 ? '&&' : '||',
					$variable,
					$this->token($variable),
				);
			case 5:
				return sprintf(
					'%s ? (%s = %s) : ($v%d = %s);',
					$this->condition(),
					$variable,
					$this->token($variable),
					$other = mt_rand(0, 1),
					$this->token('$v' . $other),
				);
			case 6:
				return sprintf('%s ??= %s;', $variable, $this->token($variable));
			case 7:
				$token = 'u' . ++$this->id;
				$this->tokens[$token] = $variable;

				return sprintf('unset(%s); Probe::$log[] = \'%s\';', $variable, $token);
			case 8:
			case 9:
				$else = mt_rand(0, 2);

				return sprintf(
					"if (%s) {\n%s%s}",
					$this->condition(),
					$this->block($depth - 1, $indent + 1),
					str_repeat("\t", $indent),
				)
					. ($else === 1 ? sprintf(
						" elseif (%s) {\n%s%s}",
						$this->condition(),
						$this->block($depth - 1, $indent + 1),
						str_repeat("\t", $indent),
					) : '')
					. ($else > 0 ? sprintf(
						" else {\n%s%s}",
						$this->block($depth - 1, $indent + 1),
						str_repeat("\t", $indent),
					) : '');
			case 10:
				return $this->loop($depth, $indent);
			case 11:
				return $this->loop($depth, $indent);
			case 12:
				$cases = '';
				for ($case = 0; $case < 2; $case++) {
					$cases .= sprintf(
						"%scase %d:\n%s%s",
						str_repeat("\t", $indent + 1),
						$case,
						$this->inLoop($depth, $indent + 2, true),
						mt_rand(0, 1) === 0 ? str_repeat("\t", $indent + 2) . "break;\n" : '',
					);
				}

				if (mt_rand(0, 1) === 0) {
					$cases .= sprintf(
						"%sdefault:\n%s",
						str_repeat("\t", $indent + 1),
						$this->inLoop($depth, $indent + 2, true),
					);
				}

				return sprintf("switch (%s) {\n%s%s}", $this->subject(), $cases, str_repeat("\t", $indent));
			case 13:
			case 14:
				return $this->tryCatch($depth, $indent);
			case 15:
				if ($this->tries > 0 || mt_rand(0, 1) === 0) {
					return sprintf(
						'if (Probe::c()) { throw new %s(); }',
						['\RuntimeException', '\LogicException', '\DomainException'][mt_rand(0, 2)],
					);
				}

				return 'if (Probe::c()) { return; }';
			case 16:
				if (!$php8) {
					return sprintf('%s = %s;', $variable, $this->token($variable));
				}

				return sprintf(
					'match (%s) { 0 => %s = %s, 1 => $v%d = %s%s };',
					$this->subject(),
					$variable,
					$this->token($variable),
					$other = mt_rand(0, 1),
					$this->token('$v' . $other),
					mt_rand(0, 1) === 0 ? ', default => null' : '',
				);
			default:
				if (!$php8) {
					return sprintf('Probe::c() && (%s = %s);', $variable, $this->token($variable));
				}

				return sprintf('Probe::o()?->m(%s = %s);', $variable, $this->token($variable));
		}
	}

	private function loop(int $depth, int $indent): string
	{
		$body = $this->inLoop($depth, $indent + 1, false);
		$tabs = str_repeat("\t", $indent);
		switch (mt_rand(0, $this->literals ? 8 : 3)) {
			case 4:
				return sprintf("while (false) {\n%s%s}", $body, $tabs);
			case 5:
				return sprintf("foreach ([1, 2] as \$item) {\n%s%s}", $body, $tabs);
			case 6:
				return sprintf("foreach ([] as \$item) {\n%s%s}", $body, $tabs);
			case 7:
				return sprintf("do {\n%s%s} while (false);", $body, $tabs);
			case 8:
				$first = '$f' . ++$this->id;

				return sprintf(
					"%s = true;\n%swhile (%s || Probe::c()) {\n%s\t%s = false;\n%s%s}",
					$first,
					$tabs,
					$first,
					$tabs,
					$first,
					$body,
					$tabs,
				);
			case 0:
				return sprintf("while (Probe::c()) {\n%s%s}", $body, $tabs);
			case 1:
				return sprintf("do {\n%s%s} while (Probe::c());", $body, $tabs);
			case 2:
				return sprintf(
					"for (Probe::\$log[] = 'f'; Probe::c(); Probe::\$log[] = 'g') {\n%s%s}",
					$body,
					$tabs,
				);
			default:
				return sprintf("foreach (Probe::l() as \$item) {\n%s%s}", $body, $tabs);
		}
	}

	/** A block that may leave the loops around it (a switch counts as one). */
	private function inLoop(int $depth, int $indent, bool $switch): string
	{
		$this->loops[] = $switch;
		$code = $this->block($depth - 1, $indent);
		if (mt_rand(0, 2) === 0) {
			$levels = mt_rand(1, count($this->loops));
			$continue = mt_rand(0, 1) === 0 && !$this->loops[count($this->loops) - $levels];
			$code .= sprintf(
				"%sif (Probe::c()) { %s %d; }\n",
				str_repeat("\t", $indent),
				$continue ? 'continue' : 'break',
				$levels,
			);
		}

		array_pop($this->loops);

		return $code;
	}

	private function tryCatch(int $depth, int $indent): string
	{
		$this->tries++;
		$tabs = str_repeat("\t", $indent);
		$code = sprintf("try {\n%s%s}", $this->block($depth - 1, $indent + 1), $tabs);
		$this->tries--;
		$catches = mt_rand(0, 2);
		$classes = ['\RuntimeException', '\LogicException', '\Exception', '\Throwable'];
		for ($catch = 0; $catch < $catches; $catch++) {
			$code .= sprintf(
				" catch (%s \$e) {\n%s%s}",
				$classes[mt_rand(0, 3)],
				$this->block($depth - 1, $indent + 1),
				$tabs,
			);
		}

		if ($catches === 0 || mt_rand(0, 1) === 0) {
			// PHP refuses a break or continue leaving a finally block.
			$loops = $this->loops;
			$this->loops = [];
			$code .= sprintf(" finally {\n%s%s}", $this->block($depth - 1, $indent + 1), $tabs);
			$this->loops = $loops;
		}

		return $code;
	}

	private function condition(): string
	{
		if (!$this->literals) {
			return 'Probe::c()';
		}

		return ['true', 'false', 'Probe::c()'][mt_rand(0, 2)];
	}

	private function subject(): string
	{
		return $this->literals && mt_rand(0, 1) === 0 ? (string) mt_rand(0, 2) : 'Probe::n()';
	}

	private function token(string $variable): string
	{
		$token = 'w' . ++$this->id;
		$this->tokens[$token] = $variable;

		return sprintf('Probe::t(\'%s\')', $token);
	}

	private function refToken(string $variable): string
	{
		$token = 'r' . ++$this->id;
		$this->tokens[$token] = $variable;

		return $token;
	}

	private function marker(): string
	{
		return 'm' . ++$this->id;
	}

	/**
	 * @param list<string> $parts
	 */
	public static function join(array $parts): string
	{
		return implode("\n", $parts) . (count($parts) > 0 ? "\n" : '');
	}

}
