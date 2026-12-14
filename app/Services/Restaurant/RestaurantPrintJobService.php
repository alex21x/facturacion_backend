<?php

namespace App\Services\Restaurant;

use Illuminate\Support\Facades\DB;

class RestaurantPrintJobService
{
    public function listPrinters(int $companyId, ?int $branchId): array
    {
        return DB::table('restaurant.kitchen_printers')
            ->where('company_id', $companyId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->orderBy('branch_id')
            ->orderBy('kitchen_code')
            ->orderBy('name')
            ->get([
                'id',
                'branch_id',
                'name',
                'kitchen_code',
                'connection_type',
                'host',
                'port',
                'is_enabled',
            ])
            ->map(fn ($row): array => [
                'id' => (int) $row->id,
                'branch_id' => (int) $row->branch_id,
                'name' => (string) $row->name,
                'kitchen_code' => (string) $row->kitchen_code,
                'connection_type' => (string) $row->connection_type,
                'host' => $row->host !== null ? (string) $row->host : null,
                'port' => $row->port !== null ? (int) $row->port : null,
                'is_enabled' => (bool) $row->is_enabled,
            ])
            ->all();
    }

    public function savePrinter(int $companyId, array $input, ?int $printerId = null): array
    {
        $values = [
            'branch_id' => (int) $input['branch_id'],
            'name' => trim((string) $input['name']),
            'kitchen_code' => strtoupper(trim((string) $input['kitchen_code'])),
            'connection_type' => strtoupper(trim((string) $input['connection_type'])),
            'host' => isset($input['host']) ? trim((string) $input['host']) : null,
            'port' => isset($input['port']) ? (int) $input['port'] : null,
            'is_enabled' => array_key_exists('is_enabled', $input) ? (bool) $input['is_enabled'] : true,
            'updated_at' => now(),
        ];

        if ($printerId !== null) {
            $updated = DB::table('restaurant.kitchen_printers')
                ->where('company_id', $companyId)
                ->where('id', $printerId)
                ->update($values);
            if ($updated === 0) {
                throw new \RuntimeException('Impresora no encontrada.', 404);
            }
        } else {
            $values['company_id'] = $companyId;
            $values['created_at'] = now();
            $printerId = (int) DB::table('restaurant.kitchen_printers')->insertGetId($values);
        }

        $printer = DB::table('restaurant.kitchen_printers')
            ->where('company_id', $companyId)
            ->where('id', $printerId)
            ->first();
        
        if (!$printer) {
            return [];
        }

        return (array) $printer;
    }

    public function assignProduct(int $companyId, array $input): void
    {
        $printer = DB::table('restaurant.kitchen_printers')
            ->where('company_id', $companyId)
            ->where('id', (int) $input['printer_id'])
            ->first(['id']);
        if (!$printer) {
            throw new \RuntimeException('Impresora no encontrada.', 404);
        }

        $assignmentKey = [
            'company_id' => $companyId,
            'product_id' => (int) $input['product_id'],
        ];
        $assignmentValues = [
            'printer_id' => (int) $input['printer_id'],
            'kitchen_code' => strtoupper(trim((string) $input['kitchen_code'])),
            'updated_at' => now(),
        ];
        $assignmentExists = DB::table('restaurant.product_kitchen_assignments')
            ->where($assignmentKey)
            ->exists();

        if ($assignmentExists) {
            DB::table('restaurant.product_kitchen_assignments')
                ->where($assignmentKey)
                ->update($assignmentValues);
        } else {
            DB::table('restaurant.product_kitchen_assignments')->insert(
                $assignmentKey + $assignmentValues + ['created_at' => now()]
            );
        }
    }

    public function listAssignments(int $companyId, ?int $branchId): array
    {
        return DB::table('restaurant.product_kitchen_assignments as a')
            ->join('inventory.products as p', function ($join) use ($companyId): void {
                $join->on('p.id', '=', 'a.product_id')
                    ->where('p.company_id', '=', $companyId);
            })
            ->join('restaurant.kitchen_printers as k', 'k.id', '=', 'a.printer_id')
            ->where('a.company_id', $companyId)
            ->when($branchId !== null, fn ($query) => $query->where('k.branch_id', $branchId))
            ->orderBy('p.name')
            ->get([
                'a.product_id',
                'p.name as product_name',
                'a.kitchen_code',
                'a.printer_id',
                'k.name as printer_name',
                'k.branch_id',
            ])
            ->map(fn ($row): array => [
                'product_id' => (int) $row->product_id,
                'product_name' => (string) $row->product_name,
                'kitchen_code' => (string) $row->kitchen_code,
                'printer_id' => (int) $row->printer_id,
                'printer_name' => (string) $row->printer_name,
                'branch_id' => (int) $row->branch_id,
            ])
            ->all();
    }

    public function enqueueOrder(int $companyId, array $document): void
    {
        $documentId = (int) ($document['id'] ?? 0);
        $branchId = (int) ($document['branch_id'] ?? 0);
        if ($documentId <= 0 || $branchId <= 0) {
            return;
        }

        $items = DB::table('sales.commercial_document_items as i')
            ->join('restaurant.product_kitchen_assignments as a', function ($join) use ($companyId): void {
                $join->on('a.product_id', '=', 'i.product_id')
                    ->where('a.company_id', '=', $companyId);
            })
            ->join('restaurant.kitchen_printers as p', function ($join) use ($companyId, $branchId): void {
                $join->on('p.id', '=', 'a.printer_id')
                    ->where('p.company_id', '=', $companyId)
                    ->where('p.branch_id', '=', $branchId)
                    ->where('p.is_enabled', '=', true);
            })
            ->where('i.document_id', $documentId)
            ->get([
                'i.line_no',
                'i.product_id',
                'i.description',
                'i.qty',
                'a.kitchen_code',
                'a.printer_id',
                'p.name as printer_name',
            ]);

        $groups = $items->groupBy(fn ($item): string => (string) $item->printer_id);
        $metadata = $document['metadata'] ?? [];
        if (is_string($metadata)) {
            $decodedMetadata = json_decode($metadata, true);
            $metadata = is_array($decodedMetadata) ? $decodedMetadata : [];
        }
        if (!is_array($metadata)) {
            $metadata = [];
        }

        foreach ($groups as $printerItems) {
            $first = $printerItems->first();
            if (!$first) {
                continue;
            }

            DB::table('restaurant.print_jobs')->insertOrIgnore([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'document_id' => $documentId,
                'printer_id' => (int) $first->printer_id,
                'kitchen_code' => (string) $first->kitchen_code,
                'payload' => json_encode([
                    'document_id' => $documentId,
                    'series' => (string) ($document['series'] ?? ''),
                    'number' => (int) ($document['number'] ?? 0),
                    'table_label' => $metadata['table_label'] ?? null,
                    'items' => $printerItems->map(fn ($item): array => [
                        'line_no' => (int) $item->line_no,
                        'product_id' => $item->product_id !== null ? (int) $item->product_id : null,
                        'description' => (string) $item->description,
                        'quantity' => (float) $item->qty,
                    ])->values()->all(),
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'status' => 'QUEUED',
                'attempts' => 0,
                'available_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function listQueuedJobs(int $companyId, ?int $branchId, int $limit = 50): array
    {
        return DB::table('restaurant.print_jobs as j')
            ->join('restaurant.kitchen_printers as p', 'p.id', '=', 'j.printer_id')
            ->where('j.company_id', $companyId)
            ->when($branchId !== null, fn ($query) => $query->where('j.branch_id', $branchId))
            ->where('j.status', 'QUEUED')
            ->where(function ($query): void {
                $query->whereNull('j.available_at')->orWhere('j.available_at', '<=', now());
            })
            ->orderBy('j.id')
            ->limit($limit)
            ->get([
                'j.id',
                'j.branch_id',
                'j.document_id',
                'j.kitchen_code',
                'j.payload',
                'j.attempts',
                'p.name as printer_name',
                'p.connection_type',
                'p.host',
                'p.port',
            ])
            ->map(function ($row): array {
                $payload = json_decode((string) $row->payload, true);
                return [
                    'id' => (int) $row->id,
                    'branch_id' => (int) $row->branch_id,
                    'document_id' => (int) $row->document_id,
                    'kitchen_code' => (string) $row->kitchen_code,
                    'printer' => [
                        'name' => (string) $row->printer_name,
                        'connection_type' => (string) $row->connection_type,
                        'host' => $row->host !== null ? (string) $row->host : null,
                        'port' => $row->port !== null ? (int) $row->port : null,
                    ],
                    'payload' => is_array($payload) ? $payload : [],
                    'attempts' => (int) $row->attempts,
                ];
            })
            ->all();
    }

    public function updateJobStatus(int $companyId, int $jobId, string $status, ?string $errorMessage = null): void
    {
        $status = strtoupper(trim($status));
        if (!in_array($status, ['QUEUED', 'PRINTED', 'FAILED'], true)) {
            throw new \InvalidArgumentException('Estado de impresión no válido.', 422);
        }

        $updated = DB::table('restaurant.print_jobs')
            ->where('company_id', $companyId)
            ->where('id', $jobId)
            ->update([
                'status' => $status,
                'attempts' => DB::raw('attempts + 1'),
                'printed_at' => $status === 'PRINTED' ? now() : null,
                'error_message' => $status === 'FAILED' ? trim((string) $errorMessage) : null,
                'available_at' => $status === 'QUEUED' ? now()->addSeconds(10) : null,
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            throw new \RuntimeException('Trabajo de impresión no encontrado.', 404);
        }
    }
}
