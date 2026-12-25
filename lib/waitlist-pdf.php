<?php

declare(strict_types=1);

function waitlist_pdf_escape(string $value): string
{
    if (function_exists('iconv')) {
        $converted = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
        if (is_string($converted)) {
            $value = $converted;
        }
    }
    $value = preg_replace('/[^\x09\x20-\x7E\x80-\xFF]/', '?', $value) ?? '';

    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);
}

function waitlist_pdf_document(array $rows, string $roleLabel, string $generatedAt): string
{
    $bodyLines = [];
    foreach ($rows as $row) {
        $timestamp = strtotime((string) ($row['created_at'] ?? ''));
        $date = $timestamp === false ? (string) ($row['created_at'] ?? '') : gmdate('Y-m-d H:i', $timestamp);
        $line = trim($date).'  |  '.ucfirst((string) ($row['role'] ?? '')).'  |  '.(string) ($row['email'] ?? '').'  |  '.(string) ($row['phone'] ?? '');
        foreach (explode("\n", wordwrap($line, 145, "\n", true)) as $wrapped) {
            $bodyLines[] = $wrapped;
        }
    }
    if ($bodyLines === []) {
        $bodyLines[] = 'No entries found.';
    }
    $pageLines = array_chunk($bodyLines, 36);
    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $pageIds = [];
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';

    foreach ($pageLines as $index => $page) {
        $pageId = 4 + ($index * 2);
        $contentId = $pageId + 1;
        $pageIds[] = $pageId.' 0 R';
        $content = "BT\n/F1 15 Tf\n38 555 Td\n(ClikEssence waitlist) Tj\n/F1 8 Tf\n0 -22 Td\n(".waitlist_pdf_escape('Group: '.$roleLabel.'  |  Exported: '.$generatedAt.' UTC  |  Entries: '.count($rows)).") Tj\n0 -18 Td\n(Joined UTC  |  Type  |  Email  |  Phone) Tj\n0 -12 Td\n";
        foreach ($page as $line) {
            $content .= '('.waitlist_pdf_escape((string) $line).") Tj\n0 -12 Td\n";
        }
        $content .= "ET\n";
        $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$contentId.' 0 R >>';
        $objects[$contentId] = '<< /Length '.strlen($content).">>\nstream\n".$content."endstream";
    }

    $objects[2] = '<< /Type /Pages /Count '.count($pageIds).' /Kids ['.implode(' ', $pageIds).'] >>';
    ksort($objects);
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0];
    foreach ($objects as $id => $object) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id." 0 obj\n".$object."\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $lastId = max(array_keys($objects));
    $pdf .= "xref\n0 ".($lastId + 1)."\n0000000000 65535 f \n";
    for ($id = 1; $id <= $lastId; $id++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
    }
    $pdf .= 'trailer << /Size '.($lastId + 1)." /Root 1 0 R >>\nstartxref\n".$xrefOffset."\n%%EOF";

    return $pdf;
}
