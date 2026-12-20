<?php

/**
 * (c) Joffrey Demetz <joffrey.demetz@gmail.com>
 * 
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JDZ\CssMaker;

/**
 * Font class to handle font properties and formats
 * 
 * One face of a font family: its files by format and the @font-face rule that loads them.
 * The rule's URLs start with the LESS variable `@PATH_FONTS`, which the theme must define,
 * ending with a slash (examples/less/core/variables.yml: `PATH_FONTS: '"../fonts/"'`).
 *
 * @author  Joffrey Demetz <joffrey.demetz@gmail.com>
 */
class Font
{
  public string $type = 'local';
  public string $id = '';
  public string $family = '';
  public string $style = '';
  public string $weight = '';
  public string $display = '';

  public array $files = [];
  public array $formats = [];

  /**
   * @param array<string, mixed> $data property => value (type, id, family, style, weight, display,
   *                                   files), set by setProperties()
   */
  public function __construct(array $data)
  {
    // the order of src in @font-face: browsers take the first format they support
    // (ttf came first, so woff2 was never used)
    $this->formats = [
      'eot' => null,
      'woff2' => null,
      'woff' => null,
      'ttf' => null,
      'svg' => null,
    ];

    $this->setProperties($data);
  }

  /**
   * Sets each property by name, unchecked: an unknown name becomes a dynamic property (deprecated
   * since PHP 8.2).
   *
   * @param array<string, mixed> $data property => value
   */
  public function setProperties(array $data): self
  {
    foreach ($data as $key => $value) {
      $this->$key = $value;
    }
    return $this;
  }

  /**
   * Reads $files into the formats: for each of eot, woff2, woff, ttf and svg given, the source
   * path, the file name and the src entry of the @font-face rule. Other keys (`less`) are skipped.
   * The files are neither read nor checked here.
   */
  public function load(): self
  {
    foreach ($this->files as $format => $file) {
      if (!in_array($format, ['eot', 'ttf', 'woff', 'woff2', 'svg'])) {
        continue;
      }

      $fi = new \SplFileInfo($file);
      $filename = $fi->getBasename();

      $this->formats[$format] = (object)[
        'source' => $file,
        'filename' => $filename,
        'fontFace' => '',
      ];

      switch ($format) {
        // IE6-IE8
        case 'eot':
          $this->formats[$format]->fontFace = "url('@{PATH_FONTS}" . $filename . "?#iefix') format('embedded-opentype')";
          break;
        // Super Modern Browsers
        case 'woff2':
          $this->formats[$format]->fontFace = "url('@{PATH_FONTS}" . $filename . "') format('woff2')";
          break;
        // Pretty Modern Browsers
        case 'woff':
          $this->formats[$format]->fontFace = "url('@{PATH_FONTS}" . $filename . "') format('woff')";
          break;
        // Safari, Android, iOS
        case 'ttf':
          $this->formats[$format]->fontFace = "url('@{PATH_FONTS}" . $filename . "') format('truetype')";
          break;
        // Legacy iOS
        case 'svg':
          $this->formats[$format]->fontFace = "url('@{PATH_FONTS}" . $filename . "#" . str_replace(' ', '', $this->family) . "') format('svg')";
          // $this->formats[$format]->fontFace = "url('@{PATH_FONTS}".$filename."#svgFontName') format('svg')";
          break;
      }
    }

    return $this;
  }

  /**
   * The font's `less` file (`files['less']`), merged with the theme by CssMaker; false when there
   * is none.
   */
  public function getTheme(): string|false
  {
    return empty($this->files['less']) ? false : $this->files['less'];
  }

  /**
   * The files load() found, in @font-face order (eot, woff2, woff, ttf, svg); [] before load().
   *
   * @return list<object{source: string, filename: string}>
   */
  public function getFormatFiles(): array
  {
    $files = [];
    foreach ($this->formats as $data) {
      if (empty($data)) {
        continue;
      }

      $files[] = (object)[
        'source' => $data->source,
        'filename' => $data->filename,
      ];
    }
    return $files;
  }

  /**
   * The @font-face rule: font-display, font-style and font-weight when set, then src with the
   * loaded formats in order (eot, woff2, woff, ttf, svg). Call load() first: before it src is empty.
   */
  public function getFontFaceCss(): string
  {
    $faces = [];

    foreach ($this->formats as $data) {
      if (empty($data)) {
        continue;
      }

      if ($data->fontFace) {
        $faces[] = $data->fontFace;
      }
    }

    $css = [];

    $css[] = "@font-face {";
    if ($this->display) {
      $css[] = "  font-display: " . $this->display . ";";
    }
    $css[] = "  font-family: '" . $this->family . "';";
    if ($this->style) {
      $css[] = "  font-style: " . $this->style . ";";
    }
    if ($this->weight) {
      $css[] = "  font-weight: " . $this->weight . ";";
    }

    $css[] = "  src: " . implode(", ", $faces) . ";";
    $css[] = "}";

    return implode("\n", $css);
  }
}
