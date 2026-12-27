<?php

namespace Ace;

/**
 * Export — Safe CSV generation and reading with spreadsheet formula-injection protection.
 */
class Export
{
    /**
     * Convert rows to a safe CSV string (prefixes leading =, +, -, @ with a single quote).
     *
     * @param array<int, array<int|string, mixed>> $rows
     * @param string[]|null $headers
     */
    public static function toCsv(array $rows, ?array $headers = null, string $delimiter = ',', bool $protectFormulas = true): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }

        if ($headers !== null && !empty($headers)) {
            $safeHeaders = $protectFormulas ? array_map([self::class, 'escapeCell'], $headers) : $headers;
            fputcsv($stream, $safeHeaders, $delimiter, '"', '\\');
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $values = array_values($row);
            if ($protectFormulas) {
                $values = array_map([self::class, 'escapeCell'], $values);
            }
            fputcsv($stream, $values, $delimiter, '"', '\\');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    /**
     * Write rows directly to a CSV file path.
     *
     * @param array<int, array<int|string, mixed>> $rows
     * @param string[]|null $headers
     */
    public static function toCsvFile(string $path, array $rows, ?array $headers = null, string $delimiter = ','): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return file_put_contents($path, self::toCsv($rows, $headers, $delimiter)) !== false;
    }

    /**
     * Generate a zero-dependency Excel (.xlsx) binary string using ZipArchive + OpenXML.
     * Requires the PHP `zip` extension.
     *
     * @param array<int, array<int|string, mixed>> $rows
     * @param string[]|null $headers
     */
    public static function toXlsx(
        array $rows,
        ?array $headers = null,
        string $sheetName = 'Sheet1',
        bool $protectFormulas = true
    ): string {
        $tmp = tempnam(sys_get_temp_dir(), 'ace_xlsx_');
        if ($tmp === false) {
            throw new \RuntimeException('Failed to create temporary file for XLSX export.');
        }

        try {
            if (!self::toXlsxFile($tmp, $rows, $headers, $sheetName, $protectFormulas)) {
                throw new \RuntimeException('Failed to build XLSX archive.');
            }
            $binary = file_get_contents($tmp);
            return $binary === false ? '' : $binary;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Write rows directly to an Excel (.xlsx) file path using ZipArchive + OpenXML.
     *
     * @param array<int, array<int|string, mixed>> $rows
     * @param string[]|null $headers
     */
    public static function toXlsxFile(
        string $path,
        array $rows,
        ?array $headers = null,
        string $sheetName = 'Sheet1',
        bool $protectFormulas = true
    ): bool {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('PHP zip extension (ZipArchive) is required for XLSX export.');
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $safeSheet = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/', '', trim($sheetName)) ?: 'Sheet1';
        $safeSheet = substr($safeSheet, 0, 31);
        $xmlSheet = self::escapeXml($safeSheet);

        $allRows = [];
        if ($headers !== null && !empty($headers)) {
            $allRows[] = ['data' => array_values($headers), 'header' => true];
        }
        foreach ($rows as $row) {
            if (is_array($row)) {
                $allRows[] = ['data' => array_values($row), 'header' => false];
            }
        }

        $sheetData = '';
        foreach ($allRows as $rIdx => $entry) {
            $rowNum = $rIdx + 1;
            $sheetData .= "<row r=\"{$rowNum}\">";
            foreach ($entry['data'] as $cIdx => $value) {
                $cellRef = self::columnLetter($cIdx) . $rowNum;
                $styleAttr = $entry['header'] ? ' s="1"' : '';
                if (!$entry['header'] && (is_int($value) || is_float($value))) {
                    $sheetData .= "<c r=\"{$cellRef}\"{$styleAttr}><v>{$value}</v></c>";
                } else {
                    $text = $protectFormulas ? self::escapeCell($value) : (is_scalar($value) ? (string) $value : (string) json_encode($value));
                    $sheetData .= "<c r=\"{$cellRef}\" t=\"inlineStr\"{$styleAttr}><is><t xml:space=\"preserve\">"
                        . self::escapeXml($text)
                        . '</t></is></c>';
                }
            }
            $sheetData .= '</row>';
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return false;
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . "<sheets><sheet name=\"{$xmlSheet}\" sheetId=\"1\" r:id=\"rId1\"/></sheets>"
            . '</workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');

        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
            . '<borders count="1"><border/></borders>'
            . '<cellXfs count="2"><xf fontId="0" fillId="0" borderId="0"/><xf fontId="1" fillId="0" borderId="0" applyFont="1"/></cellXfs>'
            . '</styleSheet>');

        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $sheetData . '</sheetData>'
            . '</worksheet>');

        return $zip->close();
    }

    private static function columnLetter(int $index): string
    {
        $letter = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $n = intdiv($n - 1, 26);
        }
        return $letter;
    }

    private static function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Parse a CSV string into an array of associative rows (when $hasHeader is true) or indexed rows.
     *
     * @return array<int, array<int|string, string|null>>
     */
    public static function fromCsv(string $csv, bool $hasHeader = true, string $delimiter = ','): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return [];
        }
        fwrite($stream, $csv);
        rewind($stream);

        $rows = [];
        $headers = null;
        while (($line = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
            if ($line === [null]) {
                continue;
            }
            if ($hasHeader && $headers === null) {
                $headers = array_map(static fn($h): string => (string) $h, $line);
                continue;
            }
            if ($hasHeader && $headers !== null) {
                $assoc = [];
                foreach ($headers as $idx => $key) {
                    $assoc[$key] = $line[$idx] ?? null;
                }
                $rows[] = $assoc;
            } else {
                $rows[] = $line;
            }
        }
        fclose($stream);
        return $rows;
    }

    /**
     * Neutralize spreadsheet formula injection (Excel/Sheets CVE pattern).
     */
    public static function escapeCell(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $str = is_scalar($value) ? (string) $value : json_encode($value);
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }
        return $str;
    }
}
