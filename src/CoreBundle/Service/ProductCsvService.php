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

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Repository\TaxRepository;
use function array_map;
use function count;
use function fclose;
use function fgetcsv;
use function fopen;
use function fputcsv;
use function fwrite;
use function in_array;
use function is_numeric;
use function ltrim;
use function mb_strtolower;
use function preg_replace;
use function rewind;
use function str_replace;
use function stream_get_contents;
use function strtolower;
use function trim;

/**
 * CSV import/export for company-scoped Products & Services with validation and duplicate protection.
 */
final readonly class ProductCsvService
{
    public const array HEADERS = [
        'sku',
        'name',
        'category',
        'description',
        'price_cad',
        'purchase_cost_cad',
        'size',
        'colour',
        'track_inventory',
        'stock_quantity',
        'tax_1',
        'tax_2',
        'active',
    ];

    public function __construct(
        private ProductRepository $productRepository,
        private TaxRepository $taxRepository,
    ) {
    }

    /**
     * @param list<Product> $products
     */
    public function exportCsv(array $products): string
    {
        $handle = fopen('php://temp', 'r+b');
        // UTF-8 BOM so Microsoft Excel on macOS/Windows preserves French accents
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::HEADERS, ',', '"', '');

        foreach ($products as $product) {
            fputcsv($handle, [
                $product->getSku() ?? '',
                $product->getName(),
                $product->getCategory() ?? '',
                $product->getDescription() ?? '',
                $this->centsToDecimalString($product->getPrice()->toInt()),
                $product->getPurchaseCost() !== null ? $this->centsToDecimalString($product->getPurchaseCost()->toInt()) : '',
                $product->getSize() ?? '',
                $product->getColour() ?? '',
                $product->isTrackInventory() ? '1' : '0',
                $product->isTrackInventory() && $product->getStockQuantity() !== null ? (string) $product->getStockQuantity() : '',
                $product->getDefaultTax()?->getName() ?? '',
                $product->getSecondaryTax()?->getName() ?? '',
                $product->isActive() ? '1' : '0',
            ], ',', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @return array{imported: int, skipped_duplicates: int, errors: list<string>}
     */
    public function importCsv(string $csvContent): array
    {
        $clean = ltrim($csvContent, "\xEF\xBB\xBF");
        $handle = fopen('php://temp', 'r+b');
        fwrite($handle, $clean);
        rewind($handle);

        $rawHeaders = fgetcsv($handle, 0, ',', '"', '');
        if (! is_array($rawHeaders) || count($rawHeaders) === 0) {
            fclose($handle);

            return ['imported' => 0, 'skipped_duplicates' => 0, 'errors' => ['CSV file is empty or missing header row.']];
        }

        $headers = array_map(
            static fn (mixed $h): string => strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', (string) $h), '_')),
            $rawHeaders
        );

        if (! in_array('name', $headers, true)) {
            fclose($handle);

            return ['imported' => 0, 'skipped_duplicates' => 0, 'errors' => ['Missing required "name" column in CSV header.']];
        }

        // Index company tax rates by lowercase name for optional tax mapping
        $taxesByName = [];
        foreach ($this->taxRepository->findAll() as $tax) {
            if ($tax instanceof Tax) {
                $taxesByName[mb_strtolower(trim($tax->getName()))] = $tax;
            }
        }

        $imported = 0;
        $skippedDuplicates = 0;
        $errors = [];
        $seenSkus = [];
        $seenNameVariants = [];
        $rowNumber = 1;

        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $rowNumber++;
            if ($row === [null] || trim(implode('', array_map('strval', $row))) === '') {
                continue;
            }

            $assoc = [];
            foreach ($headers as $idx => $col) {
                $assoc[$col] = isset($row[$idx]) ? trim((string) $row[$idx]) : '';
            }

            $name = $assoc['name'] ?? '';
            if ($name === '') {
                $errors[] = "Row {$rowNumber}: missing product name.";
                continue;
            }

            $sku = ($assoc['sku'] ?? '') !== '' ? $assoc['sku'] : null;
            $size = ($assoc['size'] ?? '') !== '' ? $assoc['size'] : null;
            $colour = ($assoc['colour'] ?? ($assoc['color'] ?? '')) !== '' ? ($assoc['colour'] ?? $assoc['color']) : null;

            $skuKey = $sku !== null ? mb_strtolower($sku) : null;
            $variantKey = mb_strtolower($name) . '|' . mb_strtolower($size ?? '') . '|' . mb_strtolower($colour ?? '');

            if (
                ($skuKey !== null && isset($seenSkus[$skuKey]))
                || isset($seenNameVariants[$variantKey])
                || $this->productRepository->findDuplicate($sku, $name, $size, $colour) instanceof Product
            ) {
                $skippedDuplicates++;
                continue;
            }

            $priceRaw = $assoc['price_cad'] ?? ($assoc['price'] ?? '');
            $priceCents = $this->parseDollarsToCents($priceRaw);
            if ($priceCents === null || $priceCents < 0) {
                $errors[] = "Row {$rowNumber} ({$name}): invalid selling price \"{$priceRaw}\".";
                continue;
            }

            $costRaw = $assoc['purchase_cost_cad'] ?? ($assoc['purchase_cost'] ?? ($assoc['cost'] ?? ''));
            $costCents = null;
            if ($costRaw !== '') {
                $costCents = $this->parseDollarsToCents($costRaw);
                if ($costCents === null || $costCents < 0) {
                    $errors[] = "Row {$rowNumber} ({$name}): invalid purchase cost \"{$costRaw}\".";
                    continue;
                }
            }

            $trackRaw = strtolower($assoc['track_inventory'] ?? '');
            $trackInventory = in_array($trackRaw, ['1', 'true', 'yes', 'oui'], true);
            $stockRaw = $assoc['stock_quantity'] ?? '';
            $stockQty = null;
            if ($trackInventory && $stockRaw !== '') {
                if (! ctype_digit($stockRaw)) {
                    $errors[] = "Row {$rowNumber} ({$name}): invalid stock quantity \"{$stockRaw}\".";
                    continue;
                }
                $stockQty = (int) $stockRaw;
            }

            $activeRaw = strtolower($assoc['active'] ?? '1');
            $active = ! in_array($activeRaw, ['0', 'false', 'no', 'non'], true);

            $product = (new Product())
                ->setName($name)
                ->setSku($sku)
                ->setCategory(($assoc['category'] ?? '') !== '' ? $assoc['category'] : null)
                ->setDescription(($assoc['description'] ?? '') !== '' ? $assoc['description'] : null)
                ->setPrice($priceCents)
                ->setPurchaseCost($costCents)
                ->setSize($size)
                ->setColour($colour)
                ->setTrackInventory($trackInventory)
                ->setStockQuantity($stockQty)
                ->setActive($active);

            $tax1Name = mb_strtolower($assoc['tax_1'] ?? '');
            if ($tax1Name !== '' && isset($taxesByName[$tax1Name])) {
                $product->setDefaultTax($taxesByName[$tax1Name]);
            }
            $tax2Name = mb_strtolower($assoc['tax_2'] ?? '');
            if ($tax2Name !== '' && isset($taxesByName[$tax2Name])) {
                $product->setSecondaryTax($taxesByName[$tax2Name]);
            }

            $this->productRepository->save($product);
            if ($skuKey !== null) {
                $seenSkus[$skuKey] = true;
            }
            $seenNameVariants[$variantKey] = true;
            $imported++;
        }

        fclose($handle);

        return [
            'imported' => $imported,
            'skipped_duplicates' => $skippedDuplicates,
            'errors' => $errors,
        ];
    }

    private function parseDollarsToCents(string $raw): ?int
    {
        $normalized = trim(str_replace(['$', 'CAD', ' ', "\xC2\xA0"], '', $raw));
        // Support Québec comma decimal (e.g. "129,95") when there is no dot
        if (str_contains($normalized, ',') && ! str_contains($normalized, '.')) {
            $normalized = str_replace(',', '.', $normalized);
        } else {
            $normalized = str_replace(',', '', $normalized);
        }

        if ($normalized === '' || ! is_numeric($normalized)) {
            return null;
        }

        return BigDecimal::of($normalized)->multipliedBy(100)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    private function centsToDecimalString(int $cents): string
    {
        return (string) BigDecimal::ofUnscaledValue($cents, 2);
    }
}
