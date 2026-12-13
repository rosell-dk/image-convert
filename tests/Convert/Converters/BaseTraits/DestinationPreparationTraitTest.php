<?php

namespace ImageConvert\Tests\Convert\Converters\BaseTraits;

use ImageConvert\Convert\Exceptions\ConversionFailed\FileSystemProblems\CreateDestinationFolderException;
use ImageConvert\Tests\Convert\Exposers\AbstractConverterExposer;
use ImageConvert\Tests\Convert\TestConverters\DestinationFolderRaceStreamWrapper;
use ImageConvert\Tests\Convert\TestConverters\ExposedConverter;

use PHPUnit\Framework\TestCase;

class DestinationPreparationTraitTest extends TestCase
{
    const SCHEME = 'ic-race-destination';

    public static function getImageFolder()
    {
        return realpath(__DIR__ . '/../../../images');
    }

    public static function getImagePath($image)
    {
        return self::getImageFolder() . '/' . $image;
    }

    private function registerStreamWrapper()
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }

        DestinationFolderRaceStreamWrapper::reset();
        $this->assertTrue(
            stream_wrapper_register(self::SCHEME, DestinationFolderRaceStreamWrapper::class)
        );
    }

    private function unregisterStreamWrapper()
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }

        DestinationFolderRaceStreamWrapper::reset();
    }

    private function createConverterWithDestination($destination)
    {
        $converter = ExposedConverter::createInstance(
            self::getImagePath('test.jpg'),
            self::getImagePath('test.jpg.webp')
        );
        $converter->setDestination($destination);

        return $converter;
    }

    public function testDestinationFolderCreatedByConcurrentRequestDoesNotCauseException()
    {
        $this->registerStreamWrapper();

        try {
            $converter = $this->createConverterWithDestination(self::SCHEME . '://folder/file.webp');
            $exposer = new AbstractConverterExposer($converter);

            $exposer->createWritableDestinationFolder();

            $this->assertTrue(DestinationFolderRaceStreamWrapper::$folderExists);
        } finally {
            $this->unregisterStreamWrapper();
        }
    }

    public function testDestinationFolderCreationFailureStillThrows()
    {
        $this->registerStreamWrapper();
        DestinationFolderRaceStreamWrapper::$simulateConcurrentCreation = false;

        try {
            $this->expectException(CreateDestinationFolderException::class);

            $converter = $this->createConverterWithDestination(self::SCHEME . '://folder/file.webp');
            $exposer = new AbstractConverterExposer($converter);
            $exposer->createWritableDestinationFolder();
        } finally {
            $this->unregisterStreamWrapper();
        }
    }
}
