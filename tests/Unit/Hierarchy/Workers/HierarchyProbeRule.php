<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Workers;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use function file_put_contents;
use function get_cfg_var;
use function getmypid;
use function is_array;
use function json_encode;
use const FILE_APPEND;
use const LOCK_EX;

/**
 * Logs, for each class analysed, the process analysing it and what its class hierarchy was read from.
 *
 * @implements Rule<InClassNode>
 */
final class HierarchyProbeRule implements Rule
{

	private ClassHierarchy $hierarchy;

	private string $log;

	public function __construct(ClassHierarchy $hierarchy, string $log)
	{
		$this->hierarchy = $hierarchy;
		$this->log = $log;
	}

	public function getNodeType(): string
	{
		return InClassNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$this->hierarchy->answer($node->getClassReflection()->getName(), false);
		$arguments = $_SERVER['argv'] ?? [];
		file_put_contents($this->log, json_encode([
			'pid' => getmypid(),
			'command' => is_array($arguments) ? ($arguments[1] ?? null) : null,
			'arguments' => $arguments,
			'stats' => $this->hierarchy->stats(),
			'setting' => get_cfg_var(ClassHierarchy::WORKER_SETTING),
		]) . "\n", FILE_APPEND | LOCK_EX);

		return [];
	}

}
