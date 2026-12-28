<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 *
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\CoreBundle\Service;

use InvalidArgumentException;
use SolidInvoice\CoreBundle\Entity\Product;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Ulid;
use function bin2hex;
use function in_array;
use function is_file;
use function pathinfo;
use function random_bytes;
use function str_contains;
use function str_starts_with;

/**
 * Stores and resolves tenant-isolated product images on the persistent config volume.
 */
final readonly class ProductImageStorage
{
    private const array ALLOWED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const int MAX_BYTES = 2_097_152; // 2 MiB

    private Filesystem $filesystem;

    public function __construct(
        #[Autowire('%env(SOLIDINVOICE_CONFIG_DIR)%')]
        private string $configDir,
    ) {
        $this->filesystem = new Filesystem();
    }

    public function store(UploadedFile $file, Ulid $companyId, ?string $previousRelativePath = null): string
    {
        if (! $file->isValid()) {
            throw new InvalidArgumentException('product.image.invalid_upload');
        }

        if ($file->getSize() > self::MAX_BYTES) {
            throw new InvalidArgumentException('product.image.too_large');
        }

        $mime = (string) $file->getMimeType();
        if (! isset(self::ALLOWED_MIME_TYPES[$mime])) {
            throw new InvalidArgumentException('product.image.invalid_type');
        }

        $ext = self::ALLOWED_MIME_TYPES[$mime];
        $companyDir = $companyId->toBase32();
        $targetDir = $this->baseDir() . '/' . $companyDir;
        $this->filesystem->mkdir($targetDir);

        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $file->move($targetDir, $filename);

        if ($previousRelativePath !== null && $previousRelativePath !== '') {
            $this->delete($previousRelativePath, $companyId);
        }

        return $companyDir . '/' . $filename;
    }

    public function resolveForProduct(Product $product, Ulid $expectedCompanyId): ?string
    {
        $relative = $product->getImagePath();
        if ($relative === null || $relative === '' || str_contains($relative, '..')) {
            return null;
        }

        $expectedPrefix = $expectedCompanyId->toBase32() . '/';
        if (! str_starts_with($relative, $expectedPrefix)) {
            return null;
        }

        $fullPath = $this->baseDir() . '/' . $relative;

        return is_file($fullPath) ? $fullPath : null;
    }

    public function delete(?string $relativePath, Ulid $expectedCompanyId): void
    {
        if ($relativePath === null || $relativePath === '' || str_contains($relativePath, '..')) {
            return;
        }

        $expectedPrefix = $expectedCompanyId->toBase32() . '/';
        if (! str_starts_with($relativePath, $expectedPrefix)) {
            return;
        }

        $fullPath = $this->baseDir() . '/' . $relativePath;
        if (is_file($fullPath)) {
            $this->filesystem->remove($fullPath);
        }
    }

    public function contentTypeForPath(string $path): string
    {
        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }

    private function baseDir(): string
    {
        return rtrim($this->configDir, '/') . '/product-images';
    }
}
