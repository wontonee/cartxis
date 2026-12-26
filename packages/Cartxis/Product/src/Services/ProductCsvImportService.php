<?php

namespace Cartxis\Product\Services;

use Cartxis\Core\Models\TaxClass;
use Cartxis\Product\Models\Brand;
use Cartxis\Product\Models\Category;
use Cartxis\Product\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mews\Purifier\Facades\Purifier;
use Throwable;

class ProductCsvImportService
{
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;

    public const MAX_DATA_ROWS = 2000;

    public const MAX_IMAGES_PER_PRODUCT = 10;

    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public const IMAGE_HTTP_TIMEOUT_SECONDS = 10;

    public const PREVIEW_ROW_LIMIT = 20;

    /**
     * Canonical CSV column headers (lowercase).
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'name',
        'price',
        'sku',
        'slug',
        'short_description',
        'description',
        'cost',
        'special_price',
        'special_price_from',
        'special_price_to',
        'status',
        'visibility',
        'featured',
        'new',
        'quantity',
        'stock_status',
        'manage_stock',
        'type',
        'weight',
        'brand',
        'categories',
        'tax_class',
        'meta_title',
        'meta_description',
        'meta_keywords',
        'image_urls',
    ];

    /**
     * Product attribute columns that map 1:1 onto the products table.
     *
     * @var list<string>
     */
    private const PRODUCT_FIELD_COLUMNS = [
        'name',
        'price',
        'sku',
        'slug',
        'short_description',
        'description',
        'cost',
        'special_price',
        'special_price_from',
        'special_price_to',
        'status',
        'visibility',
        'featured',
        'new',
        'quantity',
        'stock_status',
        'manage_stock',
        'type',
        'weight',
        'meta_title',
        'meta_description',
        'meta_keywords',
    ];

    /**
     * Allowed product types for CSV import (v1 rejects configurable).
     *
     * @var list<string>
     */
    private const ALLOWED_TYPES = ['simple', 'virtual', 'downloadable', 'quote'];

    /**
     * @var list<string>
     */
    private const ALLOWED_STATUSES = ['enabled', 'disabled'];

    /**
     * @var list<string>
     */
    private const ALLOWED_VISIBILITIES = ['catalog', 'search', 'both', 'none'];

    /**
     * @var list<string>
     */
    private const ALLOWED_STOCK_STATUSES = ['in_stock', 'out_of_stock', 'on_backorder'];

    /**
     * Sample CSV content for the template download.
     */
    public function sampleCsv(): string
    {
        $headers = self::COLUMNS;
        $example = [
            'Example Product',
            '19.99',
            'SKU-001',
            'example-product',
            'Short blurb',
            'Full product description',
            '10.00',
            '',
            '',
            '',
            'enabled',
            'both',
            '0',
            '0',
            '10',
            'in_stock',
            '1',
            'simple',
            '0.5',
            'Acme',
            'Electronics,Gadgets',
            '',
            'Example Product',
            'Meta description',
            'example,product',
            '',
        ];

        $lines = [
            $this->escapeCsvRow($headers),
            $this->escapeCsvRow($example),
        ];

        return implode("\n", $lines)."\n";
    }

    /**
     * Validate and preview a CSV without persisting products.
     *
     * @return array{
     *     valid: bool,
     *     headers: list<string>,
     *     total_rows: int,
     *     valid_rows: int,
     *     invalid_rows: int,
     *     preview_rows: list<array<string, mixed>>,
     *     errors: list<array{row: int, sku: ?string, message: string}>,
     *     warnings: list<array{row: int, sku: ?string, message: string}>
     * }
     */
    public function preview(string|UploadedFile $file): array
    {
        $parsed = $this->parseFile($file);

        if (! empty($parsed['file_error'])) {
            return [
                'valid' => false,
                'headers' => [],
                'total_rows' => 0,
                'valid_rows' => 0,
                'invalid_rows' => 0,
                'preview_rows' => [],
                'errors' => [[
                    'row' => 0,
                    'sku' => null,
                    'message' => $parsed['file_error'],
                ]],
                'warnings' => [],
            ];
        }

        $result = $this->validateRows($parsed['headers'], $parsed['rows']);

        return [
            'valid' => $result['invalid_rows'] === 0 && $result['total_rows'] > 0,
            'headers' => $parsed['headers'],
            'total_rows' => $result['total_rows'],
            'valid_rows' => $result['valid_rows'],
            'invalid_rows' => $result['invalid_rows'],
            'preview_rows' => array_slice($result['prepared_rows'], 0, self::PREVIEW_ROW_LIMIT),
            'errors' => $result['errors'],
            'warnings' => $result['warnings'],
        ];
    }

    /**
     * Import products from a CSV file. Valid rows are upserted; failed rows are skipped.
     *
     * @return array{
     *     created: int,
     *     updated: int,
     *     failed: int,
     *     total_rows: int,
     *     valid_rows: int,
     *     errors: list<array{row: int, sku: ?string, message: string}>,
     *     warnings: list<array{row: int, sku: ?string, message: string}>
     * }
     */
    public function import(string|UploadedFile $file): array
    {
        $parsed = $this->parseFile($file);

        if (! empty($parsed['file_error'])) {
            return [
                'created' => 0,
                'updated' => 0,
                'failed' => 0,
                'total_rows' => 0,
                'valid_rows' => 0,
                'errors' => [[
                    'row' => 0,
                    'sku' => null,
                    'message' => $parsed['file_error'],
                ]],
                'warnings' => [],
            ];
        }

        $result = $this->validateRows($parsed['headers'], $parsed['rows']);

        $created = 0;
        $updated = 0;
        $failed = $result['invalid_rows'];
        $errors = $result['errors'];
        $warnings = $result['warnings'];

        foreach ($result['importable'] as $item) {
            try {
                $outcome = $this->upsertRow($item['row_number'], $item['data']);
                if ($outcome['action'] === 'created') {
                    $created++;
                } else {
                    $updated++;
                }
                foreach ($outcome['warnings'] as $warning) {
                    $warnings[] = $warning;
                }
            } catch (Throwable $e) {
                $failed++;
                $sku = isset($item['data']['sku']) ? (string) $item['data']['sku'] : ($item['raw']['sku'] ?? null);
                $errors[] = [
                    'row' => $item['row_number'],
                    'sku' => $sku !== '' ? $sku : null,
                    'message' => 'Import failed: '.$e->getMessage(),
                ];
                Log::warning('Product CSV import row failed', [
                    'row' => $item['row_number'],
                    'sku' => $sku,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'failed' => $failed,
            'total_rows' => $result['total_rows'],
            'valid_rows' => $result['valid_rows'],
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{
     *     headers: list<string>,
     *     rows: list<array<string, string>>,
     *     file_error: ?string
     * }
     */
    private function parseFile(string|UploadedFile $file): array
    {
        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;

        if (! is_string($path) || $path === '' || ! is_readable($path)) {
            return [
                'headers' => [],
                'rows' => [],
                'file_error' => 'Unable to read the uploaded CSV file.',
            ];
        }

        $size = $file instanceof UploadedFile
            ? (int) $file->getSize()
            : (int) filesize($path);

        if ($size <= 0) {
            return [
                'headers' => [],
                'rows' => [],
                'file_error' => 'The CSV file is empty.',
            ];
        }

        if ($size > self::MAX_FILE_BYTES) {
            return [
                'headers' => [],
                'rows' => [],
                'file_error' => 'CSV file exceeds the maximum size of 5 MB.',
            ];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [
                'headers' => [],
                'rows' => [],
                'file_error' => 'Unable to open the CSV file.',
            ];
        }

        try {
            $headerRow = fgetcsv($handle);
            if ($headerRow === false || $headerRow === [null] || $this->rowIsEmpty($headerRow)) {
                return [
                    'headers' => [],
                    'rows' => [],
                    'file_error' => 'CSV file is missing a header row.',
                ];
            }

            $headerMap = $this->normalizeHeaders($headerRow);
            if ($headerMap === []) {
                return [
                    'headers' => [],
                    'rows' => [],
                    'file_error' => 'CSV header row does not contain any recognized columns.',
                ];
            }

            $headers = array_values(array_unique(array_values($headerMap)));
            $rows = [];
            $dataRowCount = 0;

            while (($raw = fgetcsv($handle)) !== false) {
                if ($this->rowIsEmpty($raw)) {
                    continue;
                }

                $dataRowCount++;
                if ($dataRowCount > self::MAX_DATA_ROWS) {
                    return [
                        'headers' => $headers,
                        'rows' => [],
                        'file_error' => 'CSV exceeds the maximum of '.self::MAX_DATA_ROWS.' data rows.',
                    ];
                }

                $assoc = [];
                foreach ($headerMap as $index => $header) {
                    // Later duplicate header names overwrite earlier ones (last wins for mapping).
                    $assoc[$header] = isset($raw[$index]) ? trim((string) $raw[$index]) : '';
                }
                $rows[] = $assoc;
            }

            if ($rows === []) {
                return [
                    'headers' => $headers,
                    'rows' => [],
                    'file_error' => 'CSV file has a header row but no data rows.',
                ];
            }

            return [
                'headers' => $headers,
                'rows' => $rows,
                'file_error' => null,
            ];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Map CSV column indexes to canonical header names. Unknown columns are ignored.
     *
     * @param  list<string|null>  $headerRow
     * @return array<int, string>
     */
    private function normalizeHeaders(array $headerRow): array
    {
        $known = array_fill_keys(self::COLUMNS, true);
        $map = [];

        foreach ($headerRow as $index => $header) {
            $name = strtolower(trim((string) $header));
            if ($index === 0) {
                $name = preg_replace('/^\xEF\xBB\xBF/', '', $name) ?? $name;
            }

            if ($name === '' || ! isset($known[$name])) {
                continue;
            }

            $map[(int) $index] = $name;
        }

        return $map;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<array<string, string>>  $rows
     * @return array{
     *     total_rows: int,
     *     valid_rows: int,
     *     invalid_rows: int,
     *     errors: list<array{row: int, sku: ?string, message: string}>,
     *     warnings: list<array{row: int, sku: ?string, message: string}>,
     *     prepared_rows: list<array<string, mixed>>,
     *     importable: list<array{row_number: int, data: array<string, mixed>, raw: array<string, string>}>
     * }
     */
    private function validateRows(array $headers, array $rows): array
    {
        $errors = [];
        $warnings = [];
        $preparedRows = [];
        $importable = [];
        $seenSkus = [];
        $validRows = 0;
        $invalidRows = 0;
        $presentColumns = array_values(array_unique($headers));

        foreach ($rows as $index => $raw) {
            $rowNumber = $index + 2; // header is row 1
            $sku = $this->nonEmpty($raw['sku'] ?? null);
            $rowErrors = [];
            $isDuplicate = false;

            if ($sku !== null) {
                $skuKey = mb_strtolower($sku);
                if (isset($seenSkus[$skuKey])) {
                    $isDuplicate = true;
                    $rowErrors[] = 'Duplicate SKU in file; first occurrence at row '.$seenSkus[$skuKey].' wins.';
                } else {
                    $seenSkus[$skuKey] = $rowNumber;
                }
            }

            $existing = null;
            if (! $isDuplicate && $sku !== null) {
                $existing = Product::withTrashed()->where('sku', $sku)->first();
            }

            $isCreate = ! $isDuplicate && $existing === null;

            if ($isCreate) {
                if ($this->nonEmpty($raw['name'] ?? null) === null) {
                    $rowErrors[] = 'Name is required when creating a product.';
                }
                if ($this->nonEmpty($raw['price'] ?? null) === null) {
                    $rowErrors[] = 'Price is required when creating a product.';
                }
            }

            $parsed = $this->parseRowValues($raw, $presentColumns, $isCreate, $rowErrors);

            if ($sku !== null && ! $isDuplicate) {
                $parsed['sku'] = $sku;
            }

            if (! empty($parsed['slug'])) {
                $slugQuery = Product::withTrashed()->where('slug', $parsed['slug']);
                if ($existing) {
                    $slugQuery->where('id', '!=', $existing->id);
                }
                if ($slugQuery->exists()) {
                    $rowErrors[] = 'Slug "'.$parsed['slug'].'" is already used by another product.';
                }
            }

            if (in_array('tax_class', $presentColumns, true) && $this->nonEmpty($raw['tax_class'] ?? null) !== null) {
                $taxClass = TaxClass::query()
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($raw['tax_class'])])
                    ->first();
                if (! $taxClass) {
                    $rowErrors[] = 'Unknown tax class "'.$raw['tax_class'].'".';
                } else {
                    $parsed['tax_class_id'] = $taxClass->id;
                }
            }

            $preparedRows[] = [
                'row' => $rowNumber,
                'sku' => $sku,
                'name' => $parsed['name'] ?? ($this->nonEmpty($raw['name'] ?? null)),
                'price' => $parsed['price'] ?? ($this->nonEmpty($raw['price'] ?? null)),
                'action' => $isDuplicate ? 'skip' : ($existing ? 'update' : 'create'),
                'valid' => $rowErrors === [],
            ];

            if ($rowErrors !== []) {
                $invalidRows++;
                foreach ($rowErrors as $message) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'sku' => $sku,
                        'message' => $message,
                    ];
                }
                continue;
            }

            $validRows++;
            $importable[] = [
                'row_number' => $rowNumber,
                'data' => $parsed,
                'raw' => $raw,
            ];
        }

        return [
            'total_rows' => count($rows),
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidRows,
            'errors' => $errors,
            'warnings' => $warnings,
            'prepared_rows' => $preparedRows,
            'importable' => $importable,
        ];
    }

    /**
     * @param  array<string, string>  $raw
     * @param  list<string>  $presentColumns
     * @param  list<string>  $rowErrors
     * @return array<string, mixed>
     */
    private function parseRowValues(array $raw, array $presentColumns, bool $isCreate, array &$rowErrors): array
    {
        $data = [];

        foreach (self::PRODUCT_FIELD_COLUMNS as $column) {
            if (! in_array($column, $presentColumns, true)) {
                continue;
            }

            $value = $this->nonEmpty($raw[$column] ?? null);
            if ($value === null) {
                continue;
            }

            switch ($column) {
                case 'price':
                case 'cost':
                case 'special_price':
                    if (! is_numeric($value) || (float) $value < 0) {
                        $rowErrors[] = ucfirst(str_replace('_', ' ', $column)).' must be a non-negative number.';
                        break;
                    }
                    $data[$column] = round((float) $value, 4);
                    break;

                case 'quantity':
                    if (! ctype_digit($value) && ! (is_numeric($value) && (int) $value == $value && (int) $value >= 0)) {
                        $rowErrors[] = 'Quantity must be a non-negative integer.';
                        break;
                    }
                    $data[$column] = (int) $value;
                    break;

                case 'featured':
                case 'new':
                case 'manage_stock':
                    $bool = $this->parseBoolean($value);
                    if ($bool === null) {
                        $rowErrors[] = ucfirst(str_replace('_', ' ', $column)).' must be true/false, yes/no, or 1/0.';
                        break;
                    }
                    $data[$column] = $bool;
                    break;

                case 'status':
                    $normalized = mb_strtolower($value);
                    if (! in_array($normalized, self::ALLOWED_STATUSES, true)) {
                        $rowErrors[] = 'Status must be one of: '.implode(', ', self::ALLOWED_STATUSES).'.';
                        break;
                    }
                    $data[$column] = $normalized;
                    break;

                case 'visibility':
                    $normalized = mb_strtolower($value);
                    if (! in_array($normalized, self::ALLOWED_VISIBILITIES, true)) {
                        $rowErrors[] = 'Visibility must be one of: '.implode(', ', self::ALLOWED_VISIBILITIES).'.';
                        break;
                    }
                    $data[$column] = $normalized;
                    break;

                case 'stock_status':
                    $normalized = mb_strtolower($value);
                    if (! in_array($normalized, self::ALLOWED_STOCK_STATUSES, true)) {
                        $rowErrors[] = 'Stock status must be one of: '.implode(', ', self::ALLOWED_STOCK_STATUSES).'.';
                        break;
                    }
                    $data[$column] = $normalized;
                    break;

                case 'type':
                    $normalized = mb_strtolower($value);
                    if ($normalized === Product::TYPE_CONFIGURABLE) {
                        $rowErrors[] = 'Product type "configurable" is not supported in CSV import.';
                        break;
                    }
                    if (! in_array($normalized, self::ALLOWED_TYPES, true)) {
                        $rowErrors[] = 'Type must be one of: '.implode(', ', self::ALLOWED_TYPES).'.';
                        break;
                    }
                    $data[$column] = $normalized;
                    break;

                case 'special_price_from':
                case 'special_price_to':
                    $timestamp = strtotime($value);
                    if ($timestamp === false) {
                        $rowErrors[] = ucfirst(str_replace('_', ' ', $column)).' must be a valid date.';
                        break;
                    }
                    $data[$column] = date('Y-m-d', $timestamp);
                    break;

                case 'slug':
                    $data[$column] = Str::slug($value) ?: $value;
                    break;

                case 'sku':
                case 'name':
                case 'short_description':
                case 'description':
                case 'weight':
                case 'meta_title':
                case 'meta_description':
                case 'meta_keywords':
                    $data[$column] = $value;
                    break;
            }
        }

        if (
            isset($data['special_price_from'], $data['special_price_to'])
            && $data['special_price_to'] < $data['special_price_from']
        ) {
            $rowErrors[] = 'Special price to must be on or after special price from.';
        }

        if ($isCreate) {
            $data['status'] = $data['status'] ?? 'enabled';
            $data['visibility'] = $data['visibility'] ?? 'both';
            $data['quantity'] = $data['quantity'] ?? 0;
            $data['stock_status'] = $data['stock_status'] ?? 'in_stock';
            $data['manage_stock'] = $data['manage_stock'] ?? true;
            $data['type'] = $data['type'] ?? Product::TYPE_SIMPLE;
            $data['featured'] = $data['featured'] ?? false;
            $data['new'] = $data['new'] ?? false;
        }

        // Preserve relation inputs for upsert (not product columns).
        if (in_array('brand', $presentColumns, true) && $this->nonEmpty($raw['brand'] ?? null) !== null) {
            $data['_brand'] = trim($raw['brand']);
        }
        if (in_array('categories', $presentColumns, true) && $this->nonEmpty($raw['categories'] ?? null) !== null) {
            $data['_categories'] = $this->splitList($raw['categories']);
        }
        if (in_array('image_urls', $presentColumns, true) && $this->nonEmpty($raw['image_urls'] ?? null) !== null) {
            $data['_image_urls'] = $this->splitList($raw['image_urls']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{action: string, warnings: list<array{row: int, sku: ?string, message: string}>}
     */
    private function upsertRow(int $rowNumber, array $data): array
    {
        $brandLabel = $data['_brand'] ?? null;
        $categoryLabels = $data['_categories'] ?? null;
        $imageUrls = $data['_image_urls'] ?? null;
        unset($data['_brand'], $data['_categories'], $data['_image_urls']);

        $sku = $this->nonEmpty($data['sku'] ?? null);
        $existing = $sku !== null
            ? Product::withTrashed()->where('sku', $sku)->first()
            : null;

        if (isset($data['description'])) {
            $data['description'] = Purifier::clean($data['description']);
        }
        if (isset($data['short_description'])) {
            $data['short_description'] = Purifier::clean($data['short_description']);
        }

        $warnings = [];

        [$saved, $wasRecentlyCreated] = DB::transaction(function () use (
            $data,
            $existing,
            $brandLabel,
            $categoryLabels
        ) {
            if ($brandLabel !== null) {
                $data['brand_id'] = $this->resolveOrCreateBrand($brandLabel)->id;
            }

            $categoryIds = null;
            if (is_array($categoryLabels)) {
                $categoryIds = [];
                foreach ($categoryLabels as $label) {
                    $categoryIds[] = $this->resolveOrCreateCategory($label)->id;
                }
                $categoryIds = array_values(array_unique($categoryIds));
            }

            if (function_exists('do_action')) {
                do_action('product.saving', $data, $existing, null);
            }
            if (function_exists('apply_filters')) {
                $data = apply_filters('product.saving', $data, $existing, null);
            }

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->update($data);
                $product = $existing->fresh();
                $wasRecentlyCreated = false;
            } else {
                $product = Product::create($data);
                $wasRecentlyCreated = true;
            }

            if ($categoryIds !== null) {
                $product->categories()->sync($categoryIds);
            }

            if (function_exists('do_action')) {
                do_action('product.saved', $product, null, $wasRecentlyCreated);
            }

            return [$product, $wasRecentlyCreated];
        });

        $action = $wasRecentlyCreated ? 'created' : 'updated';

        if (is_array($imageUrls) && $imageUrls !== []) {
            $warnings = array_merge(
                $warnings,
                $this->attachImages($saved, $imageUrls, $rowNumber, ! $wasRecentlyCreated)
            );
        }

        return [
            'action' => $action,
            'warnings' => $warnings,
        ];
    }

    private function resolveOrCreateBrand(string $label): Brand
    {
        $slug = Str::slug($label);

        $brand = Brand::query()
            ->where(function ($query) use ($label, $slug) {
                if ($slug !== '') {
                    $query->where('slug', $slug);
                }
                $query->orWhereRaw('LOWER(name) = ?', [mb_strtolower($label)]);
            })
            ->first();

        if ($brand) {
            return $brand;
        }

        return Brand::create([
            'name' => $label,
            'slug' => $slug !== '' ? $slug : Str::slug($label.'-'.Str::random(4)),
            'status' => true,
        ]);
    }

    private function resolveOrCreateCategory(string $label): Category
    {
        $slug = Str::slug($label);

        $category = Category::withTrashed()
            ->where(function ($query) use ($label, $slug) {
                if ($slug !== '') {
                    $query->where('slug', $slug);
                }
                $query->orWhereRaw('LOWER(name) = ?', [mb_strtolower($label)]);
            })
            ->first();

        if ($category) {
            if ($category->trashed()) {
                $category->restore();
            }

            return $category;
        }

        return Category::create([
            'name' => $label,
            'slug' => $slug !== '' ? $slug : Str::slug($label.'-'.Str::random(4)),
            'status' => 'enabled',
            'show_in_menu' => true,
        ]);
    }

    /**
     * Download and attach image URLs. Failures become row warnings.
     *
     * @param  list<string>  $urls
     * @return list<array{row: int, sku: ?string, message: string}>
     */
    private function attachImages(Product $product, array $urls, int $rowNumber, bool $isUpdate): array
    {
        $warnings = [];

        if ($isUpdate && $product->images()->exists()) {
            $warnings[] = [
                'row' => $rowNumber,
                'sku' => $product->sku,
                'message' => 'Skipped image_urls because the product already has images.',
            ];

            return $warnings;
        }

        $urls = array_values(array_unique(array_filter($urls)));
        if (count($urls) > self::MAX_IMAGES_PER_PRODUCT) {
            $warnings[] = [
                'row' => $rowNumber,
                'sku' => $product->sku,
                'message' => 'Only the first '.self::MAX_IMAGES_PER_PRODUCT.' image URLs were processed.',
            ];
            $urls = array_slice($urls, 0, self::MAX_IMAGES_PER_PRODUCT);
        }

        $lastPosition = (int) ($product->images()->max('position') ?? 0);
        $firstImageId = $product->main_image_id;

        foreach ($urls as $url) {
            if (! $this->isAllowedImageUrl($url)) {
                $warnings[] = [
                    'row' => $rowNumber,
                    'sku' => $product->sku,
                    'message' => 'Skipped invalid image URL: '.$url,
                ];
                continue;
            }

            try {
                $response = Http::timeout(self::IMAGE_HTTP_TIMEOUT_SECONDS)
                    ->withHeaders(['Accept' => 'image/*,*/*'])
                    ->get($url);

                if (! $response->successful()) {
                    $warnings[] = [
                        'row' => $rowNumber,
                        'sku' => $product->sku,
                        'message' => 'Failed to download image (HTTP '.$response->status().'): '.$url,
                    ];
                    continue;
                }

                $body = $response->body();
                if ($body === '' || strlen($body) > self::MAX_IMAGE_BYTES) {
                    $warnings[] = [
                        'row' => $rowNumber,
                        'sku' => $product->sku,
                        'message' => 'Skipped image exceeding 5 MB or empty body: '.$url,
                    ];
                    continue;
                }

                $extension = $this->guessImageExtension(
                    (string) $response->header('Content-Type'),
                    $url
                );
                if ($extension === null) {
                    $warnings[] = [
                        'row' => $rowNumber,
                        'sku' => $product->sku,
                        'message' => 'Skipped unsupported image type: '.$url,
                    ];
                    continue;
                }

                $filename = Str::uuid()->toString().'.'.$extension;
                $directory = 'products/'.$product->id;
                $fullPath = $directory.'/'.$filename;

                $stored = Storage::disk('public')->put($fullPath, $body);
                if (! $stored || ! Storage::disk('public')->exists($fullPath)) {
                    $warnings[] = [
                        'row' => $rowNumber,
                        'sku' => $product->sku,
                        'message' => 'Failed to store image: '.$url,
                    ];
                    continue;
                }

                $lastPosition++;
                $image = $product->images()->create([
                    'path' => $fullPath,
                    'thumbnail_path' => $fullPath,
                    'position' => $lastPosition,
                    'alt_text' => $product->name,
                ]);

                if (! $firstImageId) {
                    $firstImageId = $image->id;
                }
            } catch (Throwable $e) {
                $warnings[] = [
                    'row' => $rowNumber,
                    'sku' => $product->sku,
                    'message' => 'Image download error ('.$e->getMessage().'): '.$url,
                ];
            }
        }

        if ($firstImageId && ! $product->main_image_id) {
            $product->update(['main_image_id' => $firstImageId]);
        }

        return $warnings;
    }

    private function isAllowedImageUrl(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    private function guessImageExtension(?string $contentType, string $url): ?string
    {
        $contentType = strtolower(trim(explode(';', (string) $contentType)[0]));
        $map = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
        ];

        if (isset($map[$contentType])) {
            return $map[$contentType];
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            return $ext === 'jpeg' ? 'jpg' : $ext;
        }

        return null;
    }

    /**
     * @param  list<string|null>|array<int, string|null>  $row
     */
    private function rowIsEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function nonEmpty(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function parseBoolean(string $value): ?bool
    {
        $normalized = mb_strtolower(trim($value));

        return match ($normalized) {
            '1', 'true', 'yes', 'y', 'on' => true,
            '0', 'false', 'no', 'n', 'off' => false,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function splitList(string $value): array
    {
        $parts = preg_split('/\s*,\s*/', $value) ?: [];

        return array_values(array_filter(array_map(
            static fn (string $part): string => trim($part),
            $parts
        ), static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param  list<string|int|float|null>  $fields
     */
    private function escapeCsvRow(array $fields): string
    {
        $escaped = [];
        foreach ($fields as $field) {
            $value = (string) $field;
            if (str_contains($value, '"') || str_contains($value, ',') || str_contains($value, "\n")) {
                $escaped[] = '"'.str_replace('"', '""', $value).'"';
            } else {
                $escaped[] = $value;
            }
        }

        return implode(',', $escaped);
    }
}
