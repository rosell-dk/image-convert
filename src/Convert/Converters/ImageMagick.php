<?php

namespace ImageConvert\Convert\Converters;

use ExecWithFallback\ExecWithFallback;
use LocateBinaries\LocateBinaries;

use ImageConvert\Convert\Converters\AbstractConverter;
use ImageConvert\Convert\Converters\ConverterTraits\ExecTrait;
use ImageConvert\Convert\Converters\ConverterTraits\EncodingAutoTrait;
use ImageConvert\Convert\Exceptions\ConversionFailed\ConverterNotOperational\SystemRequirementsNotMetException;
use ImageConvert\Convert\Exceptions\ConversionFailedException;
use ImageConvert\Options\OptionFactory;

//use ImageConvert\Convert\Exceptions\ConversionFailed\InvalidInput\TargetNotFoundException;

/**
 * Convert images to webp by calling imagemagick binary.
 *
 * @package    ImageConvert
 * @author     Bjørn Rosell <it@rosell.dk>
 * @since      Class available since Release 2.0.0
 */
class ImageMagick extends AbstractConverter
{
    use ExecTrait;
    use EncodingAutoTrait;

    private $version;   /* full version string - set in checkOperationality() */
    private $versionNumber;  /* extracted version number or "unknown" */

    protected function getUnsupportedDefaultOptions()
    {
        return [
            'size-in-percentage',
        ];
    }

    /**
     *  Get the options unique for this converter
     *
     * @return  array  Array of options
     */
    public function getUniqueOptions($imageType)
    {
        return OptionFactory::createOptions([
            self::niceOption(),
            ['try-common-system-paths', 'boolean', [
                'title' => 'Try locating ImageMagick in common system paths',
                'description' =>
                    'If set, the converter will look for ImageMagick binaries ("magick", or legacy "convert") ' .
                    'residing in common system locations such as "/usr/bin/magick". ' .
                    'Candidates are only used after verifying that they identify as ImageMagick, so on Windows ' .
                    'the unrelated filesystem tool "C:\\Windows\\System32\\convert.exe" is never executed (rosell-dk/webp-convert#377). ',
                'default' => true,
                'ui' => [
                    'component' => 'checkbox',
                    'advanced' => true
                ]
            ]],
        ]);
    }

    // To futher improve this converter, I could check out:
    // https://github.com/Orbitale/ImageMagickPHP

    private $binaryPath = null;

    /**
     * Check whether a candidate binary actually identifies as ImageMagick.
     *
     * This matters on Windows, where a bare "convert" resolves to the
     * filesystem tool in C:\Windows\System32, which exists on every machine
     * but has nothing to do with ImageMagick (rosell-dk/webp-convert#377).
     * That particular binary is rejected outright, without executing it.
     * Other candidates are verified by running "<candidate> -version" and
     * requiring both a zero exit code and "ImageMagick" in the output.
     *
     * @param  string $candidate  Binary name or path to check
     * @return bool
     */
    private function isImageMagickBinary($candidate)
    {
        if ($this->isUnrelatedWindowsConvert($candidate)) {
            return false;
        }
        ExecWithFallback::exec($candidate . ' -version 2>&1', $output, $returnCode);
        if ($returnCode != 0) {
            return false;
        }
        if (!is_array($output)) {
            return false;
        }
        return (stripos(implode("\n", $output), 'ImageMagick') !== false);
    }

    /**
     * Check whether a candidate is the unrelated Windows filesystem convert tool.
     *
     * On Windows, C:\Windows\System32\convert.exe exists on every machine and
     * must never be executed with converter arguments (rosell-dk/webp-convert#377).
     * Its SysWOW64 and Sysnative variants are the same tool. A bare "convert"
     * candidate on Windows resolves to it through PATH and is rejected as well;
     * on other systems "convert" is the legitimate legacy ImageMagick 6 command.
     *
     * @param  string    $candidate  Binary name or path to check
     * @param  bool|null $isWindows  Optional OS override (mainly for tests)
     * @return bool
     */
    private function isUnrelatedWindowsConvert($candidate, $isWindows = null)
    {
        if (is_null($isWindows)) {
            $isWindows = (stripos(PHP_OS, 'WIN') === 0);
        }
        $normalized = str_replace('\\', '/', $candidate);
        if (preg_match('#(^|/)(system32|syswow64|sysnative)/convert(\\.exe)?$#i', $normalized)) {
            return true;
        }
        if ($isWindows && (strpos($normalized, '/') === false)) {
            return in_array(strtolower($normalized), ['convert', 'convert.exe'], true);
        }
        return false;
    }

    /**
     * Return the first candidate that verifies as ImageMagick, or null.
     *
     * @param  array         $candidates  Binary names/paths, in preference order
     * @param  callable|null $verifier    Optional verification callable (mainly for tests).
     *                                    Defaults to isImageMagickBinary().
     * @return string|null
     */
    private function selectImageMagickBinary($candidates, $verifier = null)
    {
        if (is_null($verifier)) {
            $verifier = [$this, 'isImageMagickBinary'];
        }
        foreach ($candidates as $candidate) {
            if (call_user_func($verifier, $candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * The IM7 unified "magick" CLI needs the "convert" subcommand before
     * image settings: "magick -strip in.jpg webp:out.webp" fails with
     * "no images found for operation '-strip'", while
     * "magick convert -strip in.jpg webp:out.webp" works. The legacy
     * "convert" binary (IM6, and the IM7 compatibility shim) already
     * implies the subcommand, so it gets none.
     *
     * @param  string $binaryPath  Selected binary (name or path)
     * @return string  " convert" for the magick binary, "" otherwise
     */
    private function getConvertSubCommand($binaryPath)
    {
        $baseName = strtolower(basename(str_replace('\\', '/', $binaryPath)));
        if ($baseName === 'magick' || $baseName === 'magick.exe') {
            return ' convert';
        }
        return '';
    }

    private function getPath()
    {
        if (!is_null($this->binaryPath)) {
            return $this->binaryPath;
        }

        if (defined('IMAGECONVERT_IMAGEMAGICK_PATH')) {
            $this->binaryPath = constant('IMAGECONVERT_IMAGEMAGICK_PATH');
            return $this->binaryPath;
        }
        if (!empty(getenv('IMAGECONVERT_IMAGEMAGICK_PATH'))) {
            $this->binaryPath = getenv('IMAGECONVERT_IMAGEMAGICK_PATH');
            return $this->binaryPath;
        }

        // Since ImageMagick 7 the command is "magick"; "convert" is the
        // legacy (v6) name. Prefer "magick", but only ever use a candidate
        // after verifying that it identifies as ImageMagick - a bare
        // "convert" on Windows is the filesystem tool, not ImageMagick
        // (rosell-dk/webp-convert#377)
        $candidates = [];
        if ($this->options['try-common-system-paths']) {
            $candidates = array_merge(
                $candidates,
                LocateBinaries::locateInCommonSystemPaths('magick'),
                LocateBinaries::locateInCommonSystemPaths('convert')
            );
        }
        $candidates[] = 'magick';
        $candidates[] = 'convert';

        $selected = $this->selectImageMagickBinary($candidates);
        // No verified binary: fall back to "magick" (not bare "convert", which
        // on Windows would be the filesystem tool). The operationality check
        // will then fail cleanly with "imagemagick is not installed"
        $this->binaryPath = (!is_null($selected) ? $selected : 'magick');
        return $this->binaryPath;
    }

    private function getVersion()
    {
        ExecWithFallback::exec($this->getPath() . ' -version 2>&1', $output, $returnCode);
        if (($returnCode == 0) && isset($output[0])) {
            return $output[0];
        } else {
            return 'unknown';
        }
    }

    public function isInstalled()
    {
        ExecWithFallback::exec($this->getPath() . ' -version 2>&1', $output, $returnCode);
        return ($returnCode == 0);
    }

    public function isDelegateInstalled($delegate)
    {
        ExecWithFallback::exec($this->getPath() . ' -list delegate 2>&1', $output, $returnCode);
        foreach ($output as $line) {
            if (preg_match('#' . $delegate . '\\s*=#i', $line)) {
                return true;
            }
        }

        // try other command
        ExecWithFallback::exec($this->getPath() . ' -list configure 2>&1', $output, $returnCode);
        foreach ($output as $line) {
            if (preg_match('#DELEGATE.*' . $delegate . '#i', $line)) {
                return true;
            }
        }

        // PS, convert -version does not output delegates on travis, so it is not reliable
        return false;
    }

    /**
     * Check (general) operationality of imagack converter executable
     *
     * @throws SystemRequirementsNotMetException  if system requirements are not met
     */
    public function checkOperationality()
    {
        $this->checkOperationalityExecTrait();

        if (!$this->isInstalled()) {
            throw new SystemRequirementsNotMetException(
                'imagemagick is not installed (cannot execute: "' . $this->getPath() . '")'
            );
        }

        $this->version = $this->getVersion();

        preg_match('#\d+\.\d+\.\d+[\d\.\-]+#', $this->version, $matches);
        $this->versionNumber = (isset($matches[0]) ? $matches[0] : 'unknown');
    }

    private function formatToLookFor($imageType)
    {
        switch ($imageType) {
            case 'jpeg':
            case 'png':
            case 'webp':
            case 'gif':
                return strtoupper($imageType) . '\\*\s+' . strtoupper($imageType);
                break;
            case 'avif':
                return 'AVIF* HEIC';
                break;
        }
        throw new SystemRequirementsNotMetException($imageType . ' format is not supported');
    }

    /**
     * Converters may override this for the purpose of performing checks on the concrete file.
     *
     * This can for example be used for rejecting big uploads in cloud converters or rejecting unsupported
     * image types.
     *
     * @param  string $sourceType  (last part of mime type, ie "jpeg")
     * @param  string $destinationType
     * @return void
     */
    public function checkConvertability($sourceType, $destinationType)
    {

        ExecWithFallback::exec($this->getPath() . ' -list format 2>&1', $output, $returnCode);

        // Check source
        $sourceSupported = false;
        $lookFor = self::formatToLookFor($sourceType) . '\s*r';
        foreach ($output as $line) {
            //$this->logLn($line);
            if (preg_match('#' . $lookFor . '#i', $line)) {
                $sourceSupported = true;
                break;
            }
        }
        if (!$sourceSupported) {
            throw new SystemRequirementsNotMetException($sourceType . ' format is not supported');
        }

        // Check destination
        $destinationSupported = false;
        $lookFor = self::formatToLookFor($destinationType) . '\s*.w';
        foreach ($output as $line) {
            //$this->logLn($line);
            if (preg_match('#' . $lookFor . '#i', $line)) {
                $destinationSupported = true;
                break;
            }
        }
        if (!$sourceSupported) {
            throw new SystemRequirementsNotMetException($sourceType . ' format is not supported');
        }

/*

        $needsDelegates = ['webp'];     // TODO: avif needs to check for 'heic' delegate

        // TODO:
        // This command seems to be what we are really looking for:
        // magick -list format | grep HEIC
        // Only question is: when was it introduced?

        if (in_array($sourceType, $needsDelegates)) {
            if (!$this->isDelegateInstalled($sourceType)) {
                throw new SystemRequirementsNotMetException($sourceType . ' delegate missing');
            }
        }

        if (in_array($destinationType, $needsDelegates)) {
            if (!$this->isDelegateInstalled($destinationType)) {
                throw new SystemRequirementsNotMetException($destinationType . ' delegate missing');
            }
        }
*/
        /*
        Commented out the following test, because I have AVIF working in 6.9.11-60.
        So, which version was it actually introduced?

        if (($sourceType == 'avif') || ($destinationType == 'avif')) {
            if (version_compare($this->versionNumber, '7.0.25', '<')) {
                throw new SystemRequirementsNotMetException(
                    'Your version of imagemagick does not support AVIF. You need at least imagemagick 7.0.25' .
                    ' (your version is: ' . $this->versionNumber . ')'
                );
            }
        }*/
    }

    /**
     * Prepend webp command line arguments to array
     *
     * @param  array commandArguments
     * @param  string $versionNumber. Ie "6.9.10-23"
     * @return void
     */
    private function prependWebPCommandLineArguments($commandArguments)
    {
        $options = $this->options;

        if (!is_null($options['preset'])) {
            // "image-hint" is at least available from 6.9.4-0 (I can't see further back)
            if ($options['preset'] != 'none') {
                $imageHint = $options['preset'];
                switch ($imageHint) {
                    case 'drawing':
                    case 'icon':
                    case 'text':
                        $imageHint = 'graph';
                        $this->logLn(
                            'The "preset" value was mapped to "graph" because imagemagick does not support "drawing",' .
                            ' "icon" and "text", but grouped these into one option: "graph".'
                        );
                }
                $commandArguments[] = '-define webp:image-hint=' . escapeshellarg($imageHint);
            }
        }

        if ($options['encoding'] == 'lossless') {
            // lossless is at least available from 6.9.4-0 (I can't see further back)
            $commandArguments[] = '-define webp:lossless=true';
        }

        if ($options['low-memory']) {
            // low-memory is at least available from 6.9.4-0 (I can't see further back)
            $commandArguments[] = '-define webp:low-memory=true';
        }

        if ($options['auto-filter'] === true) {
            // auto-filter is at least available from 6.9.4-0 (I can't see further back)
            $commandArguments[] = '-define webp:auto-filter=true';
        }

        if ($options['metadata'] == 'none') {
            $commandArguments[] = '-strip';
        }

        if ($options['alpha-quality'] !== 100) {
            // alpha-quality is at least available from 6.9.4-0 (I can't see further back)
            $commandArguments[] = '-define webp:alpha-quality=' . strval($options['alpha-quality']);
        }

        if ($options['sharp-yuv'] === true) {
            if (version_compare($this->versionNumber, '7.0.8-26', '>=')) {
                $commandArguments[] = '-define webp:use-sharp-yuv=true';
            } else {
                $this->logLn(
                    'Note: "sharp-yuv" option is not supported in your version of ImageMagick. ' .
                        'ImageMagic >= 7.0.8-26 is required',
                    'italic'
                );
            }
        }

        if ($options['near-lossless'] != 100) {
            if (version_compare($this->versionNumber, '7.0.10-54', '>=')) { // #299
                $commandArguments[] = '-define webp:near-lossless=' . escapeshellarg($options['near-lossless']);
            } else {
                $this->logLn(
                    'Note: "near-lossless" option is not supported in your version of ImageMagick. ' .
                        'ImageMagic >= 7.0.10-54 is required',
                    'italic'
                );
            }
        }

        // "method" is at least available from 6.9.4-0 (I can't see further back)
        $commandArguments[] = '-define webp:method=' . $options['method'];
        return $commandArguments;
    }

    /**
     * Build command line options
     *
     * @return string
     */
    private function createCommandLineOptions()
    {

        $commandArguments = [];

        $options = $this->options;

        switch ($this->destinationType) {
            case 'webp':
                // Available webp options for imagemagick are documented here:
                // - https://imagemagick.org/script/webp.php
                // - https://github.com/ImageMagick/ImageMagick/blob/main/coders/webp.c

                // PS: We should perhaps implement low-memory. Its already in cwebp, it
                // could perhaps be promoted to a general option

                if ($this->isQualityDetectionRequiredButFailing()) {
                    // quality:auto was specified, but could not be determined.
                    // we cannot apply the max-quality logic, but we can provide auto quality
                    // simply by not specifying the quality option.
                } else {
                    $commandArguments[] = '-quality ' . escapeshellarg($this->getCalculatedQuality());
                }
                $commandArguments = $this->prependWebPCommandLineArguments($commandArguments);
                break;

            case 'avif':
                // https://imagemagick.org/script/defines.php (search for "heic:")
                $commandArguments[] = '-quality ' . escapeshellarg($this->options['quality']);
        }

        $commandArguments[] = escapeshellarg($this->source);
        $commandArguments[] = escapeshellarg($this->destinationType . ':' . $this->destination);

        return implode(' ', $commandArguments);
    }

    protected function doActualConvert()
    {
        $this->logLn($this->version);
        $this->logLn('Extracted version number: ' . $this->versionNumber);

        $command = $this->getPath() . $this->getConvertSubCommand($this->getPath()) . ' ' .
            $this->createCommandLineOptions() . ' 2>&1';

        $useNice = ($this->options['use-nice'] && $this->checkNiceSupport());
        if ($useNice) {
            $command = 'nice ' . $command;
        }
        $this->logLn('Executing command: ' . $command);
        ExecWithFallback::exec($command, $output, $returnCode);

        $this->logExecOutput($output);
        if ($returnCode == 0) {
            $this->logLn('success');
        } else {
            $this->logLn('return code: ' . $returnCode);
        }

        if ($returnCode == 127) {
            throw new SystemRequirementsNotMetException('imagemagick is not installed');
        }
        if ($returnCode != 0) {
            throw new SystemRequirementsNotMetException('The exec call failed');
        }
    }
}
