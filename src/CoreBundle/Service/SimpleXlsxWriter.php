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

use RuntimeException;
use ZipArchive;
use function array_values;
use function count;
use function file_get_contents;
use function htmlspecialchars;
use function is_float;
use function is_int;
use function preg_replace;
use function str_starts_with;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use const ENT_QUOTES;
use const ENT_XML1;

/**
 * Dependency-free OOXML (.xlsx) workbook generator using PHP's built-in ZipArchive.
 */
final class SimpleXlsxWriter
{
    /**
     * @param array<string, list<list<scalar|null>>> $sheets Map of sheet title => rows (row 0 is styled bold as header)
     */
    public function generate(array $sheets): string
    {
        if ($sheets === []) {
            $sheets = ['Report' => []];
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'solidinvoice_xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('Unable to create temporary file for XLSX export.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('Unable to open ZIP archive for XLSX export.');
        }

        $sheetNames = [];
        $sheetIndex = 1;
        $sheetOverrides = '';
        $workbookSheets = '';
        $workbookRels = '';

        foreach ($sheets as $rawName => $rows) {
            $safeName = $this->sanitizeSheetName((string) $rawName, $sheetNames);
            $sheetNames[] = $safeName;

            $sheetPath = sprintf('xl/worksheets/sheet%d.xml', $sheetIndex);
            $zip->addFromString($sheetPath, $this->buildSheetXml($rows));

            $sheetOverrides .= sprintf(
                '<Override PartName="/%s" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>',
                $sheetPath,
            );
            $workbookSheets .= sprintf(
                '<sheet name="%s" sheetId="%d" r:id="rId%d"/>',
                $this->escapeXml($safeName),
                $sheetIndex,
                $sheetIndex,
            );
            $workbookRels .= sprintf(
                '<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet%d.xml"/>',
                $sheetIndex,
                $sheetIndex,
            );

            $sheetIndex++;
        }

        $styleRelId = $sheetIndex;
        $workbookRels .= sprintf(
            '<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>',
            $styleRelId,
        );

        $zip->addFromString(
            '[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $sheetOverrides
            . '</Types>',
        );

        $zip->addFromString(
            '_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        );

        $zip->addFromString(
            'xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $workbookSheets . '</sheets>'
            . '</workbook>',
        );

        $zip->addFromString(
            'xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $workbookRels
            . '</Relationships>',
        );

        $zip->addFromString(
            'xl/styles.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '</cellXfs>'
            . '</styleSheet>',
        );

        $zip->close();

        $content = file_get_contents($tmpFile);
        @unlink($tmpFile);

        if ($content === false) {
            throw new RuntimeException('Unable to read generated XLSX file.');
        }

        return $content;
    }

    /**
     * @param list<list<scalar|null>> $rows
     */
    private function buildSheetXml(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>';

        foreach (array_values($rows) as $rowIndex => $row) {
            $excelRow = $rowIndex + 1;
            $styleAttr = $rowIndex === 0 ? ' s="1"' : '';
            $xml .= sprintf('<row r="%d">', $excelRow);

            foreach (array_values($row) as $colIndex => $value) {
                $cellRef = $this->columnLetters($colIndex) . $excelRow;
                if ($value === null || $value === '') {
                    continue;
                }

                if (is_int($value) || is_float($value)) {
                    $xml .= sprintf('<c r="%s"%s t="n"><v>%s</v></c>', $cellRef, $styleAttr, (string) $value);
                } else {
                    $safeText = $this->neutralizeFormula((string) $value);
                    $xml .= sprintf(
                        '<c r="%s"%s t="inlineStr"><is><t xml:space="preserve">%s</t></is></c>',
                        $cellRef,
                        $styleAttr,
                        $this->escapeXml($safeText),
                    );
                }
            }

            $xml .= '</row>';
        }

        $xml .= '</sheetData></worksheet>';

        return $xml;
    }

    private function columnLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letters = chr(65 + $mod) . $letters;
            $num = intdiv($num - 1, 26);
        }

        return $letters;
    }

    /**
     * @param list<string> $existing
     */
    private function sanitizeSheetName(string $name, array $existing): string
    {
        $clean = preg_replace('/[:\\\\\/?*\[\]]+/', ' ', trim($name)) ?: 'Sheet';
        $clean = substr($clean, 0, 31);
        $base = $clean;
        $counter = 2;
        while (in_array($clean, $existing, true)) {
            $suffix = ' ' . $counter++;
            $clean = substr($base, 0, 31 - strlen($suffix)) . $suffix;
        }

        return $clean;
    }

    private function neutralizeFormula(string $value): string
    {
        if (
            $value !== ''
            && (
                str_starts_with($value, '=')
                || str_starts_with($value, '+')
                || str_starts_with($value, '-')
                || str_starts_with($value, '@')
            )
        ) {
            return "'" . $value;
        }

        return $value;
    }

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
