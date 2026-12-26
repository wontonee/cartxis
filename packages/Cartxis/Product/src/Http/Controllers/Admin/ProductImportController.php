<?php

namespace Cartxis\Product\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Cartxis\Product\Services\ProductCsvImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductImportController extends Controller
{
    public function __construct(
        protected ProductCsvImportService $importService
    ) {}

    /**
     * Show the product CSV import page.
     */
    public function index(): InertiaResponse
    {
        return Inertia::render('Admin/Products/Import', [
            'maxFileBytes' => ProductCsvImportService::MAX_FILE_BYTES,
            'maxDataRows' => ProductCsvImportService::MAX_DATA_ROWS,
            'columns' => ProductCsvImportService::COLUMNS,
        ]);
    }

    /**
     * Download the sample CSV template.
     */
    public function template(): StreamedResponse
    {
        $csv = $this->importService->sampleCsv();

        return response()->streamDownload(function () use ($csv) {
            echo $csv;
        }, 'product-import-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Validate an uploaded CSV and return a preview payload.
     */
    public function preview(Request $request): JsonResponse
    {
        $this->validateCsvUpload($request);

        $result = $this->importService->preview($request->file('file'));

        return response()->json($result);
    }

    /**
     * Import products from an uploaded CSV.
     */
    public function import(Request $request): JsonResponse
    {
        $this->validateCsvUpload($request);

        $result = $this->importService->import($request->file('file'));

        $request->session()->put('product_csv_import_errors', $result['errors'] ?? []);

        return response()->json($result);
    }

    /**
     * Download the last import's row errors as a CSV.
     */
    public function downloadErrors(Request $request): Response|StreamedResponse
    {
        $errors = $request->session()->get('product_csv_import_errors', []);

        if (! is_array($errors) || $errors === []) {
            return response('No import errors available to download.', 404);
        }

        return response()->streamDownload(function () use ($errors) {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fputcsv($handle, ['row', 'sku', 'message']);
            foreach ($errors as $error) {
                if (! is_array($error)) {
                    continue;
                }
                fputcsv($handle, [
                    $error['row'] ?? '',
                    $error['sku'] ?? '',
                    $error['message'] ?? '',
                ]);
            }
            fclose($handle);
        }, 'product-import-errors.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Validate the uploaded CSV/TXT file (extension + size).
     */
    private function validateCsvUpload(Request $request): void
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:'.(int) (ProductCsvImportService::MAX_FILE_BYTES / 1024),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_object($value) || ! method_exists($value, 'getClientOriginalExtension')) {
                        $fail('A valid CSV file is required.');

                        return;
                    }

                    $extension = strtolower((string) $value->getClientOriginalExtension());
                    if (! in_array($extension, ['csv', 'txt'], true)) {
                        $fail('The file must be a .csv or .txt file.');
                    }
                },
            ],
        ]);
    }
}
