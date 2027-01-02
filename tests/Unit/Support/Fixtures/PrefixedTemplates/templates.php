<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support\Fixtures\PrefixedTemplates;

/**
 * @template T of Bound0
 * @template-covariant T of Bound1
 * @template Other
 */
interface Templates1
{

}

/**
 * @template-covariant T of Bound1
 * @template T of Bound0
 * @template Other
 */
interface Templates2
{

}

/**
 * @template T of Bound0
 * @template-covariant T of Bound1
 * @phan-template T of Bound2
 * @template Other
 */
interface Templates3
{

}

/**
 * @phan-template T of Bound2
 * @template-covariant T of Bound1
 * @template T of Bound0
 * @template Other
 */
interface Templates4
{

}

/**
 * @template T of Bound0
 * @template-covariant T of Bound1
 * @phan-template T of Bound2
 * @psalm-template-contravariant T of Bound3
 * @template Other
 */
interface Templates5
{

}

/**
 * @psalm-template-contravariant T of Bound3
 * @phan-template T of Bound2
 * @template-covariant T of Bound1
 * @template T of Bound0
 * @template Other
 */
interface Templates6
{

}

/**
 * @template T of Bound0
 * @template-covariant T of Bound1
 * @phan-template T of Bound2
 * @psalm-template-contravariant T of Bound3
 * @psalm-template T of Bound4
 * @template Other
 */
interface Templates7
{

}

/**
 * @psalm-template T of Bound4
 * @psalm-template-contravariant T of Bound3
 * @phan-template T of Bound2
 * @template-covariant T of Bound1
 * @template T of Bound0
 * @template Other
 */
interface Templates8
{

}

/**
 * @template T of Bound0
 * @template-covariant T of Bound1
 * @phan-template T of Bound2
 * @psalm-template-contravariant T of Bound3
 * @psalm-template T of Bound4
 * @phpstan-template-covariant T of Bound5
 * @template Other
 */
interface Templates9
{

}

/**
 * @phpstan-template-covariant T of Bound5
 * @psalm-template T of Bound4
 * @psalm-template-contravariant T of Bound3
 * @phan-template T of Bound2
 * @template-covariant T of Bound1
 * @template T of Bound0
 * @template Other
 */
interface Templates10
{

}

/**
 * @template T of Bound0
 * @template-covariant T of Bound1
 * @phan-template T of Bound2
 * @psalm-template-contravariant T of Bound3
 * @psalm-template T of Bound4
 * @phpstan-template-covariant T of Bound5
 * @phpstan-template T of Bound6
 * @template Other
 */
interface Templates11
{

}

/**
 * @phpstan-template T of Bound6
 * @phpstan-template-covariant T of Bound5
 * @psalm-template T of Bound4
 * @psalm-template-contravariant T of Bound3
 * @phan-template T of Bound2
 * @template-covariant T of Bound1
 * @template T of Bound0
 * @template Other
 */
interface Templates12
{

}

/**
 * @template T of Bound0
 * @template-covariant T of Bound1
 * @phan-template T of Bound2
 * @psalm-template-contravariant T of Bound3
 * @psalm-template T of Bound4
 * @phpstan-template-covariant T of Bound5
 * @phpstan-template T of Bound6
 * @phpstan-template-contravariant T of Bound7
 * @template Other
 */
interface Templates13
{

}

/**
 * @phpstan-template-contravariant T of Bound7
 * @phpstan-template T of Bound6
 * @phpstan-template-covariant T of Bound5
 * @psalm-template T of Bound4
 * @psalm-template-contravariant T of Bound3
 * @phan-template T of Bound2
 * @template-covariant T of Bound1
 * @template T of Bound0
 * @template Other
 */
interface Templates14
{

}

interface Bound0
{

}

interface Bound1
{

}

interface Bound2
{

}

interface Bound3
{

}

interface Bound4
{

}

interface Bound5
{

}

interface Bound6
{

}

interface Bound7
{

}
