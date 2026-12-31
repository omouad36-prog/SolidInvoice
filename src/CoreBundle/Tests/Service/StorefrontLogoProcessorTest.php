<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Tests\Service;

use GdImage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SolidInvoice\CoreBundle\Service\StorefrontLogoProcessor;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class StorefrontLogoProcessorTest extends TestCase
{
    public static function formats(): iterable
    {
        yield 'PNG alpha' => ['image/png', true];
        yield 'JPEG' => ['image/jpeg', false];
        yield 'WebP alpha' => ['image/webp', true];
    }

    #[DataProvider('formats')]
    public function testLargerUploadsAreBoundedWithoutCropping(string $mime, bool $alpha): void
    {
        $file = tempnam(sys_get_temp_dir(), 'logo-normalize-');
        try {
            self::assertTrue(is_string($file));
            self::writeNoise($file, $mime, $alpha);
            self::assertGreaterThan(StorefrontLogoProcessor::MAX_OUTPUT_BYTES, filesize($file));
            self::assertLessThanOrEqual(StorefrontLogoProcessor::MAX_INPUT_BYTES, filesize($file));
            $result = (new StorefrontLogoProcessor())->process(new UploadedFile($file, 'fixture', $mime, null, true));
            $binary = base64_decode($result['data'], true);
            self::assertIsString($binary);
            self::assertLessThanOrEqual(StorefrontLogoProcessor::MAX_OUTPUT_BYTES, strlen($binary));
            $info = getimagesizefromstring($binary);
            self::assertIsArray($info);
            self::assertSame($result['mime'], $info['mime']);
            self::assertLessThanOrEqual(StorefrontLogoProcessor::MAX_OUTPUT_DIMENSION, max($info[0], $info[1]));
            self::assertEqualsWithDelta(1600 / 900, $info[0] / $info[1], 0.02);
            self::assertLessThan(1600, $info[0]);
            $decoded = imagecreatefromstring($binary);
            self::assertInstanceOf(GdImage::class, $decoded);
            if ($alpha) {
                $corner = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
                self::assertGreaterThanOrEqual(110, $corner['alpha']);
            }
        } finally {
            @unlink($file);
        }
    }

    public function testSmallPngAndJpegExifOrientationAreSafelyNormalized(): void
    {
        $png = tempnam(sys_get_temp_dir(), 'logo-small-');
        $jpg = tempnam(sys_get_temp_dir(), 'logo-exif-');
        try {
            $image = imagecreatetruecolor(120, 80);
            imagefill($image, 0, 0, imagecolorallocate($image, 80, 120, 170));
            imagepng($image, $png);
            imagejpeg($image, $jpg, 95);
            $originalJpeg = file_get_contents($jpg);
            $tiff = "II\x2A\x00\x08\x00\x00\x00" . pack('v', 1) . pack('vvVv', 0x0112, 3, 1, 6) . "\x00\x00" . pack('V', 0);
            $exif = "Exif\x00\x00" . $tiff;
            file_put_contents($jpg, substr($originalJpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($originalJpeg, 2));
            self::assertSame(6, exif_read_data($jpg)['Orientation']);
            $processor = new StorefrontLogoProcessor();
            $small = $processor->process(new UploadedFile($png, 'small.png', 'image/png', null, true));
            self::assertSame([120, 80], [$small['width'], $small['height']]);
            $rotated = $processor->process(new UploadedFile($jpg, 'rotated.jpg', 'image/jpeg', null, true));
            self::assertSame([80, 120], [$rotated['width'], $rotated['height']]);
            self::assertSame('image/jpeg', $rotated['mime']);
            self::assertStringNotContainsString("Exif\x00\x00", base64_decode($rotated['data'], true));
        } finally {
            @unlink($png);
            @unlink($jpg);
        }
    }

    public function testRejectsMalformedUnsupportedOversizeAndExcessiveDimensions(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'logo-invalid-');
        try {
            $processor = new StorefrontLogoProcessor();
            $assertError = static function (string $expected, string $name = 'test.png', int $error = UPLOAD_ERR_OK) use ($processor, $file): void {
                clearstatcache(true, $file);
                try {
                    $processor->process(new UploadedFile($file, $name, null, $error, true));
                    self::fail('Invalid logo was accepted');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame($expected, $exception->getMessage());
                }
            };
            file_put_contents($file, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
            $assertError('logo_unsupported', 'test.svg');
            file_put_contents($file, "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic");
            $assertError('logo_unsupported', 'test.heic');
            $handle = fopen($file, 'wb');
            ftruncate($handle, StorefrontLogoProcessor::MAX_INPUT_BYTES + 1);
            fclose($handle);
            $assertError('logo_too_large');
            file_put_contents($file, 'upload error fixture');
            $assertError('logo_too_large', 'test.png', UPLOAD_ERR_INI_SIZE);
            $large = imagecreatetruecolor(StorefrontLogoProcessor::MAX_DIMENSION + 1, 1);
            imagepng($large, $file);
            $assertError('logo_dimensions');
            $image = imagecreatetruecolor(100, 100);
            imagepng($image, $file);
            $valid = file_get_contents($file);
            // Change only IHDR dimensions; a decompressor must never be invoked.
            $ihdr = pack('NN', 5000, 3500) . substr($valid, 24, 5);
            $header = 'IHDR' . $ihdr;
            file_put_contents($file, substr($valid, 0, 8) . pack('N', 13) . $header . pack('N', crc32($header)) . substr($valid, 33));
            $assertError('logo_dimensions');
            file_put_contents($file, substr($valid, 0, 40));
            $assertError('logo_invalid');
        } finally {
            @unlink($file);
        }
    }

    public static function writeNoise(string $path, string $mime, bool $alpha): void
    {
        $width = 1600;
        $height = 900;
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $state = 8127;
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $state = ($state * 1664525 + 1013904223) & 0xffffffff;
                $color = ($state >> 8) & 0xffffff;
                if ($alpha && $x < 150 && $y < 150) {
                    $color |= 127 << 24;
                }
                imagesetpixel($image, $x, $y, $color);
            }
        }
        match ($mime) {
            'image/png' => imagepng($image, $path, 3),
            'image/jpeg' => imagejpeg($image, $path, 100),
            'image/webp' => imagewebp($image, $path, 100),
        };
    }
}
