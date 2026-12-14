<?php

function export_xlsx_column_name(int $column): string
{
    $name = '';
    while ($column > 0) {
        $column--;
        $name = chr(65 + ($column % 26)) . $name;
        $column = intdiv($column, 26);
    }
    return $name;
}

function export_xlsx_download(string $filename, string $sheetName, array $rows): void
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('امکان ساخت فایل اکسل روی این سرور فعال نیست.');
    }

    $temporaryPath = tempnam(sys_get_temp_dir(), 'ze-xlsx-');
    if ($temporaryPath === false) {
        throw new RuntimeException('ساخت فایل موقت اکسل ناموفق بود.');
    }

    $zip = new ZipArchive();
    if ($zip->open($temporaryPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($temporaryPath);
        throw new RuntimeException('ساخت فایل اکسل ناموفق بود.');
    }

    $xml = static fn(string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $sheetName = substr($sheetName, 0, 31);
    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>';

    foreach ($rows as $rowIndex => $row) {
        $rowNumber = $rowIndex + 1;
        $sheetXml .= '<row r="' . $rowNumber . '">';
        foreach (array_values($row) as $columnIndex => $value) {
            $cell = export_xlsx_column_name($columnIndex + 1) . $rowNumber;
            $cellValue = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)($value ?? ''));
            $text = $xml($cellValue === null ? '' : $cellValue);
            $sheetXml .= '<c r="' . $cell . '" t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
        }
        $sheetXml .= '</row>';
    }
    $sheetXml .= '</sheetData></worksheet>';

    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . $xml($sheetName) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '</Relationships>',
        'xl/worksheets/sheet1.xml' => $sheetXml,
    ];

    foreach ($files as $path => $contents) {
        if (!$zip->addFromString($path, $contents)) {
            $zip->close();
            @unlink($temporaryPath);
            throw new RuntimeException('ساخت فایل اکسل کامل نشد.');
        }
    }
    if (!$zip->close()) {
        @unlink($temporaryPath);
        throw new RuntimeException('ذخیره‌سازی فایل اکسل ناموفق بود.');
    }

    $size = filesize($temporaryPath);
    if ($size === false) {
        @unlink($temporaryPath);
        throw new RuntimeException('خواندن فایل اکسل ساخته‌شده ناموفق بود.');
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . $size);
    header('X-Content-Type-Options: nosniff');
    readfile($temporaryPath);
    @unlink($temporaryPath);
    exit;
}
