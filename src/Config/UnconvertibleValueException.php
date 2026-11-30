<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Flex\Config;

/**
 * Thrown when a YAML value has no equivalent in the PHP configuration format.
 *
 * @internal
 */
final class UnconvertibleValueException extends \RuntimeException
{
}
