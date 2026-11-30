<?php

namespace App\Services\Ingestion;

use App\Services\Security\PromptInjectionGuard;
use Illuminate\Http\UploadedFile;
use Smalot\PdfParser\Parser as PdfParser;

class FileExtractorService
{
    public function __construct(
        private readonly PromptInjectionGuard $injectionGuard,
    ) {}

    /**
     * Extract text, structured price items, and security flags from a document/price-list upload.
     *
     * @return array{
     *     fetch_status: string,
     *     status_message: string,
     *     raw_excerpt: string,
     *     price_items: array<int, array{category: string, name: string, price: string, description: string}>,
     *     security_flags: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>
     * }
     */
    public function extractDocument(UploadedFile $file, string $sourceLabel): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: '');
        $path = $file->getRealPath();

        if (! is_string($path) || ! is_file($path)) {
            return [
                'fetch_status' => 'failed',
                'status_message' => 'Uploaded file could not be read from disk.',
                'raw_excerpt' => '',
                'price_items' => [],
                'security_flags' => [],
                'metadata' => [],
            ];
        }

        if ($ext === 'pdf') {
            return $this->extractPdf($path, $sourceLabel);
        }

        if (in_array($ext, ['csv', 'tsv'], true)) {
            return $this->extractDelimitedPriceList($path, $ext === 'tsv' ? "\t" : ',', $sourceLabel);
        }

        if ($ext === 'xlsx') {
            return $this->extractXlsxPriceList($path, $sourceLabel);
        }

        if ($ext === 'json') {
            return $this->extractJsonFile($path, $sourceLabel);
        }

        if (in_array($ext, ['txt', 'md', 'markdown', 'text'], true)) {
            return $this->extractPlainTextFile($path, $sourceLabel);
        }

        return [
            'fetch_status' => 'failed',
            'status_message' => "Unsupported document format (.{$ext}).",
            'raw_excerpt' => '',
            'price_items' => [],
            'security_flags' => [],
            'metadata' => ['extension' => $ext],
        ];
    }

    /**
     * @return array{
     *     fetch_status: string,
     *     status_message: string,
     *     raw_excerpt: string,
     *     price_items: array<int, array{category: string, name: string, price: string, description: string}>,
     *     security_flags: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>
     * }
     */
    public function extractPdf(string $filePath, string $sourceLabel): array
    {
        try {
            $parser = new PdfParser;
            $pdf = $parser->parseFile($filePath);
            $pages = $pdf->getPages();
            $pageTexts = [];

            foreach ($pages as $idx => $page) {
                $text = trim($page->getText());
                if ($text !== '') {
                    $pageTexts[] = '--- Page '.($idx + 1)." ---\n{$text}";
                }
            }

            $combined = implode("\n\n", $pageTexts);
            if ($combined === '') {
                $combined = trim($pdf->getText());
            }

            $details = $pdf->getDetails();
            $sanitized = $this->injectionGuard->sanitizeText($combined, $sourceLabel);

            if (mb_strlen($sanitized['sanitized']) < 25) {
                return [
                    'fetch_status' => 'partial_url_only',
                    'status_message' => 'PDF contains minimal selectable text (it may be a scanned image PDF). Upload clear photos/CSV or paste key text if needed.',
                    'raw_excerpt' => $sanitized['sanitized'],
                    'price_items' => [],
                    'security_flags' => $sanitized['flags'],
                    'metadata' => [
                        'pages' => count($pages),
                        'needs_vision_ocr' => true,
                        'pdf_details' => $this->filterScalarMetadata($details),
                    ],
                ];
            }

            $priceItems = $this->extractPriceItemsFromText($sanitized['sanitized']);

            return [
                'fetch_status' => 'extracted',
                'status_message' => 'Extracted '.count($pages).' page(s) and '.count($priceItems).' price/service item(s) from PDF.',
                'raw_excerpt' => mb_substr($sanitized['sanitized'], 0, 24000),
                'price_items' => $priceItems,
                'security_flags' => $sanitized['flags'],
                'metadata' => [
                    'pages' => count($pages),
                    'pdf_details' => $this->filterScalarMetadata($details),
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'fetch_status' => 'failed',
                'status_message' => 'Could not parse PDF: '.$e->getMessage(),
                'raw_excerpt' => '',
                'price_items' => [],
                'security_flags' => [],
                'metadata' => [],
            ];
        }
    }

    /**
     * @return array{
     *     fetch_status: string,
     *     status_message: string,
     *     raw_excerpt: string,
     *     price_items: array<int, array{category: string, name: string, price: string, description: string}>,
     *     security_flags: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>
     * }
     */
    public function extractDelimitedPriceList(string $filePath, string $delimiter, string $sourceLabel): array
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            return [
                'fetch_status' => 'failed',
                'status_message' => 'Could not open spreadsheet file.',
                'raw_excerpt' => '',
                'price_items' => [],
                'security_flags' => [],
                'metadata' => [],
            ];
        }

        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            if ($row === [null] || $row === []) {
                continue;
            }
            $rows[] = array_map(fn ($cell) => trim((string) $cell), $row);
        }
        fclose($handle);

        return $this->parseTabularRows($rows, $sourceLabel);
    }

    /**
     * Pure-PHP XLSX parser via ZipArchive + SimpleXML.
     *
     * @return array{
     *     fetch_status: string,
     *     status_message: string,
     *     raw_excerpt: string,
     *     price_items: array<int, array{category: string, name: string, price: string, description: string}>,
     *     security_flags: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>
     * }
     */
    public function extractXlsxPriceList(string $filePath, string $sourceLabel): array
    {
        $zip = new \ZipArchive;
        if ($zip->open($filePath) !== true) {
            return [
                'fetch_status' => 'failed',
                'status_message' => 'Could not open .xlsx workbook.',
                'raw_excerpt' => '',
                'price_items' => [],
                'security_flags' => [],
                'metadata' => [],
            ];
        }

        $sharedStrings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($sharedXml)) {
            $xml = @simplexml_load_string($sharedXml);
            if ($xml !== false) {
                foreach ($xml->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } elseif (isset($si->r)) {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string) ($run->t ?? '');
                        }
                        $sharedStrings[] = $text;
                    } else {
                        $sharedStrings[] = '';
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        if (! is_string($sheetXml)) {
            return [
                'fetch_status' => 'failed',
                'status_message' => 'No worksheet found inside .xlsx workbook.',
                'raw_excerpt' => '',
                'price_items' => [],
                'security_flags' => [],
                'metadata' => [],
            ];
        }

        $sheet = @simplexml_load_string($sheetXml);
        if ($sheet === false || ! isset($sheet->sheetData->row)) {
            return [
                'fetch_status' => 'failed',
                'status_message' => 'Worksheet XML could not be parsed.',
                'raw_excerpt' => '',
                'price_items' => [],
                'security_flags' => [],
                'metadata' => [],
            ];
        }

        $rows = [];
        foreach ($sheet->sheetData->row as $row) {
            $rowCells = [];
            foreach ($row->c as $cell) {
                $ref = (string) ($cell['r'] ?? '');
                $colIdx = $this->columnLettersToIndex(preg_replace('/\d+/', '', $ref) ?: '');
                $type = (string) ($cell['t'] ?? '');
                $value = isset($cell->v) ? (string) $cell->v : '';

                if ($type === 's' && is_numeric($value)) {
                    $value = $sharedStrings[(int) $value] ?? '';
                } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                    $value = (string) $cell->is->t;
                }

                $rowCells[$colIdx] = trim($value);
            }

            if ($rowCells !== []) {
                $maxCol = max(array_keys($rowCells));
                $filled = [];
                for ($i = 0; $i <= $maxCol; $i++) {
                    $filled[] = $rowCells[$i] ?? '';
                }
                if (implode('', $filled) !== '') {
                    $rows[] = $filled;
                }
            }
        }

        return $this->parseTabularRows($rows, $sourceLabel);
    }

    /**
     * @return array{
     *     fetch_status: string,
     *     status_message: string,
     *     raw_excerpt: string,
     *     price_items: array<int, array{category: string, name: string, price: string, description: string}>,
     *     security_flags: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>
     * }
     */
    public function extractJsonFile(string $filePath, string $sourceLabel): array
    {
        $raw = (string) file_get_contents($filePath);
        $sanitized = $this->injectionGuard->sanitizeText($raw, $sourceLabel);
        $decoded = json_decode($sanitized['sanitized'], true);
        $priceItems = [];

        if (is_array($decoded)) {
            $list = array_is_list($decoded) ? $decoded : ($decoded['items'] ?? $decoded['services'] ?? $decoded['menu'] ?? []);
            if (is_array($list)) {
                foreach ($list as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $name = trim((string) ($entry['name'] ?? $entry['service'] ?? $entry['title'] ?? $entry['item'] ?? ''));
                    $price = trim((string) ($entry['price'] ?? $entry['cost'] ?? $entry['rate'] ?? ''));
                    if ($name !== '') {
                        $priceItems[] = [
                            'category' => trim((string) ($entry['category'] ?? 'General')) ?: 'General',
                            'name' => $name,
                            'price' => $price,
                            'description' => trim((string) ($entry['description'] ?? $entry['details'] ?? '')),
                        ];
                    }
                }
            }
        }

        return [
            'fetch_status' => 'extracted',
            'status_message' => 'Parsed JSON source with '.count($priceItems).' item(s).',
            'raw_excerpt' => mb_substr($sanitized['sanitized'], 0, 20000),
            'price_items' => $priceItems,
            'security_flags' => $sanitized['flags'],
            'metadata' => ['format' => 'json'],
        ];
    }

    /**
     * @return array{
     *     fetch_status: string,
     *     status_message: string,
     *     raw_excerpt: string,
     *     price_items: array<int, array{category: string, name: string, price: string, description: string}>,
     *     security_flags: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>
     * }
     */
    public function extractPlainTextFile(string $filePath, string $sourceLabel): array
    {
        $raw = (string) file_get_contents($filePath);
        $sanitized = $this->injectionGuard->sanitizeText($raw, $sourceLabel);
        $priceItems = $this->extractPriceItemsFromText($sanitized['sanitized']);

        return [
            'fetch_status' => 'extracted',
            'status_message' => 'Extracted text document with '.count($priceItems).' price/service item(s).',
            'raw_excerpt' => mb_substr($sanitized['sanitized'], 0, 24000),
            'price_items' => $priceItems,
            'security_flags' => $sanitized['flags'],
            'metadata' => ['format' => 'text'],
        ];
    }

    /**
     * Deterministically parse price/service lines from plain text / PDFs / Markdown.
     *
     * @return array<int, array{category: string, name: string, price: string, description: string}>
     */
    public function extractPriceItemsFromText(string $text): array
    {
        $items = [];
        $currentCategory = 'General';
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            // Markdown heading or ALL-CAPS short category header
            if (preg_match('/^#{1,3}\s+([A-Za-z0-9 &\-\/]{3,45})$/', $trimmed, $m)) {
                $currentCategory = trim($m[1]);

                continue;
            }
            if (preg_match('/^[A-Z][A-Z0-9 &\-\/]{2,36}$/', $trimmed) && ! preg_match('/[$€£₹]/', $trimmed)) {
                $currentCategory = ucwords(strtolower($trimmed));

                continue;
            }

            // Markdown table: | Item | Price | Description |
            if (preg_match('/^\|(.+)\|$/', $trimmed, $m)) {
                $cols = array_map('trim', explode('|', $m[1]));
                if (count($cols) >= 2 && ! preg_match('/^[-:]+$/', $cols[0]) && stripos($cols[0], 'item') === false && stripos($cols[0], 'service') === false) {
                    $priceCol = '';
                    $descCol = '';
                    foreach (array_slice($cols, 1) as $col) {
                        if ($priceCol === '' && $this->looksLikePrice($col)) {
                            $priceCol = $col;
                        } else {
                            $descCol = trim($descCol.' '.$col);
                        }
                    }
                    if ($cols[0] !== '' && $priceCol !== '') {
                        $items[] = [
                            'category' => $currentCategory,
                            'name' => $cols[0],
                            'price' => $priceCol,
                            'description' => $descCol,
                        ];

                        continue;
                    }
                }
            }

            // Pattern: "Item Name .... $12.50" or "Item Name - $12" or "Item Name: $45 (includes X)"
            if (preg_match('/^(.{2,80}?)\s*(?:\.{2,}|—|–|-|:|\|)\s*((?:[$€£₹]\s*\d+(?:[.,]\d{1,2})?(?:\s*[-–]\s*[$€£₹]?\s*\d+(?:[.,]\d{1,2})?)?|\d+(?:[.,]\d{1,2})?\s*(?:USD|EUR|GBP|INR|CAD|AUD))(?:\s*\/\s*[A-Za-z]+)?)(?:\s*[-–(]\s*(.+?)\)?)?$/u', $trimmed, $m)) {
                $name = trim($m[1], " \t\n\r\0\x0B•*-");
                $price = trim($m[2]);
                $desc = trim($m[3] ?? '');

                if ($name !== '' && mb_strlen($name) <= 80 && ! preg_match('/^(?:total|subtotal|tax|page\s+\d)/i', $name)) {
                    $items[] = [
                        'category' => $currentCategory,
                        'name' => $name,
                        'price' => $price,
                        'description' => $desc,
                    ];

                    continue;
                }
            }

            // Pattern: "Item Name   $12.50" (whitespace separated price at end of line)
            if (preg_match('/^([A-Za-z0-9][A-Za-z0-9 \/\-&\'(),]{2,65}?)\s{2,}([$€£₹]\s*\d+(?:[.,]\d{1,2})?(?:\s*\/\s*[A-Za-z]+)?)$/u', $trimmed, $m)) {
                $name = trim($m[1], " \t•*-");
                if ($name !== '' && ! preg_match('/^(?:total|subtotal|tax)/i', $name)) {
                    $items[] = [
                        'category' => $currentCategory,
                        'name' => $name,
                        'price' => trim($m[2]),
                        'description' => '',
                    ];
                }
            }
        }

        return $this->deduplicatePriceItems($items);
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     * @return array{
     *     fetch_status: string,
     *     status_message: string,
     *     raw_excerpt: string,
     *     price_items: array<int, array{category: string, name: string, price: string, description: string}>,
     *     security_flags: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>
     * }
     */
    private function parseTabularRows(array $rows, string $sourceLabel): array
    {
        if ($rows === []) {
            return [
                'fetch_status' => 'failed',
                'status_message' => 'Spreadsheet is empty.',
                'raw_excerpt' => '',
                'price_items' => [],
                'security_flags' => [],
                'metadata' => ['rows' => 0],
            ];
        }

        $allTextLines = [];
        foreach ($rows as $row) {
            $allTextLines[] = implode(' | ', $row);
        }
        $sanitizedBlock = $this->injectionGuard->sanitizeText(implode("\n", $allTextLines), $sourceLabel);

        // Identify header row if present
        $headers = array_map(fn ($h) => strtolower(trim($h)), $rows[0]);
        $hasHeader = false;
        $nameCol = 0;
        $priceCol = 1;
        $catCol = null;
        $descCol = null;

        foreach ($headers as $idx => $h) {
            if (preg_match('/^(item|name|service|product|dish|title|treatment|package)/', $h)) {
                $nameCol = $idx;
                $hasHeader = true;
            } elseif (preg_match('/^(price|cost|rate|fee|amount|usd|eur|inr)/', $h)) {
                $priceCol = $idx;
                $hasHeader = true;
            } elseif (preg_match('/^(category|section|group|type|department)/', $h)) {
                $catCol = $idx;
                $hasHeader = true;
            } elseif (preg_match('/^(desc|description|details|notes|summary|duration)/', $h)) {
                $descCol = $idx;
                $hasHeader = true;
            }
        }

        $dataRows = $hasHeader ? array_slice($rows, 1) : $rows;
        $priceItems = [];

        foreach ($dataRows as $row) {
            $rawName = trim((string) ($row[$nameCol] ?? ''));
            $rawPrice = trim((string) ($row[$priceCol] ?? ''));
            $rawCat = $catCol !== null ? trim((string) ($row[$catCol] ?? '')) : '';
            $rawDesc = $descCol !== null ? trim((string) ($row[$descCol] ?? '')) : '';

            $nameCheck = $this->injectionGuard->sanitizeText($rawName, $sourceLabel);
            $priceCheck = $this->injectionGuard->sanitizeText($rawPrice, $sourceLabel);
            $descCheck = $this->injectionGuard->sanitizeText($rawDesc, $sourceLabel);
            $catCheck = $rawCat !== ''
                ? $this->injectionGuard->sanitizeText($rawCat, $sourceLabel)
                : ['sanitized' => 'General', 'flags' => [], 'had_threats' => false];

            // Quarantine the entire row if any cell contained a prompt/formula injection threat
            if ($nameCheck['had_threats'] || $priceCheck['had_threats'] || $descCheck['had_threats'] || $catCheck['had_threats']) {
                continue;
            }

            $name = $nameCheck['sanitized'];
            $price = $priceCheck['sanitized'];
            $desc = $descCheck['sanitized'];
            $cat = $catCheck['sanitized'];

            if ($name === '' || ($price === '' && count($row) === 1)) {
                continue;
            }

            if ($price !== '' && is_numeric($price)) {
                $price = '$'.number_format((float) $price, 2);
            }

            $priceItems[] = [
                'category' => $cat !== '' ? $cat : 'General',
                'name' => $name,
                'price' => $price,
                'description' => $desc,
            ];
        }

        return [
            'fetch_status' => 'extracted',
            'status_message' => 'Parsed '.count($priceItems).' item(s) from price list.',
            'raw_excerpt' => mb_substr($sanitizedBlock['sanitized'], 0, 20000),
            'price_items' => $this->deduplicatePriceItems($priceItems),
            'security_flags' => $sanitizedBlock['flags'],
            'metadata' => ['rows' => count($rows)],
        ];
    }

    private function looksLikePrice(string $value): bool
    {
        return preg_match('/(?:[$€£₹]\s*\d+|\d+(?:\.\d{1,2})?\s*(?:USD|EUR|GBP|INR|free))/i', $value) === 1;
    }

    /**
     * @param  array<int, array{category: string, name: string, price: string, description: string}>  $items
     * @return array<int, array{category: string, name: string, price: string, description: string}>
     */
    private function deduplicatePriceItems(array $items): array
    {
        $seen = [];
        $unique = [];
        foreach ($items as $item) {
            $key = strtolower(trim($item['name'])).'|'.strtolower(trim($item['price']));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $item;
        }

        return $unique;
    }

    private function columnLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $index = 0;
        $length = strlen($letters);
        for ($i = 0; $i < $length; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return max(0, $index - 1);
    }

    /**
     * @param  array<mixed>  $details
     * @return array<string, string>
     */
    private function filterScalarMetadata(array $details): array
    {
        $clean = [];
        foreach ($details as $k => $v) {
            if (is_string($v) && trim($v) !== '') {
                $clean[(string) $k] = mb_substr(trim($v), 0, 200);
            }
        }

        return $clean;
    }
}
