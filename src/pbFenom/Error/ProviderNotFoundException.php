<?php
declare(strict_types=1);
/*
 * This file is part of pbFenom.
 *
 * (c) 2013 Ivan Shalganov
 *
 * For the full copyright and license information, please view the license.md
 * file that was distributed with this source code.
 */

namespace pbFenom\Error;

/**
 * No provider is registered for a template name's scheme ("x:name"). Extends
 * \InvalidArgumentException, which pbFenom::getProvider() threw before; inside a template
 * it is reported as a CompileException rather than a SecurityException.
 *
 * @package pbFenom\Error
 */
class ProviderNotFoundException extends \InvalidArgumentException
{
}
