<?php

/**
 * (c) Joffrey Demetz <joffrey.demetz@gmail.com>
 * 
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JDZ\CssMaker;

use JDZ\Utils\Data as jData;
use JDZ\CssMaker\Exception\LessMakerException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The LESS variables, name (without the @) => value, filled from YAML files. A JDZ\Utils\Data
 * store: set(), get(), all() and the rest come from it.
 *
 * @author Joffrey Demetz <joffrey.demetz@gmail.com>
 */
class Variables extends jData
{
  /**
   * Merges the variables of a YAML file (`name: value`) into the store; a name already set takes
   * the file's value. A missing file and an empty one are skipped.
   *
   * @return $this
   *
   * @throws LessMakerException ('Variables file <path>: <parser message>') when the YAML does not
   *                            parse
   */
  public function addFromFile(string $path)
  {
    // a missing file is skipped, like a missing LESS file
    if (!\file_exists($path)) {
      return $this;
    }

    // a parse error throws: it was swallowed, and lessc then failed on undefined variables
    try {
      $vars = Yaml::parseFile($path);
    } catch (ParseException $e) {
      throw new LessMakerException('Variables file ' . $path . ': ' . $e->getMessage(), 0, $e);
    }

    if ($vars) {
      $this->sets((array)$vars);
    }

    return $this;
  }

  /**
   * One `@name: value;` line per variable, an empty string written `""`. The values are cast to
   * string as is, without the check of Merger::setVariables() (a map gives "Array" and a warning).
   *
   * @return list<string>
   */
  public function exportVars(): array
  {
    $data = [];
    foreach ($this->data as $key => $value) {
      $data[] = '@' . $key . ': ' . ($value === '' ? '""' : $value) . ';';
    }
    return $data;
  }

  /**
   * The exportVars() lines joined with "\n", without a trailing newline; '' when there is none.
   */
  public function toFile(): string
  {
    return implode("\n", $this->exportVars());
  }
}
