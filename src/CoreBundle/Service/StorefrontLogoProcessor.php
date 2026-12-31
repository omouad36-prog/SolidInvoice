<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Service;

use GdImage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

/**
 * Normalize untrusted uploads to a bounded, metadata-free raster.
 * Inspect dimensions before GD decodes the compressed image.
 */
final class StorefrontLogoProcessor
{
    public const MAX_INPUT_BYTES = 8 * 1024 * 1024;
    public const MAX_POST_BYTES = 9 * 1024 * 1024;
    public const MAX_OUTPUT_BYTES = 256 * 1024;
    public const MAX_DIMENSION = 6000;
    public const MAX_PIXELS = 16_000_000;
    public const MAX_OUTPUT_DIMENSION = 768;
    private const MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    /** @return array{mime: string, data: string, width: int, height: int} */
    public function process(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw new InvalidArgumentException(in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'logo_too_large' : 'logo_invalid');
        }
        if ($file->getSize() > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('logo_too_large');
        }

        $path = $file->getPathname();
        $mime = $file->getMimeType();
        if (! in_array($mime, self::MIME_TYPES, true)) {
            throw new InvalidArgumentException('logo_unsupported');
        }
        $dimensions = @getimagesize($path);
        if ($dimensions === false || ($dimensions['mime'] ?? null) !== $mime || $dimensions[0] < 1 || $dimensions[1] < 1) {
            throw new InvalidArgumentException('logo_invalid');
        }
        if ($dimensions[0] > self::MAX_DIMENSION || $dimensions[1] > self::MAX_DIMENSION || $dimensions[0] * $dimensions[1] > self::MAX_PIXELS) {
            throw new InvalidArgumentException('logo_dimensions');
        }

        $bytes = @file_get_contents($path);
        if ($bytes === false || strlen($bytes) > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('logo_invalid');
        }
        // Do not accept a partially decoded JPEG/PNG accompanied by a GD warning.
        try {
            set_error_handler(static function (int $severity, string $message): never {
                throw new InvalidArgumentException('logo_invalid');
            });
            try {
                $source = imagecreatefromstring($bytes);
            } finally {
                restore_error_handler();
            }
        } catch (Throwable) {
            throw new InvalidArgumentException('logo_invalid');
        } finally {
            unset($bytes);
        }
        if (! $source instanceof GdImage || imagesx($source) !== $dimensions[0] || imagesy($source) !== $dimensions[1]) {
            throw new InvalidArgumentException('logo_invalid');
        }

        $orientation = 1;
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path, 'IFD0');
            $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        }
        $max = min(self::MAX_OUTPUT_DIMENSION, max($dimensions[0], $dimensions[1]));
        $alpha = $mime !== 'image/jpeg';

        try {
            do {
                $scale = $max / max($dimensions[0], $dimensions[1]);
                $width = max(1, (int) round($dimensions[0] * $scale));
                $height = max(1, (int) round($dimensions[1] * $scale));
                $canvas = imagecreatetruecolor($width, $height);
                if (! $canvas instanceof GdImage) {
                    break;
                }
                if ($alpha) {
                    imagealphablending($canvas, false);
                    imagesavealpha($canvas, true);
                    imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
                }
                if (! imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $dimensions[0], $dimensions[1])) {
                    break;
                }
                // Apply EXIF orientation only after shrinking, avoiding a second
                // full-resolution allocation. Metadata is never copied to output.
                if ($mime === 'image/jpeg') {
                    $canvas = $this->orient($canvas, $orientation);
                }
                foreach ($this->encodings($mime) as [$outputMime, $quality]) {
                    $binary = $this->encode($canvas, $outputMime, $quality);
                    if ($binary === null || strlen($binary) > self::MAX_OUTPUT_BYTES) {
                        continue;
                    }
                    $info = @getimagesizefromstring($binary);
                    if ($info !== false && ($info['mime'] ?? null) === $outputMime) {
                        return [
                            'mime' => $outputMime,
                            'data' => base64_encode($binary),
                            'width' => $info[0],
                            'height' => $info[1],
                        ];
                    }
                }
                unset($canvas);
                $max = (int) floor($max * 0.8);
            } while ($max >= 16);
        } catch (Throwable) {
            throw new InvalidArgumentException('logo_processing');
        }

        throw new InvalidArgumentException('logo_processing');
    }

    /** @return list<array{string, int}> */
    private function encodings(string $mime): array
    {
        if ($mime === 'image/jpeg') {
            return array_map(static fn (int $quality): array => ['image/jpeg', $quality], [90, 82, 72, 60]);
        }
        $encodings = $mime === 'image/png' ? [['image/png', 9]] : [];
        if (function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false)) {
            foreach ([88, 80, 70, 60] as $quality) {
                $encodings[] = ['image/webp', $quality];
            }
        }
        // PNG is a safe lossless fallback if a WebP encoder is unavailable.
        if ($mime === 'image/webp') {
            $encodings[] = ['image/png', 9];
        }

        return $encodings;
    }

    private function encode(GdImage $canvas, string $mime, int $quality): ?string
    {
        ob_start();
        try {
            $ok = match ($mime) {
                'image/png' => @imagepng($canvas, null, $quality),
                'image/jpeg' => @imagejpeg($canvas, null, $quality),
                'image/webp' => @imagewebp($canvas, null, $quality),
            };
            $binary = ob_get_contents();

            return $ok && is_string($binary) && $binary !== '' ? $binary : null;
        } finally {
            ob_end_clean();
        }
    }

    private function orient(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = imagerotate($image, $angle, 0);
            if (! $rotated instanceof GdImage) {
                throw new InvalidArgumentException('logo_processing');
            }

            return $rotated;
        }

        return $image;
    }
}
