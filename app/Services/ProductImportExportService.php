<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Product CSV import/export. Import is atomic: any invalid row rolls the
 * whole file back and returns every row error — partial imports would leave
 * a business guessing which products arrived.
 */
final class ProductImportExportService
{
    public function __construct(private ProductService $products) {}

    public function exportCsv(Tenant $tenant): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['name', 'sku', 'barcode', 'category', 'brand', 'unit', 'purchase_price', 'selling_price', 'wholesale_price', 'tax_percent', 'min_stock', 'reorder_level', 'status', 'product_type', 'is_perishable', 'weight_based', 'track_batch', 'track_serial', 'manufacturer', 'generic_name', 'strength', 'dosage_form', 'requires_prescription', 'warranty_months']);

        Product::where('tenant_id', $tenant->id)
            ->with(['category', 'brandModel', 'unitModel'])
            ->orderBy('name')
            ->chunk(500, function ($chunk) use ($handle) {
                foreach ($chunk as $product) {
                    fputcsv($handle, [
                        $product->name, $product->sku, $product->barcode,
                        $product->category?->name, $product->brandName(), $product->unitName(),
                        $product->purchase_price, $product->selling_price, $product->wholesale_price,
                        $product->tax_percent, $product->min_stock, $product->reorder_level,
                        $product->status, $product->product_type,
                        $product->is_perishable ? '1' : '0', $product->weight_based ? '1' : '0',
                        $product->track_batch ? '1' : '0', $product->track_serial ? '1' : '0',
                        $product->manufacturer, $product->generic_name, $product->strength,
                        $product->dosage_form, $product->requires_prescription ? '1' : '0',
                        $product->warranty_months,
                    ]);
                }
            });

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @return array{imported: int}
     *
     * @throws ValidationException with one message per bad row (nothing imported)
     */
    public function importCsv(Tenant $tenant, User $actor, string $contents): array
    {
        $rows = $this->parseCsv($contents);
        if (empty($rows)) {
            throw ValidationException::withMessages(['file' => 'The CSV file has no data rows.']);
        }

        $header = array_map(fn ($h) => Str::slug(trim((string) $h), '_'), array_shift($rows));
        if (! in_array('name', $header, true)) {
            throw ValidationException::withMessages(['file' => 'The CSV must have a "name" column.']);
        }

        $errors = [];
        $prepared = [];
        $seenSku = [];
        $seenBarcode = [];

        foreach ($rows as $index => $row) {
            $rowNo = $index + 2;
            $data = array_combine($header, array_pad($row, count($header), null)) ?: [];
            $data = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data);
            $rowErrors = [];

            if (empty($data['name'])) {
                $rowErrors[] = "Row {$rowNo}: name is required.";
            }
            foreach (['purchase_price', 'selling_price', 'wholesale_price', 'tax_percent', 'min_stock', 'reorder_level'] as $num) {
                if (isset($data[$num]) && $data[$num] !== '' && ! is_numeric($data[$num])) {
                    $rowErrors[] = "Row {$rowNo}: {$num} must be a number.";
                }
                if (isset($data[$num]) && is_numeric($data[$num]) && (float) $data[$num] < 0) {
                    $rowErrors[] = "Row {$rowNo}: {$num} cannot be negative.";
                }
            }
            $sku = $data['sku'] ?? null;
            $barcode = $data['barcode'] ?? null;
            if ($sku) {
                $key = mb_strtolower($sku);
                if (isset($seenSku[$key])) {
                    $rowErrors[] = "Row {$rowNo}: SKU '{$sku}' is duplicated in this file.";
                }
                $seenSku[$key] = $rowNo;
            }
            if ($barcode) {
                $key = mb_strtolower($barcode);
                if (isset($seenBarcode[$key])) {
                    $rowErrors[] = "Row {$rowNo}: barcode '{$barcode}' is duplicated in this file.";
                }
                $seenBarcode[$key] = $rowNo;
            }
            if ($rowErrors) {
                $errors = array_merge($errors, $rowErrors);
                continue;
            }

            $prepared[] = [
                'name' => $data['name'],
                'sku' => $sku ?: null,
                'barcode' => $barcode ?: null,
                'description' => $data['description'] ?? null,
                'category_name' => $data['category'] ?? null,
                'brand_name' => $data['brand'] ?? null,
                'unit_name' => $data['unit'] ?? null,
                'purchase_price' => $data['purchase_price'] ?? 0,
                'selling_price' => $data['selling_price'] ?? 0,
                'wholesale_price' => $data['wholesale_price'] ?? 0,
                'tax_percent' => $data['tax_percent'] ?? 0,
                'min_stock' => $data['min_stock'] ?? 0,
                'reorder_level' => $data['reorder_level'] ?? 0,
                'status' => in_array($data['status'] ?? 'active', ['active', 'inactive', 'draft'], true) ? ($data['status'] ?? 'active') : 'active',
                'product_type' => in_array($data['product_type'] ?? 'standard', ['standard', 'bundle'], true) ? ($data['product_type'] ?? 'standard') : 'standard',
                'is_perishable' => $this->toBool($data['is_perishable'] ?? false),
                'weight_based' => $this->toBool($data['weight_based'] ?? false),
                'track_batch' => $this->toBool($data['track_batch'] ?? false),
                'track_serial' => $this->toBool($data['track_serial'] ?? false),
                'manufacturer' => $data['manufacturer'] ?? null,
                'generic_name' => $data['generic_name'] ?? null,
                'strength' => $data['strength'] ?? null,
                'dosage_form' => $data['dosage_form'] ?? null,
                'requires_prescription' => $this->toBool($data['requires_prescription'] ?? false),
                'warranty_months' => is_numeric($data['warranty_months'] ?? null) ? (int) $data['warranty_months'] : null,
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages(['file' => $errors]);
        }

        $imported = 0;
        DB::transaction(function () use ($tenant, $actor, $prepared, &$imported) {
            foreach ($prepared as $row) {
                $categoryId = $row['category_name']
                    ? Category::firstOrCreate(
                        ['tenant_id' => $tenant->id, 'slug' => Str::slug($row['category_name'])],
                        ['name' => $row['category_name']]
                    )->id : null;
                $brandId = $row['brand_name']
                    ? Brand::firstOrCreate(
                        ['tenant_id' => $tenant->id, 'slug' => Str::slug($row['brand_name'])],
                        ['name' => $row['brand_name']]
                    )->id : null;
                $unitId = $row['unit_name']
                    ? Unit::firstOrCreate(
                        ['tenant_id' => $tenant->id, 'name' => $row['unit_name']],
                        ['symbol' => $row['unit_name']]
                    )->id : null;

                $this->products->createProduct($tenant, $actor, array_merge($row, [
                    'category_id' => $categoryId, 'brand_id' => $brandId, 'unit_id' => $unitId,
                ]));
                $imported++;
            }
        });

        return ['imported' => $imported];
    }

    private function parseCsv(string $contents): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            if ($row === [null] || $row === ['']) {
                continue;
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(mb_strtolower(trim((string) $value)), ['1', 'yes', 'true', 'y', 'on'], true);
    }
}
