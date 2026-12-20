<?php

/**
 * (c) Joffrey Demetz <joffrey.demetz@gmail.com>
 * 
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JDZ\CssMaker;

use JDZ\CssMaker\Exception\LessMakerException;

/**
 * Concatenates LESS into one string. getContent() gives the variables first, then the mixins and
 * the files set with setMixin() and setFile(), then what addFile() and addString() appended, in
 * call order. Each file comes after a `// <path>` comment, trimmed; a missing or empty file is
 * skipped.
 *
 * @author Joffrey Demetz <joffrey.demetz@gmail.com>
 */
class Merger
{
  /** what trim() strips, form feed included on every PHP version (PHP 8.6 adds it by default) */
  private const WHITESPACE = " \n\r\t\v\0\f";

  private array $variables = [];
  private array $mixins = [];
  private array $files = [];
  private string $less = '';

  /**
   * The merged LESS: one `@name: value;` line per variable (an empty value written `""`), the
   * mixins, the set files, then the appended content. The set files are read at each call; nothing
   * is consumed, so it can be called again. '' when nothing was added.
   */
  public function getContent(): string
  {
    if ($this->variables || $this->mixins || $this->files) {
      $less = $this->less;

      $this->less = '';
      foreach ($this->variables as $key => $value) {
        $this->addString('@' . $key . ': ' . ($value === '' ? '""' : $value) . ';');
      }
      foreach ($this->mixins as $mixin) {
        $this->addFile($mixin);
      }
      foreach ($this->files as $file) {
        $this->addFile($file);
      }
      $this->less .= $less;
      $result = $this->less;
      $this->less = $less;

      return $result;
    }

    return $this->less;
  }

  /**
   * Sets LESS variables. The values are written as PHP casts them to string: true gives 1, false
   * and null an empty value (written `""`).
   *
   * @param array<string, mixed> $variables name (without the @) => value: a scalar or null
   *
   * @return $this
   *
   * @throws LessMakerException when a value is a map or a list (anything but a scalar or null)
   */
  public function setVariables(array $variables)
  {
    foreach ($variables as $key => $value) {
      // a YAML map or list reached setVariable(string, string): a TypeError
      if (null !== $value && !\is_scalar($value)) {
        throw new LessMakerException(sprintf('LESS variable "%s" is a map or a list: give it a single value', $key));
      }

      // numbers and booleans written as PHP writes them (true is 1, false and null are empty)
      $this->setVariable((string)$key, (string)$value);
    }
    return $this;
  }

  /**
   * Sets one LESS variable, name without the @; setting a name again replaces its value.
   *
   * @return $this
   */
  public function setVariable(string $name, string $value)
  {
    $this->variables[$name] = $value;
    return $this;
  }

  /**
   * setMixin() for each path.
   *
   * @param list<string> $mixins file paths
   *
   * @return $this
   */
  public function setMixins(array $mixins)
  {
    foreach ($mixins as $mixin) {
      $this->setMixin($mixin);
    }
    return $this;
  }

  /**
   * Adds a mixins file, read by getContent(): after the variables, before the set files. A missing
   * file is skipped.
   *
   * @return $this
   */
  public function setMixin(string $path)
  {
    if (file_exists($path)) {
      $this->mixins[] = $path;
    }

    return $this;
  }

  /**
   * setFile() for each path.
   *
   * @param list<string> $files file paths
   *
   * @return $this
   */
  public function setFiles(array $files)
  {
    foreach ($files as $file) {
      $this->setFile($file);
    }
    return $this;
  }

  /**
   * Adds a LESS file, read by getContent(): after the mixins, before the appended content. A missing
   * file is skipped.
   *
   * @return $this
   */
  public function setFile(string $path)
  {
    if (file_exists($path)) {
      $this->files[] = $path;
    }
    return $this;
  }

  /**
   * Appends a file's content now: a `// <path>` line, the content trimmed, an empty line. A missing
   * or empty file is skipped.
   *
   * @return $this
   */
  public function addFile(string $path)
  {
    if (file_exists($path)) {
      $content = file_get_contents($path);
      $content = trim($content, self::WHITESPACE);

      if ($content) {
        $this->less .= '// ' . $path . "\n";
        $this->less .= $content . "\n";
        $this->less .= "\n";
      }
    }

    return $this;
  }

  /**
   * Appends a string, trimmed, on its own line; an empty string (or '0') is skipped.
   *
   * @return $this
   */
  public function addString(string $str)
  {
    $str = trim($str, self::WHITESPACE);
    if ($str) {
      $this->less .= $str . "\n";
    }
    return $this;
  }
}
