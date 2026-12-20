<?php

/**
 * (c) Joffrey Demetz <joffrey.demetz@gmail.com>
 * 
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JDZ\CssMaker;

use JDZ\CssMaker\Font;
use JDZ\CssMaker\Variables;
use JDZ\CssMaker\Merger;
use JDZ\CssMaker\Cleaner;
use JDZ\Output\Output;
use JDZ\Output\Verbosity;
use JDZ\CssMaker\Exception\LessMakerException;

/**
 * Builds a CSS theme from LESS sources: merges the files added per section into
 * `<theme>.less`, with the @font-face rules of the added fonts on top, compiles it with lessc,
 * cleans the CSS, runs postcss (autoprefixer) on it and minifies it. The node tools run through
 * symfony/process, each within the process timeout.
 *
 * The sections, in merge order: variables (YAML), mixins, normalize, animations, fonts,
 * structure, icons, mobile, screen, queries, print. mobile, screen and print are each wrapped
 * in their media query; mobile and screen split on the LESS variable `screen-breakpoint` (900px
 * unless a variables file or a subclass sets it).
 *
 * The protected methods are the extension API (examples/src/MyCssMaker.php extends the class):
 * the build steps process() runs, which a subclass can override, and the helpers it can call to
 * write a file, copy one or register a temporary file.
 *
 * @author  Joffrey Demetz <joffrey.demetz@gmail.com>
 */
class CssMaker
{
  protected string $nodejsBinPath;
  protected ?string $basePath = null;
  protected ?string $tmpPath = null;
  protected ?string $targetCssPath = null;
  protected ?string $targetFontPath = null;
  /** the autoprefixer target (browserslist queries) */
  protected array $browserslist = ['> .5%', 'last 2 versions', 'not dead'];
  protected ?string $localFontPath = null;

  protected Output $output;
  protected Variables $variables;

  protected array $fonts = [];
  protected array $tmpFiles = [];
  protected string $screenBreakpointName = 'screen-breakpoint';
  /** seconds each node tool may run; null: no limit */
  protected ?float $processTimeout = 60.0;

  private array $files = [
    'variables' => [],
    'mixins' => [],
    'normalize' => [],
    'animations' => [],
    'fonts' => [],
    'structure' => [],
    'icons' => [],
    'mobile' => [],
    'screen' => [],
    'queries' => [],
    'print' => [],
  ];

  /**
   * Sets the LESS variable `screen-breakpoint` to 900px.
   *
   * @param Output|null $output        the build log; none gives an Output with verbosity NONE
   * @param string      $nodejsBinPath prefixed as is to lessc, postcss and minify, so a folder ends
   *                                   with its separator; '' runs them from the PATH
   */
  public function __construct(?Output $output = null, string $nodejsBinPath = '')
  {
    $this->nodejsBinPath = $nodejsBinPath;

    if (null === $output) {
      $output = new Output();
      $output->setVerbosity(Verbosity::NONE);
    }

    $this->output = $output;

    $this->variables = new Variables();
    $this->variables->set($this->screenBreakpointName, '900px');
  }

  /**
   * Sets the build folders: `<base>/`, `<base>/tmp/`, `<base>/<target>/css/` (where process()
   * writes the theme) and `<base>/<target>/fonts/` (where addFont() copies the font files).
   * They must exist: none is created.
   *
   * @throws LessMakerException when one of the folders does not exist (see the set*Path() setters)
   */
  public function setBuildPaths(string $basePath, string $target = 'build'): self
  {
    $this->setBasePath($basePath . '/');
    $this->setTmpPath($basePath . '/tmp/');
    $this->setTargetCssPath($basePath . '/' . $target . '/css/');
    $this->setTargetFontPath($basePath . '/' . $target . '/fonts/');
    return $this;
  }


  /**
   * How long each node tool (lessc, postcss, minify) may run, in seconds; null for no
   * limit. A tool still running then is stopped with a ProcessTimedOutException.
   */
  public function setProcessTimeout(?float $seconds): self
  {
    $this->processTimeout = $seconds;
    return $this;
  }

  /**
   * Seconds each node tool may run, 60 by default; null: no limit.
   */
  public function getProcessTimeout(): ?float
  {
    return $this->processTimeout;
  }

  /**
   * Adds the source files of each section, taken in section order whatever the order of the keys.
   * The `variables` files are YAML, read into the LESS variables at once (Variables::addFromFile(),
   * a missing file skipped); the other files go through addLessFile(). A key that is not a section
   * is ignored.
   *
   * @param array<string, list<string>> $paths file paths keyed by section: variables, mixins,
   *                                           normalize, animations, fonts, structure, icons,
   *                                           mobile, screen, queries, print
   *
   * @throws LessMakerException when a variables file does not parse
   */
  public function addLessFiles(array $paths): self
  {
    $total = 0;
    foreach ($paths as $type => $typePaths) {
      $total += count($typePaths);
    }
    $this->output->step('addLessFiles() (' . $total . ')');

    foreach (array_keys($this->files) as $fileType) {
      if (empty($paths[$fileType])) {
        continue;
      }

      if ('variables' === $fileType) {
        foreach ($paths[$fileType] as $path) {
          $this->variables->addFromFile($path);
        }
        continue;
      }

      foreach ($paths[$fileType] as $path) {
        $this->addLessFile($fileType, $path);
      }
    }

    return $this;
  }

  /**
   * Adds one LESS file to a section; it is read when process() runs. A missing file and a file
   * whose name starts with `_` are skipped.
   *
   * @param string $type the section (see addLessFiles()); a file added to `variables` or to a name
   *                     that is not a section is kept but never merged
   */
  public function addLessFile(string $type, string $path): void
  {
    $fi = new \SplFileInfo($path);

    if ('_' === substr($fi->getFilename(), 0, 1)) {
      return;
    }

    if (!\file_exists($path)) {
      return;
    }

    $this->files[$type][] = $path;

    $this->output->info('  ' . $this->shortenPath($path));
  }

  /**
   * Adds a font: its files are copied into the target fonts folder now, its @font-face rule goes
   * on top of the theme and its `less` file, if any, joins the `fonts` section at build time.
   * A font whose id was already added is skipped.
   *
   * Call setBuildPaths() first: the files are copied into its target fonts folder.
   *
   * @param object $font `id`, `family` and `files` (format => path: eot, woff2, woff, ttf, svg,
   *                     plus `less` for a theme file), optional `display`, `style` and `weight`
   *
   * @throws LessMakerException when setBuildPaths() was not called, a property is missing, a font
   *                            file is missing or not copied,
   *                            or anything else fails (message "Font <id>: ...")
   */
  public function addFont(object $font): void
  {
    // checked before the id is read (a missing id was a PHP warning first)
    foreach (['id', 'family', 'files'] as $property) {
      if (!isset($font->$property)) {
        throw new LessMakerException('Font object is missing required property: ' . $property);
      }
    }

    // without the fonts folder the files were copied into the current directory
    if (null === $this->targetFontPath) {
      throw new LessMakerException('Call setBuildPaths() before addFont(): the target fonts folder is not set');
    }

    if (isset($this->fonts[$font->id])) {
      return;
    }

    $this->output->dump('Adding font: ' . $font->family);

    try {
      $font = new Font([
        'type' => 'local',
        'id' => $font->id,
        'family' => $font->family,
        'display' => $font->display ?? '',
        'style' => $font->style ?? '',
        'weight' => $font->weight ?? '',
        'files' => $font->files,
      ]);

      $font->load();

      // a font file that cannot be copied stops the build (it was logged and skipped,
      // leaving an @font-face pointing at nothing)
      foreach ($font->getFormatFiles() as $file) {
        if (!\file_exists($file->source)) {
          throw new LessMakerException('Font file not found: ' . $file->source);
        }

        $this->copyFile($file->source, $this->targetFontPath . $file->filename);
      }

      $this->fonts[$font->id] = $font;
    } catch (LessMakerException $e) {
      throw $e;
    } catch (\Throwable $e) {
      throw new LessMakerException('Font ' . $font->id . ': ' . $e->getMessage(), 0, $e);
    }
  }


  /**
   * Builds the theme in the target CSS folder: `<theme>.less` (toLess()), `<theme>.css` (toCss(),
   * cleanCss(), postcss()) and `<theme>.min.css` (minify()), then deletes the files registered
   * with addTmpFile(). The .less and .css files stay. Can run again, for the same theme or another:
   * the sources and fonts added are kept.
   *
   * @param string $theme the file name, without extension
   *
   * @throws LessMakerException when the build paths are not set or do not exist, or a step fails
   *                            to write or read a file
   * @throws \Symfony\Component\Process\Exception\ProcessFailedException when a node tool exits with
   *         an error
   * @throws \Symfony\Component\Process\Exception\ProcessTimedOutException when a node tool runs past
   *         the process timeout
   */
  public function process(string $theme = 'default'): self
  {
    if (
      null === $this->basePath || !is_dir($this->basePath) ||
      null === $this->tmpPath || !is_dir($this->tmpPath) ||
      null === $this->targetCssPath || !is_dir($this->targetCssPath) ||
      null === $this->targetFontPath || !is_dir($this->targetFontPath)
    ) {
      throw new LessMakerException('Base, tmp, target CSS or target font paths are not set');
    }

    $lessFilePath = $this->targetCssPath . $theme . '.less';
    $cssFilePath = $this->targetCssPath . $theme . '.css';
    $minFilePath = $this->targetCssPath . $theme . '.min.css';

    $this->toLess($lessFilePath);

    if (!\file_exists($lessFilePath)) {
      throw new LessMakerException('LESS file not created: ' . $lessFilePath);
    }

    $this->toCss($lessFilePath, $cssFilePath);

    if (!\file_exists($cssFilePath)) {
      throw new LessMakerException('CSS file not created: ' . $cssFilePath);
    }

    $this->cleanCss($cssFilePath);
    $this->postcss($cssFilePath);
    $this->minify($cssFilePath, $minFilePath);

    $this->clean();

    return $this;
  }


  /**
   * Merge LESS files into a single LESS file.
   *
   * Writes to $lessFilePath, in this order: the @font-face rules of the fonts, the variables, the
   * mixins, then the sections (normalize, animations, fonts, structure, icons, mobile, screen,
   * queries, print). The `less` files of the fonts join the `fonts` section for this build only.
   *
   * @throws LessMakerException when a variable is a map or a list, or the file is not written
   */
  protected function toLess(string $lessFilePath): void
  {
    $this->output->step('toLess()');

    // the font themes join the list for this build only: a second process() used to
    // merge them once more per call. The variables reach the LESS through the Merger.
    $files = $this->files;

    $fontFacesCss = '';
    if ($this->fonts) {
      foreach ($this->fonts as $font) {
        $fontFacesCss .= $font->getFontFaceCss() . "\n\n";

        if ($fontThemeFile = $font->getTheme()) {
          $this->addLessFile('fonts', $fontThemeFile);
        }
      }
    }

    $merger = new Merger();

    $merger->setVariables($this->variables->all());
    $merger->setMixins($this->files['mixins']);

    $merger->setFiles($this->files['normalize']);
    $merger->setFiles($this->files['animations']);
    $merger->setFiles($this->files['fonts']);

    $this->buildLess($merger, ['structure', 'icons']);
    $this->buildLess($merger, ['mobile']);
    $this->buildLess($merger, ['screen']);
    $this->buildLess($merger, ['queries']);
    $this->buildLess($merger, ['print']);

    $less = $merger->getContent();
    if ($fontFacesCss) {
      $less = $fontFacesCss . "\n\n" . $less;
    }

    $this->dumpFile($lessFilePath, $less, true);
    $this->files = $files;
    $this->output->step('OK toLess()');
  }

  /**
   * Converts the LESS file to CSS using the lessc command line tool.
   *
   * Runs `<nodejsBinPath>lessc <less> <css>` within the process timeout. A failure is logged and
   * rethrown; process() then checks that the CSS file exists.
   *
   * @throws \Symfony\Component\Process\Exception\ProcessFailedException when lessc exits with an error
   * @throws \Symfony\Component\Process\Exception\ProcessTimedOutException past the process timeout
   */
  protected function toCss(string $lessFilePath, string $cssFilePath): void
  {
    $this->output->step('toCss()');

    try {

      $process = new \Symfony\Component\Process\Process([
        $this->nodejsBinPath . 'lessc',
        $lessFilePath,
        $cssFilePath,
      ]);
      $process->setTimeout($this->processTimeout);

      if (0 !== $process->run()) {
        throw new \Symfony\Component\Process\Exception\ProcessFailedException($process);
      }

      $this->output->step('OK toCss()');
    } catch (\Throwable $e) {
      $this->output->step('KO toCss()');
      $this->output->error('toCss() : ' . $e->getMessage());
      throw $e;
    }
  }

  /**
   * Cleans the generated CSS file by removing unnecessary spaces and comments.
   *
   * Rewrites the file in place with Cleaner (block comments, then whitespace). A failure is logged
   * and rethrown.
   *
   * @throws LessMakerException when the file is not read or not written
   */
  protected function cleanCss(string $cssFilePath): void
  {
    $this->output->step('cleanCss()');

    try {
      $css = @\file_get_contents($cssFilePath);
      if (false === $css) {
        throw new LessMakerException('File not read: ' . $cssFilePath);
      }

      $cleaner = new Cleaner($css);
      $cleaner
        ->removeComments()
        ->removeSpaces();

      $this->dumpFile($cssFilePath, $cleaner->getCss());
      $this->output->step('OK cleanCss()');
    } catch (\Throwable $e) {
      $this->output->step('KO cleanCss()');
      $this->output->error('cleanCss() : ' . $e->getMessage());
      throw $e;
    }
  }

  /**
   * The autoprefixer target, as browserslist queries; postcss() passes them in the BROWSERSLIST
   * environment variable. Keys are dropped. Default: '> .5%', 'last 2 versions', 'not dead'.
   *
   * @param array<string> $queries reindexed: the keys are dropped
   */
  public function setBrowserslist(array $queries): self
  {
    $this->browserslist = array_values($queries);
    return $this;
  }

  /**
   * The browserslist queries postcss() targets.
   *
   * @return list<string>
   */
  public function getBrowserslist(): array
  {
    return $this->browserslist;
  }

  /**
   * resources/postcss-safe-syntax.cjs as a file:// URL (postcss-cli import()s it).
   */
  protected function safeSyntaxUrl(): string
  {
    $path = str_replace('\\', '/', (string) realpath(dirname(__DIR__) . '/resources/postcss-safe-syntax.cjs'));

    return 'file://' . (str_starts_with($path, '/') ? '' : '/') . str_replace(' ', '%20', $path);
  }

  /**
   * Processes the CSS file using the postcss command line tool: autoprefixer (for the
   * browserslist target) and postcss-discard-comments, read with postcss-safe-parser.
   *
   * The arguments used to be out of order (--config swallowed --no-map, postcss.json was
   * read as a second input) and postcss-cli 8+ never reads a postcss.json: no plugin ran.
   *
   * Rewrites the file in place (--replace, no source map) within the process timeout. A failure
   * is logged and rethrown.
   *
   * @throws \Symfony\Component\Process\Exception\ProcessFailedException when postcss exits with an error
   * @throws \Symfony\Component\Process\Exception\ProcessTimedOutException past the process timeout
   */
  protected function postcss(string $cssFilePath): void
  {
    $this->output->step('postcss()');

    try {
      $process = new \Symfony\Component\Process\Process([
        $this->nodejsBinPath . 'postcss',
        $cssFilePath,
        '--replace',
        '--no-map',
        // postcss-safe-parser through a syntax wrapper: postcss-cli 11 cannot load it as --parser
        '--syntax',
        $this->safeSyntaxUrl(),
        '--use',
        'autoprefixer',
        'postcss-discard-comments',
      ], null, [
        // browserslist reads its target from this variable, ahead of any config file
        'BROWSERSLIST' => implode(', ', $this->browserslist),
      ]);
      $process->setTimeout($this->processTimeout);

      if (0 !== $process->run()) {
        throw new \Symfony\Component\Process\Exception\ProcessFailedException($process);
      }

      $this->output->step('OK postcss()');
    } catch (\Throwable $e) {
      $this->output->step('KO postcss()');
      $this->output->error('postcss() : ' . $e->getMessage());
      throw $e;
    }
  }

  /**
   * Minifies the CSS file using the minify command line tool.
   *
   * Runs `<nodejsBinPath>minify <css>` within the process timeout and writes its output to
   * $minFilePath, replacing the file; the CSS file is left as it is. A failure is logged and
   * rethrown.
   *
   * @throws \Symfony\Component\Process\Exception\ProcessFailedException when minify exits with an error
   * @throws \Symfony\Component\Process\Exception\ProcessTimedOutException past the process timeout
   * @throws LessMakerException when the minified file is not written
   */
  protected function minify(string $cssFilePath, string $minFilePath): void
  {
    $this->output->step('minify()');

    try {

      $this->output->dump('Minifying CSS file: ' . $this->shortenPath($cssFilePath));

      // arguments, no shell redirect: a space in a path used to send the output
      // elsewhere, and theme.min.css was never written
      $process = new \Symfony\Component\Process\Process([
        $this->nodejsBinPath . 'minify',
        $cssFilePath,
      ]);
      $process->setTimeout($this->processTimeout);

      if (0 !== $process->run()) {
        throw new \Symfony\Component\Process\Exception\ProcessFailedException($process);
      }

      if (false === @\file_put_contents($minFilePath, $process->getOutput())) {
        throw new LessMakerException('Could not write the minified CSS: ' . $minFilePath);
      }

      $this->output->info('Minified CSS file: ' . $this->shortenPath($minFilePath));
      $this->output->dump('  Size: ' . (\filesize($minFilePath) / 1000) . ' Ko');

      $this->output->step('OK minify()');
    } catch (\Throwable $e) {
      $this->output->step('KO minify()');
      $this->output->error('minify() : ' . $e->getMessage());
      throw $e;
    }
  }


  /**
   * Registers a file for process() to delete at the end of a successful build; a failed build
   * leaves it in place.
   */
  protected function addTmpFile(string $file): self
  {
    $this->tmpFiles[] = $file;
    return $this;
  }

  /**
   * The base folder, kept as given (setBuildPaths() passes `<base>/`); shortenPath() logs the
   * paths under it as `@BASE/...`. The folder is never created.
   *
   * @throws LessMakerException ('Base directory does not exist: <path>') when the folder does not exist
   */
  protected function setBasePath(string $basePath): self
  {
    if (!is_dir($basePath)) {
      throw new LessMakerException('Base directory does not exist: ' . $basePath);
    }

    $this->basePath = $basePath;

    return $this;
  }

  /**
   * The folder for temporary files, kept as given (setBuildPaths() passes `<base>/tmp/`), so a
   * subclass appends a file name to it; shortenPath() logs the paths under it as `@TMP/...`.
   * The folder is never created.
   *
   * @throws LessMakerException ('Temporary path does not exist: <path>') when the folder does not exist
   */
  protected function setTmpPath(string $tmpPath): self
  {
    if (!is_dir($tmpPath)) {
      throw new LessMakerException('Temporary path does not exist: ' . $tmpPath);
    }

    $this->tmpPath = $tmpPath;

    return $this;
  }

  /**
   * The folder process() writes the theme files to, kept as given (setBuildPaths() passes
   * `<base>/<target>/css/`): the file names are appended to it, so it ends with a separator.
   * The folder is never created.
   *
   * @throws LessMakerException ('Target path does not exist: <path>') when the folder does not exist
   */
  protected function setTargetCssPath(string $targetCssPath): self
  {
    if (!is_dir($targetCssPath)) {
      throw new LessMakerException('Target path does not exist: ' . $targetCssPath);
    }

    $this->targetCssPath = $targetCssPath;

    return $this;
  }

  /**
   * The folder addFont() copies the font files to, kept as given (setBuildPaths() passes
   * `<base>/<target>/fonts/`): the file names are appended to it, so it ends with a separator;
   * shortenPath() logs the paths under it as `@FONTS/...`. The folder is never created.
   *
   * @throws LessMakerException ('Fonts path does not exist: <path>') when the folder does not exist
   */
  protected function setTargetFontPath(string $targetFontPath): self
  {
    if (!is_dir($targetFontPath)) {
      throw new LessMakerException('Fonts path does not exist: ' . $targetFontPath);
    }

    $this->targetFontPath = $targetFontPath;

    return $this;
  }


  /**
   * Copies a file, replacing the target.
   *
   * @throws LessMakerException ('Font file not copied: <source> to <target>') when the source is
   *                            missing or the copy fails
   */
  protected function copyFile(string $source, string $target): void
  {
    $this->output->dump('Copy file');
    $this->output->dump('  Source: ' . $this->shortenPath($source));
    $this->output->dump('  Target: ' . $this->shortenPath($target));

    // a failure throws (it was logged and skipped); copy() fails with a warning and false
    if (!\file_exists($source) || false === @copy($source, $target)) {
      $this->output->dump('  KO');
      throw new LessMakerException('Font file not copied: ' . $source . ' to ' . $target);
    }

    $this->output->dump('  OK');
  }

  /**
   * Deletes a file; an empty path, a missing path and a folder are skipped. A file that cannot be
   * deleted is logged as an error, not thrown: the build is done by then.
   */
  protected function removeFile(string $path): void
  {
    if ($path && \file_exists($path) && is_file($path)) {
      $this->output->dump('Remove file:');
      $this->output->dump('  File: ' . $this->shortenPath($path));
      // unlink() warns and returns false: the failure used to go unlogged
      if (false === @\unlink($path)) {
        $this->output->dump('  KO');
        $this->output->error('Error removing file ' . $this->shortenPath($path));
        return;
      }

      $this->output->dump('  OK');
    }
  }

  /**
   * Writes $content to $path, replacing the file. No chmod: the file gets the default permissions.
   *
   * @param bool $showSize log the size written (dump verbosity)
   *
   * @throws LessMakerException ('File not written: <path>') when the write fails
   */
  protected function dumpFile(string $path, string $content, bool $showSize = true): void
  {
    $this->output->dump('Dumping content to file');
    $this->output->dump('  File: ' . $this->shortenPath($path));

    // a failed write throws: it was logged, and a file left by the previous build
    // passed the next check, so a stale theme was compiled. No chmod 0777 any more:
    // the file gets the default permissions.
    if (false === @\file_put_contents($path, $content)) {
      $this->output->dump('  KO');
      throw new LessMakerException('File not written: ' . $path);
    }

    $this->output->dump('  OK');
    if (true === $showSize) {
      $this->output->dump('  Size: ' . (\filesize($path) / 1000) . ' Ko');
    }
  }


  /**
   * The path with forward slashes; with $stripCwd, the current directory (with its trailing slash)
   * removed from it.
   */
  protected function cleanPath(string $path, bool $stripCwd = false): string
  {
    $path = str_replace('\\', '/', $path);
    if ($stripCwd) {
      $cwd = $this->cleanPath(getcwd() . '/');
      $path = str_replace($cwd, '', $path);
    }
    return $path;
  }

  /**
   * The path as logged: forward slashes, and the start replaced by `@TMP/`, `@FONTS/` or `@BASE/`
   * when it is under the tmp, target fonts or base folder (checked in that order). Before
   * setBuildPaths() only the slashes change.
   */
  protected function shortenPath(string $path): string
  {
    // the paths are null until setBuildPaths(): nothing to shorten then
    $basePath = $this->cleanPath($this->basePath ?? '');
    $tmpPath = $this->cleanPath($this->tmpPath ?? '');
    $localFontPath = $this->cleanPath($this->targetFontPath ?? '');

    $path = $this->cleanPath($path);

    if ($tmpPath && strpos($path, $tmpPath) === 0) {
      $path = substr($path, strlen($tmpPath));
      return '@TMP/' . $path;
    }

    if ($localFontPath && strpos($path, $localFontPath) === 0) {
      $path = substr($path, strlen($localFontPath));
      return '@FONTS/' . $path;
    }

    if ($basePath && strpos($path, $basePath) === 0) {
      $path = substr($path, strlen($basePath));
      return '@BASE/' . $path;
    }

    return $path;
  }


  /**
   * Adds the files of the given sections to the merger, in section order; mobile, screen and print
   * each wrapped in its @media query (mobile below `@screen-breakpoint`, screen from it).
   *
   * @param list<string> $types section names
   */
  private function buildLess(Merger $merger, array $types): void
  {
    $this->output->info('Add LESS for types: ' . implode(', ', $types));

    $types = array_unique($types);

    foreach ($this->files as $type => $files) {
      if (empty($files)) {
        continue;
      }

      if (!in_array($type, $types)) {
        continue;
      }

      if ('mobile' === $type) {
        $merger->addString('@media(max-width: @' . $this->screenBreakpointName . ' - 1px){ ');
        $mediaQ = true;
      } elseif ('screen' === $type) {
        $merger->addString('@media(min-width: @' . $this->screenBreakpointName . '){ ');
        $mediaQ = true;
      } elseif ('print' === $type) {
        $merger->addString('@media print { ');
        $mediaQ = true;
      } else {
        $mediaQ = false;
      }

      foreach ($files as $path) {
        $this->output->dump(' - ' . str_pad(strtoupper($type), 10, ' ', STR_PAD_RIGHT) . ' ' . $this->shortenPath($path));
        $merger->addFile($path);
      }

      if ($mediaQ) {
        $merger->addString('}');
      }
    }
  }

  /**
   * Deletes the files registered with addTmpFile().
   */
  private function clean(): void
  {
    if ($this->tmpFiles) {
      $this->output->step('cleanUp()');
      foreach ($this->tmpFiles as $file) {
        if ($file) {
          $this->removeFile($file);
        }
      }
      $this->output->step('OK cleanUp()');
    }
  }
}
