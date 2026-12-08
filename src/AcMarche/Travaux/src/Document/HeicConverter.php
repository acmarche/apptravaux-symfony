<?php

namespace AcMarche\Travaux\Document;

use Psr\Log\LoggerInterface;

/**
 * Converts HEIC/HEIF pictures (iPhone) to JPEG, as the GD driver used by LiipImagine cannot read them.
 */
class HeicConverter
{
    private const MIMES = ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function supports(string $mime): bool
    {
        return in_array(strtolower($mime), self::MIMES, true)
            && class_exists(\Imagick::class)
            && [] !== \Imagick::queryFormats('HEIC');
    }

    /**
     * Converts the file in place to a sibling .jpg file and removes the original.
     *
     * @return string|null the new file name (basename), or null if conversion failed
     */
    public function convert(string $filePath): ?string
    {
        $target = preg_replace('#\.[^./]*$#', '', $filePath).'.jpg';

        try {
            $imagick = new \Imagick($filePath);
            $imagick->setIteratorIndex(0);
            if (method_exists($imagick, 'autoOrient')) {
                $imagick->autoOrient();
            }
            $imagick->setImageFormat('jpeg');
            $imagick->setImageCompressionQuality(90);
            $imagick->stripImage();
            $imagick->writeImage($target);
            $imagick->clear();
        } catch (\Throwable $e) {
            $this->logger->error('HEIC conversion failed for '.$filePath.': '.$e->getMessage());

            return null;
        }

        if ($target !== $filePath) {
            @unlink($filePath);
        }

        return basename($target);
    }
}
