<?php

namespace App\Services\Marketing;

use Illuminate\Http\UploadedFile;
use RuntimeException;

class WebpImageConverter
{
    private const MAX_DIMENSION = 1920;

    private const QUALITY = 80;

    /**
     * Convert an uploaded image to WebP binary.
     *
     * @return array{binary: string, width: int, height: int, mime: string}
     */
    public function convert(UploadedFile $file): array
    {
        if (! function_exists('imagewebp')) {
            throw new RuntimeException(
                'PHP GD imagewebp() is not available. Install/enable GD with WebP support (libwebp) in the PHP runtime.'
            );
        }

        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            throw new RuntimeException('Unable to read uploaded image contents.');
        }

        $source = @imagecreatefromstring($contents);
        if ($source === false) {
            throw new RuntimeException('Uploaded file is not a valid image.');
        }

        $origWidth = imagesx($source);
        $origHeight = imagesy($source);

        [$width, $height] = $this->fitWithinMax($origWidth, $origHeight, self::MAX_DIMENSION);

        if ($width !== $origWidth || $height !== $origHeight) {
            $canvas = imagecreatetruecolor($width, $height);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefilledrectangle($canvas, 0, 0, $width, $height, $transparent);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $origWidth, $origHeight);
            imagedestroy($source);
            $source = $canvas;
        } else {
            imagealphablending($source, true);
            imagesavealpha($source, true);
        }

        ob_start();
        $ok = imagewebp($source, null, self::QUALITY);
        $binary = ob_get_clean();
        imagedestroy($source);

        if (! $ok || $binary === false || $binary === '') {
            throw new RuntimeException('Failed to encode image as WebP.');
        }

        return [
            'binary' => $binary,
            'width' => $width,
            'height' => $height,
            'mime' => 'image/webp',
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function fitWithinMax(int $width, int $height, int $max): array
    {
        if ($width <= $max && $height <= $max) {
            return [$width, $height];
        }

        $scale = min($max / max($width, 1), $max / max($height, 1));

        return [
            max(1, (int) round($width * $scale)),
            max(1, (int) round($height * $scale)),
        ];
    }
}
