<?php

/**
 * (c) Joffrey Demetz <joffrey.demetz@gmail.com>
 * 
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JDZ\CssMaker\Exception;

/**
 * The build errors of CssMaker, Merger and Variables: a missing folder or font property, a file
 * not written, read or copied, a variables file that does not parse, a map or list variable.
 * The node tools throw the symfony/process exceptions instead.
 *
 * @author  Joffrey Demetz <joffrey.demetz@gmail.com>
 */
class LessMakerException extends \RuntimeException
{
    /**
     * Same arguments as \RuntimeException.
     */
    public function __construct($message = "", $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Wraps an error: same message and code, the error as previous.
     */
    public static function fromError(\Throwable $e): self
    {
        return new self($e->getMessage(), $e->getCode(), $e);
    }
}
