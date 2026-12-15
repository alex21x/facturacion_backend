<?php

namespace App\Infrastructure\Repositories\Sales\TaxBridge;

use App\Infrastructure\Repositories\Sales\Documents\CommercialDocumentPrintCacheService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class GreGuideService
{
    private const GRE_SERIES_DOCUMENT_KIND_ALIASES = [
        'GUIDE',
        'GRE',
        'GUIA',
        'GUIA_REMISION',
        'GRE_GUIDE',
        'GUIDE_REMITENTE',
        'GUIDE_TRANSPORTISTA',
    ];

    private const STATUS_DRAFT = 'DRAFT';
    private const STATUS_SENDING = 'SENDING';
    private const STATUS_SENT = 'SENT';
    private const STATUS_ACCEPTED = 'ACCEPTED';
    private const STATUS_REJECTED = 'REJECTED';
    private const STATUS_ERROR = 'ERROR';
    private const STATUS_CANCELLED = 'CANCELLED';
    private const ALLOWED_GUIDE_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SENDING,
        self::STATUS_SENT,
        self::STATUS_ACCEPTED,
        self::STATUS_REJECTED,
        self::STATUS_ERROR,
        self::STATUS_CANCELLED,
    ];
    private const AUDIT_DOCUMENT_KIND = 'GRE_GUIDE';
    private const AUDIT_TRIBUTARY_TYPE = 'REMISION_GUIA';
    private const INVENTORY_REF_TYPE_GRE_GUIDE = 'GRE_GUIDE';
    private const INVENTORY_REF_TYPE_GRE_GUIDE_CANCEL = 'GRE_GUIDE_CANCEL';

    private array $activeVerticalCache = [];
    private array $verticalFeaturePreferenceCache = [];
    private array $featureResolutionCache = [];

    public function __construct(
        private TaxBridgeService $taxBridgeService,
        private TaxBridgeAuditService $taxBridgeAuditService,
        private CommercialDocumentPrintCacheService $commercialDocumentPrintCacheService
    )
    {
    }

    public function lookups(int $companyId, ?int $branchId = null): array
    {
        $taxBridgeFeature = $this->resolveFeatureResolutionForContext($companyId, $branchId, 'SALES_TAX_BRIDGE', false);
        $taxBridgeDebugFeature = $this->resolveFeatureResolutionForContext($companyId, $branchId, 'SALES_TAX_BRIDGE_DEBUG_VIEW', false);

        $guideTypes = DB::table('sales.gre_guide_types')
            ->where('is_enabled', true)
            ->orderBy('sort_order')
            ->get(['code', 'sunat_code', 'name'])
            ->values()
            ->all();

        $transferReasons = DB::table('sales.gre_transfer_reasons')
            ->where('is_enabled', true)
            ->orderBy('sort_order')
            ->get(['code', 'name'])
            ->values()
            ->all();

        $transportModes = DB::table('sales.gre_transport_modes')
            ->where('is_enabled', true)
            ->orderBy('sort_order')
            ->get(['code', 'name'])
            ->values()
            ->all();

        $documentTypesQuery = DB::table('sales.customer_types')
            ->orderBy('id');

        if ($this->columnExists('sales.customer_types', 'status')) {
            $documentTypesQuery->where('status', 1);
        }

        $documentTypes = $documentTypesQuery
            ->get([
                DB::raw("COALESCE(NULLIF(TRIM(CAST(sunat_code as text)), ''), '0') as code"),
                'name',
            ])
            ->values()
            ->all();

        $series = $this->listGreSeriesOptions($companyId, $branchId);

        if (empty($guideTypes)) {
            $guideTypes = [
                (object) ['code' => 'REMITENTE', 'sunat_code' => '01', 'name' => 'Guia de remitente'],
                (object) ['code' => 'TRANSPORTISTA', 'sunat_code' => '02', 'name' => 'Guia de transportista'],
            ];
        }

        if (empty($transferReasons)) {
            $transferReasons = [
                (object) ['code' => '01', 'name' => 'Venta'],
                (object) ['code' => '02', 'name' => 'Compra'],
                (object) ['code' => '04', 'name' => 'Traslado entre establecimientos de la misma empresa'],
                (object) ['code' => '08', 'name' => 'Importacion'],
                (object) ['code' => '09', 'name' => 'Exportacion'],
                (object) ['code' => '13', 'name' => 'Otros'],
                (object) ['code' => '14', 'name' => 'Venta sujeta a confirmacion del comprador'],
            ];
        }

        if (empty($transportModes)) {
            $transportModes = [
                (object) ['code' => '01', 'name' => 'Transporte publico'],
                (object) ['code' => '02', 'name' => 'Transporte privado'],
            ];
        }

        if (empty($documentTypes)) {
            $documentTypes = [
                (object) ['code' => '0', 'name' => 'DOC.TRIB.NO.DOM.SIN.RUC'],
                (object) ['code' => '1', 'name' => 'DNI'],
                (object) ['code' => '4', 'name' => 'Carnet de extranjeria'],
                (object) ['code' => '6', 'name' => 'RUC'],
                (object) ['code' => '7', 'name' => 'Pasaporte'],
            ];
        }

        return [
            'guide_types' => $guideTypes,
            'transfer_reasons' => $transferReasons,
            'transport_modes' => $transportModes,
            'document_types' => $documentTypes,
            'series' => $series,
            'runtime_features' => [
                [
                    'feature_code' => 'SALES_TAX_BRIDGE',
                    'is_enabled' => (bool) $taxBridgeFeature['is_enabled'],
                    'vertical_source' => $taxBridgeFeature['vertical_source'],
                ],
                [
                    'feature_code' => 'SALES_TAX_BRIDGE_DEBUG_VIEW',
                    'is_enabled' => (bool) $taxBridgeDebugFeature['is_enabled'],
                    'vertical_source' => $taxBridgeDebugFeature['vertical_source'],
                ],
            ],
        ];
    }

    public function branchExistsForCompany(int $companyId, int $branchId): bool
    {
        return DB::table('core.branches')
            ->where('id', $branchId)
            ->where('company_id', $companyId)
            ->where('status', 1)
            ->exists();
    }

    public function findGuideScope(int $guideId): ?\App\Application\DTOs\Sales\SalesDocumentScopeDTO
    {
        $guide = DB::table('sales.gre_guides')
            ->where('id', $guideId)
            ->select('id', 'company_id', 'branch_id')
            ->first();

        return $guide ? \App\Application\DTOs\Sales\SalesDocumentScopeDTO::fromRow($guide) : null;
    }

    public function isFeatureEnabledForContext(int $companyId, ?int $branchId, string $featureCode, bool $defaultEnabled = false): bool
    {
        $resolved = $this->resolveFeatureResolutionForContext($companyId, $branchId, $featureCode, $defaultEnabled);
        return (bool) ($resolved['is_enabled'] ?? false);
    }

    public function searchUbigeos(string $query, int $limit = 30): array
    {
        $q = trim($query);
        if ($q === '') {
            return [];
        }

        $qLike = strlen($q) <= 3 ? $q . '%' : '%' . $q . '%';

        $limit = max(1, min(60, $limit));

        if ($this->tableExists('core.ubigeos')) {
            return DB::table('core.ubigeos')
                ->where(function ($sub) use ($q, $qLike) {
                    $sub->where('code', 'ILIKE', $q . '%')
                        ->orWhere('department', 'ILIKE', $qLike)
                        ->orWhere('province', 'ILIKE', $qLike)
                        ->orWhere('district', 'ILIKE', $qLike);
                })
                ->orderBy('code')
                ->limit($limit)
                ->get([
                    DB::raw('code as ubigeo'),
                    DB::raw("COALESCE(NULLIF(full_name,''), TRIM(code || ' - ' || COALESCE(district,'') || '|' || COALESCE(province,'') || '|DEPARTAMENTO ' || COALESCE(department,''))) as label"),
                    'department',
                    'province',
                    'district',
                ])
                ->values()
                ->all();
        }

        $source = $this->detectUbigeoSource();
        if ($source !== null) {
            return DB::table($source['table'])
                ->where(function ($sub) use ($q, $qLike, $source) {
                    $sub->where($source['code'], 'ILIKE', $q . '%')
                    ->orWhere($source['department'], 'ILIKE', $qLike)
                    ->orWhere($source['province'], 'ILIKE', $qLike)
                    ->orWhere($source['district'], 'ILIKE', $qLike);
                })
                ->orderBy($source['code'])
                ->limit($limit)
                ->get([
                    DB::raw($source['code'] . ' as ubigeo'),
                    DB::raw("TRIM(COALESCE(" . $source['district'] . ",'') || '|' || COALESCE(" . $source['province'] . ",'') || '|' || COALESCE(" . $source['department'] . ",'')) as label"),
                    DB::raw($source['department'] . ' as department'),
                    DB::raw($source['province'] . ' as province'),
                    DB::raw($source['district'] . ' as district'),
                ])
                ->values()
                ->all();
        }

        return [];
    }

    public function prefillFromCommercialDocument(int $companyId, int $documentId): array
    {
        $doc = DB::table('sales.commercial_documents as d')
            ->leftJoin('sales.customers as c', 'c.id', '=', 'd.customer_id')
            ->leftJoin('sales.customer_types as ct', 'ct.id', '=', 'c.customer_type_id')
            ->where('d.company_id', $companyId)
            ->where('d.id', $documentId)
            ->select([
                'd.id',
                'd.branch_id',
                'd.document_kind',
                'd.series',
                'd.number',
                'd.issue_at',
                'd.metadata',
                'c.doc_number as customer_doc_number',
                'c.legal_name as customer_legal_name',
                'c.first_name as customer_first_name',
                'c.last_name as customer_last_name',
                'c.address as customer_address',
                DB::raw("COALESCE(NULLIF(TRIM(CAST(ct.sunat_code as text)), ''), '0') as customer_doc_type"),
            ])
            ->first();

        if (!$doc) {
            throw new TaxBridgeException('Comprobante comercial no encontrado', 404);
        }

        $rawItems = DB::table('sales.commercial_document_items')
            ->where('document_id', (int) $doc->id)
            ->orderBy('line_no')
            ->get(['description', 'qty', 'metadata'])
            ->map(function ($item) {
                $meta = json_decode((string) ($item->metadata ?? '{}'), true);
                $meta = is_array($meta) ? $meta : [];

                $description = trim((string) ($item->description ?? ''));
                if ($description === '') {
                    $description = trim((string) (
                        $meta['description']
                        ?? $meta['descripcion']
                        ?? $meta['product_name']
                        ?? $meta['name']
                        ?? $meta['producto']
                        ?? ''
                    ));
                }

                return [
                    'code' => (string) ($meta['sku'] ?? $meta['code'] ?? ''),
                    'description' => $description,
                    'qty' => (float) ($item->qty ?? 0),
                    'unit' => (string) ($meta['unit'] ?? 'NIU'),
                ];
            })
            ->values()
            ->all();

        $customerName = trim((string) ($doc->customer_legal_name ?? ''));
        if ($customerName === '') {
            $customerName = trim((string) ($doc->customer_first_name ?? '') . ' ' . (string) ($doc->customer_last_name ?? ''));
        }

        return [
            'related_document' => [
                'id' => (int) $doc->id,
                'document_kind' => (string) $doc->document_kind,
                'series' => (string) $doc->series,
                'number' => (int) $doc->number,
                'issue_at' => (string) $doc->issue_at,
            ],
            'draft' => [
                'branch_id' => $doc->branch_id !== null ? (int) $doc->branch_id : null,
                'guide_type' => 'REMITENTE',
                'issue_date' => date('Y-m-d'),
                'transfer_date' => date('Y-m-d'),
                'motivo_traslado' => '01',
                'transport_mode_code' => '02',
                'destinatario' => [
                    'doc_type' => (string) ($doc->customer_doc_type ?? '0'),
                    'doc_number' => (string) ($doc->customer_doc_number ?? ''),
                    'name' => $customerName,
                    'address' => (string) ($doc->customer_address ?? ''),
                ],
                'items' => $rawItems,
                'related_document_id' => (int) $doc->id,
            ],
        ];
    }

    public function prefillFromCommercialDocumentRef(int $companyId, string $series, int $number, ?string $documentKind = null): array
    {
        $query = DB::table('sales.commercial_documents')
            ->where('company_id', $companyId)
            ->where('series', strtoupper(trim($series)))
            ->where('number', $number);

        if ($documentKind !== null && trim($documentKind) !== '') {
            $query->where('document_kind', strtoupper(trim($documentKind)));
        }

        $docId = (int) ($query->value('id') ?? 0);
        if ($docId <= 0) {
            throw new TaxBridgeException('No se encontro comprobante con esa serie y numero', 404);
        }

        return $this->prefillFromCommercialDocument($companyId, $docId);
    }

    public function list(int $companyId, array $filters, int $page, int $perPage): array
    {
        $query = DB::table('sales.gre_guides as gg')
            ->where('gg.company_id', $companyId)
            ->orderByDesc('gg.issue_date')
            ->orderByDesc('gg.id');

        if (!empty($filters['status'])) {
            $query->where('gg.status', strtoupper((string) $filters['status']));
        }

        if (!empty($filters['issue_date'])) {
            $query->where('gg.issue_date', (string) $filters['issue_date']);
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $searchLike = strlen($search) <= 3 ? $search . '%' : '%' . $search . '%';
            $query->where(function ($q) use ($search, $searchLike) {
                $q->where('gg.identifier', 'ILIKE', $searchLike)
                    ->orWhere('gg.series', 'ILIKE', $searchLike)
                    ->orWhereRaw("CAST(gg.number AS TEXT) ILIKE ?", ['%' . $search . '%'])
                    ->orWhereRaw("COALESCE(gg.destinatario->>'doc_number','') ILIKE ?", ['%' . $search . '%'])
                    ->orWhereRaw("COALESCE(gg.destinatario->>'name','') ILIKE ?", ['%' . $search . '%']);
            });
        }

        $total = (clone $query)->count();
        $rows = $query
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->select(
                'gg.id',
                'gg.guide_type',
                'gg.issue_date',
                'gg.transfer_date',
                'gg.series',
                'gg.number',
                'gg.identifier',
                'gg.status',
                'gg.motivo_traslado',
                'gg.punto_partida',
                'gg.punto_llegada',
                'gg.sunat_ticket',
                'gg.sunat_cdr_code',
                'gg.sunat_cdr_desc',
                'gg.raw_response',
                DB::raw("CASE
                    WHEN gg.status = 'ACCEPTED' THEN 'ACEPTADO'
                    WHEN gg.status = 'REJECTED' THEN 'RECHAZADO'
                    WHEN COALESCE(gg.sunat_cdr_code,'') <> '' THEN
                        CASE WHEN COALESCE(NULLIF(regexp_replace(gg.sunat_cdr_code, '[^0-9]', '', 'g'), ''), '0')::int BETWEEN 2000 AND 3999 THEN 'RECHAZADO'
                             ELSE 'ACEPTADO'
                        END
                    WHEN gg.status = 'SENT' THEN 'PENDIENTE_TICKET'
                    WHEN COALESCE(gg.sunat_ticket,'') <> '' THEN 'PENDIENTE_TICKET'
                    ELSE 'SIN_ENVIO'
                 END as sunat_status"),
                DB::raw("COALESCE(jsonb_array_length(COALESCE(gg.items, '[]'::jsonb)), 0) as item_count"),
                'gg.destinatario',
                'gg.sent_at',
                'gg.cancelled_at',
                'gg.created_at',
                'gg.updated_at'
            )
            ->get();

        $rows = $rows->map(function ($row) use ($companyId) {
            $ticket = trim((string) ($row->sunat_ticket ?? ''));
            if ($ticket === '') {
                $rawResponse = is_string($row->raw_response) ? $row->raw_response : '';
                $decoded = is_string($row->raw_response) ? json_decode($row->raw_response, true) : null;
                $decoded = is_array($decoded) ? $decoded : [];
                $fallbackTicket = $this->extractBridgeTicket($decoded, $rawResponse);
                if ($fallbackTicket !== null && $fallbackTicket !== '') {
                    $row->sunat_ticket = $fallbackTicket;
                    if (strtoupper((string) ($row->sunat_status ?? '')) === 'SIN_ENVIO') {
                        $row->sunat_status = 'PENDIENTE_TICKET';
                    }

                    // Auto-heal historical rows that were sent without persisting ticket.
                    DB::table('sales.gre_guides')
                        ->where('company_id', $companyId)
                        ->where('id', (int) $row->id)
                        ->update([
                            'sunat_ticket' => $fallbackTicket,
                            'updated_at' => now(),
                        ]);
                }
            }

            // Parse destinatario JSON so frontend receives an object, not a string.
            if (isset($row->destinatario) && is_string($row->destinatario)) {
                $parsed = json_decode($row->destinatario, true);
                $row->destinatario = is_array($parsed) ? $parsed : null;
            }

            unset($row->raw_response);
            return $row;
        });

        return [
            'data' => $rows->values()->all(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) ceil($total / max(1, $perPage)),
            ],
        ];
    }

    public function show(int $companyId, int $guideId): ?array
    {
        $row = DB::table('sales.gre_guides')
            ->where('company_id', $companyId)
            ->where('id', $guideId)
            ->first();

        if (!$row) {
            return null;
        }

        return $this->normalizeGuideRow($row);
    }

    public function create(int $companyId, array $payload, int $userId): array
    {
        $this->enforceBusinessRules($payload);

        $issueDate = (string) $payload['issue_date'];
        $branchId = isset($payload['branch_id']) && $payload['branch_id'] !== null ? (int) $payload['branch_id'] : null;
        $series = strtoupper(trim((string) ($payload['series'] ?? '')));

        if ($series === '') {
            throw new TaxBridgeException('Selecciona una serie GRE configurada en Maestros > Series.', 422);
        }

        if (!$this->isValidGreSeries($companyId, $series, $branchId)) {
            throw new TaxBridgeException('La serie GRE seleccionada no esta habilitada en Maestros > Series.', 422);
        }

        $number = $this->nextNumber($companyId, $series);
        $identifier = sprintf('%s-%08d', $series, $number);

        $guideId = DB::table('sales.gre_guides')->insertGetId([
            'company_id' => $companyId,
            'branch_id' => $payload['branch_id'] ?? null,
            'guide_type' => strtoupper((string) ($payload['guide_type'] ?? 'REMITENTE')),
            'issue_date' => $issueDate,
            'transfer_date' => $payload['transfer_date'] ?? null,
            'series' => $series,
            'number' => $number,
            'identifier' => $identifier,
            'status' => self::STATUS_DRAFT,
            'notes' => $payload['notes'] ?? null,
            'motivo_traslado' => (string) ($payload['motivo_traslado'] ?? '01'),
            'transport_mode_code' => (string) ($payload['transport_mode_code'] ?? '02'),
            'weight_kg' => (float) ($payload['weight_kg'] ?? 0),
            'packages_count' => (int) ($payload['packages_count'] ?? 1),
            'punto_partida' => (string) ($payload['punto_partida'] ?? ''),
            'punto_llegada' => (string) ($payload['punto_llegada'] ?? ''),
            'partida_ubigeo' => $payload['partida_ubigeo'] ?? null,
            'llegada_ubigeo' => $payload['llegada_ubigeo'] ?? null,
            'related_document_id' => $payload['related_document_id'] ?? null,
            'transporter' => json_encode($payload['transporter'] ?? null),
            'vehicle' => json_encode($payload['vehicle'] ?? null),
            'driver' => json_encode($payload['driver'] ?? null),
            'destinatario' => json_encode($payload['destinatario'] ?? null),
            'items' => json_encode($payload['items'] ?? []),
            'created_by' => $userId,
            'updated_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $relatedDocumentId = (int) ($payload['related_document_id'] ?? 0);
        if ($relatedDocumentId > 0) {
            $this->commercialDocumentPrintCacheService->invalidateDocumentCache($relatedDocumentId);
        }

        return $this->show($companyId, (int) $guideId) ?? [];
    }

    public function update(int $companyId, int $guideId, array $payload, int $userId): array
    {
        $row = DB::table('sales.gre_guides')
            ->where('company_id', $companyId)
            ->where('id', $guideId)
            ->first();

        if (!$row) {
            throw new TaxBridgeException('Guia GRE no encontrada', 404);
        }

        if (!in_array((string) $row->status, [self::STATUS_DRAFT, self::STATUS_ERROR, self::STATUS_REJECTED], true)) {
            throw new TaxBridgeException('Solo guias en DRAFT, ERROR o REJECTED pueden editarse', 422);
        }

        $effectivePayload = $this->buildEffectivePayloadForValidation($row, $payload);
        $this->enforceBusinessRules($effectivePayload);

        DB::table('sales.gre_guides')
            ->where('id', $guideId)
            ->where('company_id', $companyId)
            ->update([
                'guide_type' => strtoupper((string) ($payload['guide_type'] ?? $row->guide_type)),
                'issue_date' => $payload['issue_date'] ?? $row->issue_date,
                'transfer_date' => $payload['transfer_date'] ?? $row->transfer_date,
                'notes' => $payload['notes'] ?? $row->notes,
                'motivo_traslado' => (string) ($payload['motivo_traslado'] ?? $row->motivo_traslado),
                'transport_mode_code' => (string) ($payload['transport_mode_code'] ?? $row->transport_mode_code ?? '02'),
                'weight_kg' => isset($payload['weight_kg']) ? (float) $payload['weight_kg'] : $row->weight_kg,
                'packages_count' => isset($payload['packages_count']) ? (int) $payload['packages_count'] : $row->packages_count,
                'punto_partida' => (string) ($payload['punto_partida'] ?? $row->punto_partida),
                'punto_llegada' => (string) ($payload['punto_llegada'] ?? $row->punto_llegada),
                'partida_ubigeo' => array_key_exists('partida_ubigeo', $payload) ? $payload['partida_ubigeo'] : $row->partida_ubigeo,
                'llegada_ubigeo' => array_key_exists('llegada_ubigeo', $payload) ? $payload['llegada_ubigeo'] : $row->llegada_ubigeo,
                'related_document_id' => array_key_exists('related_document_id', $payload) ? $payload['related_document_id'] : $row->related_document_id,
                'transporter' => array_key_exists('transporter', $payload) ? json_encode($payload['transporter']) : $row->transporter,
                'vehicle' => array_key_exists('vehicle', $payload) ? json_encode($payload['vehicle']) : $row->vehicle,
                'driver' => array_key_exists('driver', $payload) ? json_encode($payload['driver']) : $row->driver,
                'destinatario' => array_key_exists('destinatario', $payload) ? json_encode($payload['destinatario']) : $row->destinatario,
                'items' => array_key_exists('items', $payload) ? json_encode($payload['items']) : $row->items,
                'updated_by' => $userId,
                'updated_at' => now(),
            ]);

        $previousRelatedDocumentId = (int) ($row->related_document_id ?? 0);
        $currentRelatedDocumentId = (int) ($payload['related_document_id'] ?? $row->related_document_id ?? 0);
        foreach (array_unique([$previousRelatedDocumentId, $currentRelatedDocumentId]) as $relatedDocumentId) {
            if ($relatedDocumentId > 0) {
                $this->commercialDocumentPrintCacheService->invalidateDocumentCache($relatedDocumentId);
            }
        }

        return $this->show($companyId, $guideId) ?? [];
    }

    public function send(int $companyId, int $guideId, ?int $userId = null, ?string $username = null): array
    {
        $row = DB::table('sales.gre_guides')
            ->where('company_id', $companyId)
            ->where('id', $guideId)
            ->first();

        if (!$row) {
            throw new TaxBridgeException('Guia GRE no encontrada', 404);
        }

        if (in_array((string) $row->status, [self::STATUS_CANCELLED, self::STATUS_ACCEPTED], true)) {
            throw new TaxBridgeException('La guia no se puede enviar en su estado actual', 422);
        }

        $this->enforceBusinessRules($this->buildEffectivePayloadForValidation($row, []));

        $config = $this->taxBridgeService->resolvePublicConfig($companyId, $row->branch_id !== null ? (int) $row->branch_id : null);
        if (!(bool) ($config['enabled'] ?? false)) {
            throw new TaxBridgeException('Tax bridge no habilitado', 422);
        }

        if (strtoupper((string) $row->guide_type) !== 'REMITENTE') {
            throw new TaxBridgeException('Por ahora el envio GRE solo esta habilitado para guia de remitente', 422);
        }

        $bridgeMethod = trim((string) env('TAX_BRIDGE_GRE_METHOD', 'send_guiaRemision'));
        $endpoint = $this->resolveBridgeEndpoint((string) ($config['raw_base_url'] ?? ''), $bridgeMethod);
        if ($endpoint === '') {
            throw new TaxBridgeException('No se pudo resolver endpoint GRE', 422);
        }

        $payload = $this->buildGrePayload($companyId, $row, $config);
        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payloadJson)) {
            $payloadJson = '{}';
        }

        $this->updateGuideState($companyId, $guideId, self::STATUS_SENDING, [
            'bridge_method' => $bridgeMethod,
            'bridge_endpoint' => $endpoint,
            'sent_at' => now(),
        ]);

        $requestStartedAt = microtime(true);
        try {
            $httpReq = Http::timeout((int) ($config['timeout_seconds'] ?? 30))
                ->withHeaders($this->taxBridgeService->resolvePublicRequestHeaders($endpoint))
                ->acceptJson();
            if (($config['auth_scheme'] ?? '') === 'bearer' && !empty($config['token'])) {
                $httpReq = $httpReq->withToken((string) $config['token']);
            }

            $response = $this->postBridgeGreRequest($httpReq, $endpoint, $payloadJson);

            $raw = (string) $response->body();
            $decoded = json_decode($raw, true);
            if (is_string($decoded)) {
                $nested = json_decode($decoded, true);
                if (is_array($nested)) {
                    $decoded = $nested;
                }
            }

            $status = $response->successful() ? self::STATUS_SENT : self::STATUS_ERROR;
            $label = $response->successful() ? 'Guia enviada' : 'Error de envio';
            $nullLikeBridgeResponse = $this->isBridgeNullLikeResponse($decoded, $raw);

            $bridgeRes = is_array($decoded) && isset($decoded['res']) ? (int) $decoded['res'] : null;
            $ticket = $this->extractBridgeTicket($decoded, $raw);
            $cdrCode = $this->extractBridgeCode($decoded);
            $cdrDesc = $this->extractBridgeMessage($decoded);
            if ($cdrDesc === null) {
                $cdrDesc = $this->extractBridgeMessageFromRaw($raw);
            }

            $resolvedBridgeStatus = $this->resolveGreOutcomeStatus($cdrCode, $cdrDesc);

            if ($resolvedBridgeStatus !== null) {
                if ($resolvedBridgeStatus === self::STATUS_ACCEPTED) {
                    $status = self::STATUS_ACCEPTED;
                    $label = 'Guia aceptada';
                } elseif ($resolvedBridgeStatus === self::STATUS_REJECTED) {
                    $status = self::STATUS_REJECTED;
                    $label = 'Guia rechazada';
                }
            } elseif ($response->successful() && $nullLikeBridgeResponse) {
                $status = self::STATUS_ERROR;
                $label = 'Respuesta vacia del puente';
                if ($cdrDesc === null) {
                    $cdrDesc = 'El puente no devolvio respuesta valida; requiere reenvio manual.';
                }
            } elseif ($response->successful() && $bridgeRes === 0 && $ticket === null) {
                $status = self::STATUS_ERROR;
                $label = 'Error de envio';
            } elseif ($response->successful() && $ticket !== null && $ticket !== '') {
                $status = self::STATUS_SENT;
                $label = 'Ticket generado';
            } elseif ($response->successful() && $ticket === null) {
                $status = self::STATUS_ERROR;
                $label = 'Envio sin ticket';
                if ($cdrDesc === null) {
                    $cdrDesc = 'El puente no devolvio ticket SUNAT para consultar estado';
                }
            }

            $this->updateGuideState($companyId, $guideId, $status, [
                'bridge_http_code' => $response->status(),
                'sunat_ticket' => $ticket,
                'sunat_cdr_code' => $cdrCode,
                'sunat_cdr_desc' => $cdrDesc,
                'raw_response' => json_encode(is_array($decoded) ? $decoded : ['raw' => substr($raw, 0, 2000)]),
            ]);

            if ($row->related_document_id === null && in_array($status, [self::STATUS_SENT, self::STATUS_ACCEPTED], true)) {
                $this->applyManualGuideInventoryImpact($companyId, $row, $userId);
            }

            $this->taxBridgeAuditService->logDispatch(
                $companyId,
                $row->branch_id !== null ? (int) $row->branch_id : null,
                self::AUDIT_TRIBUTARY_TYPE,
                $guideId,
                self::AUDIT_DOCUMENT_KIND,
                (string) ($row->series ?? ''),
                str_pad((string) ($row->number ?? 0), 8, '0', STR_PAD_LEFT),
                [
                    'bridge_mode' => (string) ($config['bridge_mode'] ?? 'PRODUCTION'),
                    'endpoint_url' => $endpoint,
                    'auth_scheme' => (string) ($config['auth_scheme'] ?? 'none'),
                ],
                $payloadJson,
                $raw !== '' ? $raw : null,
                $response->status(),
                round((microtime(true) - $requestStartedAt) * 1000, 2),
                [
                    'code' => $cdrCode,
                    'ticket' => $ticket,
                    'cdr_code' => $cdrCode,
                    'message' => $cdrDesc,
                ],
                [
                    'sunat_status' => $this->mapGreStatusToAuditSunatStatus($status),
                    'error_kind' => $status === self::STATUS_ERROR ? 'BRIDGE_ERROR' : null,
                    'error_message' => $status === self::STATUS_ERROR ? ($cdrDesc ?? 'Error de envio GRE') : null,
                    'user_id' => $userId,
                    'username' => $username,
                    'is_retry' => true,
                    'is_manual' => true,
                    'attempt_number' => $this->nextGreAuditAttemptNumber($companyId, $guideId),
                ]
            );

            return [
                'status' => $status,
                'label' => $label,
                'bridge_http_code' => $response->status(),
                'sunat_ticket' => $ticket,
                'sunat_cdr_code' => $cdrCode,
                'sunat_cdr_desc' => $cdrDesc,
                'response' => is_array($decoded) ? $decoded : ['raw' => substr($raw, 0, 2000)],
                'debug' => [
                    'endpoint' => $endpoint,
                    'bridge_method' => $bridgeMethod,
                    'payload' => $payload,
                ],
            ];
        } catch (\Throwable $e) {
            $this->updateGuideState($companyId, $guideId, self::STATUS_ERROR, [
                'raw_response' => json_encode(['error' => substr($e->getMessage(), 0, 500)]),
            ]);

            $this->taxBridgeAuditService->logDispatch(
                $companyId,
                $row->branch_id !== null ? (int) $row->branch_id : null,
                self::AUDIT_TRIBUTARY_TYPE,
                $guideId,
                self::AUDIT_DOCUMENT_KIND,
                (string) ($row->series ?? ''),
                str_pad((string) ($row->number ?? 0), 8, '0', STR_PAD_LEFT),
                [
                    'bridge_mode' => (string) ($config['bridge_mode'] ?? 'PRODUCTION'),
                    'endpoint_url' => $endpoint,
                    'auth_scheme' => (string) ($config['auth_scheme'] ?? 'none'),
                ],
                $payloadJson,
                null,
                null,
                round((microtime(true) - $requestStartedAt) * 1000, 2),
                [
                    'code' => null,
                    'ticket' => null,
                    'cdr_code' => null,
                    'message' => null,
                ],
                [
                    'sunat_status' => 'ERROR',
                    'error_kind' => 'EXCEPTION',
                    'error_message' => $e->getMessage(),
                    'user_id' => $userId,
                    'username' => $username,
                    'is_retry' => true,
                    'is_manual' => true,
                    'attempt_number' => $this->nextGreAuditAttemptNumber($companyId, $guideId),
                ]
            );

            throw new TaxBridgeException('No se pudo enviar la GRE: ' . $e->getMessage(), 500);
        }
    }

    public function queryTicketStatus(int $companyId, int $guideId, ?int $userId = null, ?string $username = null): array
    {
        $row = DB::table('sales.gre_guides')
            ->where('company_id', $companyId)
            ->where('id', $guideId)
            ->first();

        if (!$row) {
            throw new TaxBridgeException('Guia GRE no encontrada', 404);
        }

        $ticket = trim((string) ($row->sunat_ticket ?? ''));
        if ($ticket === '') {
            $status = strtoupper(trim((string) ($row->status ?? '')));
            if (in_array($status, [self::STATUS_SENT, self::STATUS_SENDING], true)) {
                $this->updateGuideState($companyId, $guideId, self::STATUS_ERROR, [
                    'sunat_cdr_desc' => 'Envio sin ticket SUNAT; se habilito reenvio manual.',
                ]);

                return [
                    'status' => self::STATUS_ERROR,
                    'label' => 'Envio sin ticket',
                    'bridge_http_code' => null,
                    'sunat_ticket' => null,
                    'sunat_cdr_code' => null,
                    'sunat_cdr_desc' => 'Envio sin ticket SUNAT; se habilito reenvio manual.',
                    'response' => ['message' => 'No existe ticket SUNAT para consultar. Reenviar guia.'],
                    'debug' => null,
                ];
            }

            throw new TaxBridgeException('La guia no tiene ticket SUNAT para consultar', 422);
        }

        $config = $this->taxBridgeService->resolvePublicConfig($companyId, $row->branch_id !== null ? (int) $row->branch_id : null);
        if (!(bool) ($config['enabled'] ?? false)) {
            throw new TaxBridgeException('Tax bridge no habilitado', 422);
        }

        $bridgeMethod = trim((string) env('TAX_BRIDGE_GRE_STATUS_METHOD', 'send_statusTicketGRE'));
        $endpoint = $this->resolveBridgeEndpoint((string) ($config['raw_base_url'] ?? ''), $bridgeMethod);
        if ($endpoint === '') {
            throw new TaxBridgeException('No se pudo resolver endpoint de estado GRE', 422);
        }

        $payload = [
            'empresa' => $this->buildCompanyStatusAuthBlock($companyId, $config),
            'cabecera' => [
                'ticket' => $ticket,
                'tipo_documento' => '09',
                'guia_serie' => (string) ($row->series ?? ''),
                'guia_numero' => str_pad((string) ($row->number ?? 0), 8, '0', STR_PAD_LEFT),
            ],
        ];
        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payloadJson)) {
            $payloadJson = '{}';
        }

        $httpReq = Http::timeout((int) ($config['timeout_seconds'] ?? 30))
            ->withHeaders($this->taxBridgeService->resolvePublicRequestHeaders($endpoint))
            ->acceptJson();
        if (($config['auth_scheme'] ?? '') === 'bearer' && !empty($config['token'])) {
            $httpReq = $httpReq->withToken((string) $config['token']);
        }

        $requestStartedAt = microtime(true);
        $response = $this->postBridgeGreRequest($httpReq, $endpoint, $payloadJson);
        $raw = (string) $response->body();
        $decoded = json_decode($raw, true);
        if (is_string($decoded)) {
            $nested = json_decode($decoded, true);
            if (is_array($nested)) {
                $decoded = $nested;
            }
        }

        $cdrCode = $this->extractBridgeCode($decoded) ?? '';
        $cdrDesc = $this->extractBridgeMessage($decoded) ?? '';
        $cdrLink = $this->extractBridgeField($decoded, ['link', 'reference', 'cdr_link', 'cdrReference']) ?? '';

        if ($cdrDesc === '' && $cdrLink !== '') {
            $cdrDesc = 'Referencia: ' . $cdrLink;
        }

        $status = self::STATUS_SENT;
        $label = 'Ticket en proceso';
        $resolvedBridgeStatus = $this->resolveGreOutcomeStatus($cdrCode !== '' ? $cdrCode : null, $cdrDesc !== '' ? $cdrDesc : null);
        if ($resolvedBridgeStatus !== null) {
            if ($resolvedBridgeStatus === self::STATUS_ACCEPTED) {
                $status = self::STATUS_ACCEPTED;
                $label = 'Guia aceptada';
            } elseif ($resolvedBridgeStatus === self::STATUS_REJECTED) {
                $status = self::STATUS_REJECTED;
                $label = 'Guia rechazada';
            }
        }

        $currentStatus = strtoupper(trim((string) ($row->status ?? '')));
        if ($currentStatus === self::STATUS_ACCEPTED && $status !== self::STATUS_ACCEPTED) {
            $status = self::STATUS_ACCEPTED;
            $label = 'Guia aceptada';
        }

        $this->updateGuideState($companyId, $guideId, $status, [
            'bridge_method' => $bridgeMethod,
            'bridge_endpoint' => $endpoint,
            'bridge_http_code' => $response->status(),
            'sunat_cdr_code' => $cdrCode !== '' ? $cdrCode : null,
            'sunat_cdr_desc' => $cdrDesc !== '' ? $cdrDesc : null,
            'raw_response' => json_encode(is_array($decoded) ? $decoded : ['raw' => substr($raw, 0, 2000)]),
        ]);

        $this->taxBridgeAuditService->logDispatch(
            $companyId,
            $row->branch_id !== null ? (int) $row->branch_id : null,
            self::AUDIT_TRIBUTARY_TYPE,
            $guideId,
            self::AUDIT_DOCUMENT_KIND,
            (string) ($row->series ?? ''),
            str_pad((string) ($row->number ?? 0), 8, '0', STR_PAD_LEFT),
            [
                'bridge_mode' => (string) ($config['bridge_mode'] ?? 'PRODUCTION'),
                'endpoint_url' => $endpoint,
                'auth_scheme' => (string) ($config['auth_scheme'] ?? 'none'),
            ],
            $payloadJson,
            $raw !== '' ? $raw : null,
            $response->status(),
            round((microtime(true) - $requestStartedAt) * 1000, 2),
            [
                'code' => $cdrCode !== '' ? $cdrCode : null,
                'ticket' => $ticket,
                'cdr_code' => $cdrCode !== '' ? $cdrCode : null,
                'message' => $cdrDesc !== '' ? $cdrDesc : null,
            ],
            [
                'sunat_status' => $this->mapGreStatusToAuditSunatStatus($status),
                'error_kind' => $status === self::STATUS_REJECTED ? 'SUNAT_REJECTED' : null,
                'error_message' => $status === self::STATUS_REJECTED ? ($cdrDesc !== '' ? $cdrDesc : null) : null,
                'user_id' => $userId,
                'username' => $username,
                'is_retry' => true,
                'is_manual' => true,
                'attempt_number' => $this->nextGreAuditAttemptNumber($companyId, $guideId),
            ]
        );

        return [
            'status' => $status,
            'label' => $label,
            'bridge_http_code' => $response->status(),
            'sunat_ticket' => $ticket,
            'sunat_cdr_code' => $cdrCode !== '' ? $cdrCode : null,
            'sunat_cdr_desc' => $cdrDesc !== '' ? $cdrDesc : null,
            'response' => is_array($decoded) ? $decoded : ['raw' => substr($raw, 0, 2000)],
            'debug' => [
                'endpoint' => $endpoint,
                'bridge_method' => $bridgeMethod,
                'payload' => $payload,
            ],
        ];
    }

    private function nextGreAuditAttemptNumber(int $companyId, int $guideId): int
    {
        if (!$this->tableExists('sales.tax_bridge_audit_logs')) {
            return 1;
        }

        $last = DB::table('sales.tax_bridge_audit_logs')
            ->where('company_id', $companyId)
            ->where('document_id', $guideId)
            ->where('document_kind', self::AUDIT_DOCUMENT_KIND)
            ->where('tributary_type', self::AUDIT_TRIBUTARY_TYPE)
            ->max('attempt_number');

        return max(1, (int) $last + 1);
    }

    private function mapGreStatusToAuditSunatStatus(string $status): string
    {
        $normalized = strtoupper(trim($status));

        return match ($normalized) {
            self::STATUS_ACCEPTED => 'ACCEPTED',
            self::STATUS_REJECTED => 'REJECTED',
            self::STATUS_SENT, self::STATUS_SENDING => 'PENDING_CONFIRMATION',
            self::STATUS_ERROR => 'ERROR',
            default => 'UNKNOWN',
        };
    }

    private function buildCompanyStatusAuthBlock(int $companyId, array $config): array
    {
        $empresa = $this->buildCompanyAuthBlock($companyId, $config);
        $empresa['client_id'] = (string) (($config['client_id'] ?? '') !== ''
            ? $config['client_id']
            : env('TAX_BRIDGE_GRE_CLIENT_ID', '70bae3cc-53cc-49c5-a69e-d2d6d1090e93'));
        $empresa['client_secret'] = (string) (($config['client_secret'] ?? '') !== ''
            ? $config['client_secret']
            : env('TAX_BRIDGE_GRE_CLIENT_SECRET', 'd3zcun+948VLlHWCm9djig=='));

        return $empresa;
    }

    private function extractBridgeTicket($decoded, string $raw): ?string
    {
        $ticket = $this->extractBridgeField($decoded, ['ticket', 'Ticket', 'nroTicket', 'idTicket']);
        if ($ticket !== null) {
            return $this->normalizeSunatTicketValue($ticket);
        }

        if ($raw !== '' && preg_match('/\b([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})\b/i', $raw, $m) === 1) {
            return $this->normalizeSunatTicketValue((string) $m[1]);
        }

        if (is_array($decoded)) {
            $msg = $this->extractBridgeMessage($decoded) ?? '';
            if ($msg !== '' && preg_match('/ticket[^A-Za-z0-9]*([A-Za-z0-9\-]{10,})/i', $msg, $m) === 1) {
                return $this->normalizeSunatTicketValue((string) $m[1]);
            }
        }

        return null;
    }

    public function recoverStuckSendingGuides(?int $companyId = null, int $olderThanMinutes = 10, int $limit = 500, bool $dryRun = false): array
    {
        $olderThanMinutes = max(1, min(180, $olderThanMinutes));
        $limit = max(1, min(5000, $limit));

        $threshold = now()->subMinutes($olderThanMinutes);
        $query = DB::table('sales.gre_guides')
            ->whereRaw("UPPER(COALESCE(status, '')) = ?", [self::STATUS_SENDING])
            ->where('updated_at', '<=', $threshold)
            ->orderBy('updated_at')
            ->limit($limit);

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        $rows = $query
            ->get(['id', 'company_id', 'identifier', 'updated_at'])
            ->map(static function ($row): array {
                return [
                    'guide_id' => (int) $row->id,
                    'company_id' => (int) $row->company_id,
                    'identifier' => (string) ($row->identifier ?? ''),
                    'updated_at' => (string) ($row->updated_at ?? ''),
                ];
            })
            ->values()
            ->all();

        $affected = 0;
        if (!$dryRun && !empty($rows)) {
            $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['guide_id'], $rows)));
            $affected = DB::table('sales.gre_guides')
                ->whereIn('id', $ids)
                ->update([
                    'status' => self::STATUS_ERROR,
                    'sunat_cdr_desc' => 'SENDING estatico reparado automaticamente; requiere reenvio manual.',
                    'updated_at' => now(),
                ]);
        }

        return [
            'found' => count($rows),
            'affected' => (int) $affected,
            'dry_run' => $dryRun,
            'company_id' => $companyId,
            'guides' => $rows,
        ];
    }

    private function normalizeSunatTicketValue($value): ?string
    {
        $ticket = trim((string) ($value ?? ''));
        if ($ticket === '') {
            return null;
        }

        $normalized = strtoupper($ticket);
        if (in_array($normalized, ['NULL', 'NONE', 'N/A', 'NA', '-', 'S/T', 'SIN TICKET'], true)) {
            return null;
        }

        return $ticket;
    }

    private function isBridgeNullLikeResponse($decoded, string $raw): bool
    {
        $trimmedRaw = strtolower(trim($raw));
        if ($decoded === null) {
            return $trimmedRaw === '' || $trimmedRaw === 'null' || $trimmedRaw === '"null"';
        }

        if ($trimmedRaw === 'null' || $trimmedRaw === '"null"') {
            return true;
        }

        if (is_array($decoded) && empty($decoded) && $trimmedRaw === '') {
            return true;
        }

        return false;
    }

    private function shouldRetryGreAsRawJson($response, string $raw): bool
    {
        if (!$response || !method_exists($response, 'status')) {
            return false;
        }

        $decoded = json_decode($raw, true);
        if ($this->isBridgeNullLikeResponse($decoded, $raw)) {
            return true;
        }

        $status = (int) $response->status();
        if ($status < 500) {
            return false;
        }

        return false;
    }

    private function postBridgeGreRequest($httpReq, string $endpoint, string $payloadJson)
    {
        // Use the exact same transport strategy as Sales:
        // application/x-www-form-urlencoded with datosJSON.
        \Log::debug('[BRIDGE-GRE] Sending as form-data (sales-compatible)', [
            'endpoint' => $endpoint,
            'content_type' => 'application/x-www-form-urlencoded',
            'payload_json' => $payloadJson,
        ]);

        $response = $httpReq->asForm()->post($endpoint, ['datosJSON' => $payloadJson]);
        $raw = (string) $response->body();

        \Log::debug('[BRIDGE-GRE] Response from form-data', [
            'status_code' => $response->status(),
            'body_length' => strlen($raw),
            'body_first_200' => mb_substr($raw, 0, 200),
        ]);

        \Log::debug('[BRIDGE-GRE-DEBUG] Response headers received', [
            'headers' => $response->headers(),
            'full_body' => mb_substr($raw, 0, 5000),
            'encoding' => mb_detect_encoding($raw),
        ]);

        return $response;
    }

    private function extractBridgeMessageFromRaw(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $plain = trim(preg_replace('/\s+/', ' ', strip_tags($trimmed)) ?? '');
        if ($plain === '') {
            return null;
        }

        return mb_substr($plain, 0, 400);
    }

    private function extractBridgeCode($decoded): ?string
    {
        return $this->extractBridgeField($decoded, ['codRespuesta', 'code', 'errorCode', 'cdr_code']);
    }

    private function extractBridgeMessage($decoded): ?string
    {
        return $this->extractBridgeField($decoded, ['desRespuesta', 'msg', 'errorMessage', 'cdr_desc', 'message']);
    }

    private function extractBridgeField($value, array $keys): ?string
    {
        if (!is_array($value)) {
            return null;
        }

        foreach ($keys as $key) {
            if (array_key_exists($key, $value)) {
                $candidate = trim((string) ($value[$key] ?? ''));
                if ($candidate !== '') {
                    return $candidate;
                }
            }
        }

        foreach ($value as $child) {
            if (is_array($child)) {
                $nested = $this->extractBridgeField($child, $keys);
                if ($nested !== null && $nested !== '') {
                    return $nested;
                }
            }
        }

        return null;
    }

    public function cancel(int $companyId, int $guideId, string $reason, int $userId): array
    {
        $row = DB::table('sales.gre_guides')
            ->where('company_id', $companyId)
            ->where('id', $guideId)
            ->first();

        if (!$row) {
            throw new TaxBridgeException('Guia GRE no encontrada', 404);
        }

        if ((string) $row->status === self::STATUS_CANCELLED) {
            throw new TaxBridgeException('La guia ya esta anulada', 422);
        }

        $this->updateGuideState($companyId, $guideId, self::STATUS_CANCELLED, [
            'cancelled_at' => now(),
            'cancelled_reason' => $reason,
            'updated_by' => $userId,
        ]);

        $relatedDocumentId = (int) ($row->related_document_id ?? 0);
        if ($relatedDocumentId > 0) {
            $this->commercialDocumentPrintCacheService->invalidateDocumentCache($relatedDocumentId);
        }

        if ($row->related_document_id === null) {
            $this->reverseManualGuideInventoryImpact($companyId, (int) $guideId, $userId);
        }

        return $this->show($companyId, $guideId) ?? [];
    }

    private function applyManualGuideInventoryImpact(int $companyId, object $guideRow, ?int $userId = null): void
    {
        if (!$this->tableExists('inventory.inventory_ledger') || !$this->tableExists('inventory.products') || !$this->tableExists('inventory.warehouses')) {
            return;
        }

        $guideId = (int) ($guideRow->id ?? 0);
        if ($guideId <= 0) {
            return;
        }

        $alreadyApplied = DB::table('inventory.inventory_ledger')
            ->where('company_id', $companyId)
            ->where('ref_type', self::INVENTORY_REF_TYPE_GRE_GUIDE)
            ->where('ref_id', $guideId)
            ->exists();

        if ($alreadyApplied) {
            return;
        }

        $warehouseId = $this->resolveWarehouseIdForGuide($companyId, isset($guideRow->branch_id) ? (int) $guideRow->branch_id : null);
        if ($warehouseId === null) {
            return;
        }

        $allowNegativeStock = $this->resolveAllowNegativeStock($companyId);
        $items = $this->decodeGuideItems($guideRow->items ?? null);
        $movedAt = (string) (($guideRow->issue_date ?? '') !== '' ? $guideRow->issue_date : now());
        $identifier = trim((string) ($guideRow->identifier ?? ('GRE #' . $guideId)));

        foreach ($items as $index => $item) {
            $qty = round((float) ($item['qty'] ?? 0), 8);
            if ($qty <= 0) {
                continue;
            }

            $product = $this->resolveInventoryProductForGuideItem($companyId, $item);
            if ($product === null) {
                continue;
            }

            if (!$allowNegativeStock) {
                $available = $this->resolveCurrentWarehouseStock($companyId, $warehouseId, (int) $product->id);
                if ($available < $qty) {
                    continue;
                }
            }

            DB::table('inventory.inventory_ledger')->insert([
                'company_id' => $companyId,
                'warehouse_id' => $warehouseId,
                'product_id' => (int) $product->id,
                'lot_id' => null,
                'movement_type' => 'OUT',
                'quantity' => $qty,
                'unit_cost' => (float) ($product->cost_price ?? 0),
                'ref_type' => self::INVENTORY_REF_TYPE_GRE_GUIDE,
                'ref_id' => $guideId,
                'notes' => sprintf('Salida por guia manual %s (item %d)', $identifier, $index + 1),
                'moved_at' => $movedAt,
                'created_by' => $userId,
            ]);
        }
    }

    private function updateGuideState(int $companyId, int $guideId, string $status, array $extraUpdates = []): void
    {
        $normalizedStatus = strtoupper(trim($status));
        if (!in_array($normalizedStatus, self::ALLOWED_GUIDE_STATUSES, true)) {
            throw new TaxBridgeException('Estado GRE invalido: ' . $status, 422);
        }

        $payload = array_merge($extraUpdates, [
            'status' => $normalizedStatus,
            'updated_at' => now(),
        ]);

        DB::table('sales.gre_guides')
            ->where('id', $guideId)
            ->where('company_id', $companyId)
            ->update($payload);
    }

    private function reverseManualGuideInventoryImpact(int $companyId, int $guideId, int $userId): void
    {
        if (!$this->tableExists('inventory.inventory_ledger')) {
            return;
        }

        $rows = DB::table('inventory.inventory_ledger')
            ->where('company_id', $companyId)
            ->where('ref_type', self::INVENTORY_REF_TYPE_GRE_GUIDE)
            ->where('ref_id', $guideId)
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $qty = round((float) ($row->quantity ?? 0), 8);
            if ($qty <= 0) {
                continue;
            }

            DB::table('inventory.inventory_ledger')->insert([
                'company_id' => $companyId,
                'warehouse_id' => $row->warehouse_id !== null ? (int) $row->warehouse_id : null,
                'product_id' => $row->product_id !== null ? (int) $row->product_id : null,
                'lot_id' => null,
                'movement_type' => 'IN',
                'quantity' => $qty,
                'unit_cost' => (float) ($row->unit_cost ?? 0),
                'ref_type' => self::INVENTORY_REF_TYPE_GRE_GUIDE_CANCEL,
                'ref_id' => $guideId,
                'notes' => 'Reversa por anulacion de guia manual #' . $guideId,
                'moved_at' => now(),
                'created_by' => $userId,
            ]);
        }
    }

    private function decodeGuideItems($rawItems): array
    {
        if (is_array($rawItems)) {
            return $rawItems;
        }

        if (is_string($rawItems) && trim($rawItems) !== '') {
            $decoded = json_decode($rawItems, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function resolveWarehouseIdForGuide(int $companyId, ?int $branchId): ?int
    {
        $query = DB::table('inventory.warehouses')
            ->where('company_id', $companyId)
            ->where('status', 1)
            ->orderBy('id');

        if ($branchId !== null) {
            $warehouse = (clone $query)
                ->where('branch_id', $branchId)
                ->select('id')
                ->first();

            if ($warehouse && isset($warehouse->id)) {
                return (int) $warehouse->id;
            }
        }

        $fallback = $query->select('id')->first();
        return $fallback && isset($fallback->id) ? (int) $fallback->id : null;
    }

    private function resolveAllowNegativeStock(int $companyId): bool
    {
        if (!$this->tableExists('inventory.inventory_settings')) {
            return false;
        }

        $allow = DB::table('inventory.inventory_settings')
            ->where('company_id', $companyId)
            ->value('allow_negative_stock');

        return (bool) $allow;
    }

    private function resolveCurrentWarehouseStock(int $companyId, int $warehouseId, int $productId): float
    {
        $inQty = (float) (DB::table('inventory.inventory_ledger')
            ->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('movement_type', 'IN')
            ->sum('quantity') ?? 0);

        $outQty = (float) (DB::table('inventory.inventory_ledger')
            ->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('movement_type', 'OUT')
            ->sum('quantity') ?? 0);

        return round($inQty - $outQty, 8);
    }

    private function resolveInventoryProductForGuideItem(int $companyId, array $item): ?\App\Application\DTOs\Sales\SalesInventoryProductGuideDTO
    {
        $code = strtoupper(trim((string) ($item['code'] ?? '')));
        $description = strtoupper(trim((string) ($item['description'] ?? '')));

        $baseQuery = DB::table('inventory.products')
            ->where('company_id', $companyId)
            ->where('status', 1)
            ->where('is_stockable', true)
            ->whereNull('deleted_at');

        if ($code !== '') {
            $byCode = (clone $baseQuery)
                ->where(function ($q) use ($code) {
                    $q->whereRaw("UPPER(TRIM(COALESCE(sku, ''))) = ?", [$code])
                        ->orWhereRaw("UPPER(TRIM(COALESCE(barcode, ''))) = ?", [$code]);
                })
                ->select('id', 'cost_price', 'name')
                ->first();

            if ($byCode) {
                return \App\Application\DTOs\Sales\SalesInventoryProductGuideDTO::fromRow($byCode);
            }
        }

        if ($description === '') {
            return null;
        }

        $matches = (clone $baseQuery)
            ->whereRaw("UPPER(TRIM(COALESCE(name, ''))) = ?", [$description])
            ->select('id', 'cost_price', 'name')
            ->limit(2)
            ->get();

        if ($matches->count() === 1) {
            return \App\Application\DTOs\Sales\SalesInventoryProductGuideDTO::fromRow($matches->first());
        }

        return null;
    }

    public function printableHtml(int $companyId, int $guideId, string $format = 'a4'): string
    {
        $guide = $this->show($companyId, $guideId);
        if (!$guide) {
            throw new TaxBridgeException('Guia GRE no encontrada', 404);
        }

        // Company data
        $company        = \DB::table('core.companies')->where('id', $companyId)->first(['tax_id', 'legal_name', 'trade_name', 'address']);
        $companySettings = \DB::table('core.company_settings')->where('company_id', $companyId)->first(['address', 'logo_path', 'extra_data']);
        $companyRuc     = htmlspecialchars((string) ($company->tax_id ?? ''), ENT_QUOTES, 'UTF-8');
        $companyName    = htmlspecialchars((string) ($company->legal_name ?? 'EMPRESA'), ENT_QUOTES, 'UTF-8');
        $companyTrade   = htmlspecialchars((string) ($company->trade_name ?? ''), ENT_QUOTES, 'UTF-8');
        $companyAddress = htmlspecialchars((string) (($companySettings->address ?? '') ?: ($company->address ?? '')), ENT_QUOTES, 'UTF-8');

        $logoPath = trim((string) ($companySettings->logo_path ?? ''));
        $logoUrl = '';

        $companyExtraData = json_decode((string) ($companySettings->extra_data ?? '{}'), true);
        if (is_array($companyExtraData)) {
            $companyLogoDataUri = trim((string) ($companyExtraData['company_logo_data_uri'] ?? ''));
            if ($companyLogoDataUri !== '' && str_starts_with(strtolower($companyLogoDataUri), 'data:image/')) {
                $logoUrl = $companyLogoDataUri;
            }
        }

        if ($logoUrl === '') {
            $logoUrl = $this->resolveCompanyLogoUrl($logoPath);
        }
        $logoHtmlA4 = $logoUrl !== ''
            ? '<img src="' . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . '" alt="Logo empresa" class="brand-logo" />'
            : '';
        $logoHtmlTicket = $logoUrl !== ''
            ? '<img src="' . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . '" alt="Logo" class="header-logo" />'
            : '';

        $items        = $guide['items'] ?? [];
        $rawIdentifier = trim((string) ($guide['identifier'] ?? ''));
        if ($rawIdentifier === '') {
            $seriesForIdentifier = trim((string) ($guide['series'] ?? ''));
            $numberForIdentifier = (int) ($guide['number'] ?? 0);
            if ($seriesForIdentifier !== '' && $numberForIdentifier > 0) {
                $rawIdentifier = sprintf('%s-%08d', $seriesForIdentifier, $numberForIdentifier);
            }
        }
        $identifier   = htmlspecialchars($rawIdentifier, ENT_QUOTES, 'UTF-8');
        $issueDateText = htmlspecialchars($this->formatIssueDateTimeForPrint($guide), ENT_QUOTES, 'UTF-8');
        $transferDate = htmlspecialchars((string) ($guide['transfer_date'] ?? $guide['issue_date'] ?? ''), ENT_QUOTES, 'UTF-8');
        $destName     = htmlspecialchars((string) (($guide['destinatario']['name'] ?? '') ?: '-'), ENT_QUOTES, 'UTF-8');
        $destDoc      = htmlspecialchars((string) (($guide['destinatario']['doc_number'] ?? '') ?: '-'), ENT_QUOTES, 'UTF-8');
        $destAddress  = htmlspecialchars((string) (($guide['destinatario']['address'] ?? '') ?: '-'), ENT_QUOTES, 'UTF-8');
        $partida      = htmlspecialchars((string) ($guide['punto_partida'] ?? '-'), ENT_QUOTES, 'UTF-8');
        $llegada      = htmlspecialchars((string) ($guide['punto_llegada'] ?? '-'), ENT_QUOTES, 'UTF-8');
        $ticket       = htmlspecialchars((string) ($guide['sunat_ticket'] ?? ''), ENT_QUOTES, 'UTF-8');
        $cdrCode      = htmlspecialchars((string) ($guide['sunat_cdr_code'] ?? ''), ENT_QUOTES, 'UTF-8');
        $cdrDesc      = htmlspecialchars((string) ($guide['sunat_cdr_desc'] ?? ''), ENT_QUOTES, 'UTF-8');
        $sunatLinkRaw = $this->resolveGreSunatConstancyLink(
            is_array($guide['raw_response'] ?? null) ? $guide['raw_response'] : [],
            (string) ($guide['sunat_cdr_desc'] ?? '')
        );
        $sunatLink = htmlspecialchars($sunatLinkRaw, ENT_QUOTES, 'UTF-8');
        $sunatQr = $sunatLinkRaw !== ''
            ? htmlspecialchars('https://api.qrserver.com/v1/create-qr-code/?size=180x180&data=' . urlencode($sunatLinkRaw), ENT_QUOTES, 'UTF-8')
            : '';
        $weightKg     = number_format((float) ($guide['weight_kg'] ?? 0), 3);
        $packages     = (int) ($guide['packages_count'] ?? 0);
        $motivoCodigo = (string) ($guide['motivo_traslado'] ?? '');
        $motivoDesc   = $this->resolveTransferReasonDescription($motivoCodigo);
        $motivo       = htmlspecialchars(
            $motivoCodigo !== '' ? "{$motivoCodigo} - {$motivoDesc}" : '',
            ENT_QUOTES,
            'UTF-8'
        );
        $guideType    = htmlspecialchars((string) ($guide['guide_type'] ?? 'REMITENTE'), ENT_QUOTES, 'UTF-8');
        $modeCode     = (string) ($guide['transport_mode_code'] ?? '02');
        $modoLabel    = $modeCode === '01' ? 'Publico' : 'Privado';
        $status       = htmlspecialchars((string) ($guide['status'] ?? ''), ENT_QUOTES, 'UTF-8');
        $relatedDocumentNumber = '-';
        $relatedDocumentId = (int) ($guide['related_document_id'] ?? 0);
        if ($relatedDocumentId > 0) {
            $relatedDocument = DB::table('sales.commercial_documents')
                ->where('company_id', $companyId)
                ->where('id', $relatedDocumentId)
                ->first(['document_kind', 'series', 'number']);

            if ($relatedDocument) {
                $relatedDocumentNumber = trim(
                    (string) ($relatedDocument->series ?? '')
                    . '-'
                    . (string) ($relatedDocument->number ?? '')
                );
            }
        }
        $relatedDocumentNumber = htmlspecialchars($relatedDocumentNumber, ENT_QUOTES, 'UTF-8');

        // Transport details
        $vehiclePlaca    = htmlspecialchars((string) (($guide['vehicle']['placa'] ?? '') ?: ''), ENT_QUOTES, 'UTF-8');
        $vehicleMarca    = htmlspecialchars(
            trim((string) (($guide['vehicle']['marca'] ?? ($guide['vehicle']['brand'] ?? '')) ?: '')),
            ENT_QUOTES,
            'UTF-8'
        );
        $vehicleLicense  = htmlspecialchars(
            trim((string) (($guide['vehicle']['license'] ?? ($guide['vehicle']['licencia'] ?? ($guide['vehicle']['vehiculo_licencia'] ?? ''))) ?: '')),
            ENT_QUOTES,
            'UTF-8'
        );
        $driverName      = htmlspecialchars((string) (($guide['driver']['name'] ?? '') ?: ''), ENT_QUOTES, 'UTF-8');
        $driverDoc       = htmlspecialchars((string) (($guide['driver']['doc_number'] ?? '') ?: ''), ENT_QUOTES, 'UTF-8');
        $driverLicense   = htmlspecialchars(
            trim((string) (($guide['driver']['license'] ?? ($guide['driver']['licencia'] ?? '')) ?: '')),
            ENT_QUOTES,
            'UTF-8'
        );
        $transporterName = htmlspecialchars((string) (($guide['transporter']['name'] ?? '') ?: ''), ENT_QUOTES, 'UTF-8');
        $transporterDoc  = htmlspecialchars((string) (($guide['transporter']['doc_number'] ?? '') ?: ''), ENT_QUOTES, 'UTF-8');

        // ── 80mm Ticket ──────────────────────────────────────────────────────────
        if ($format === 'ticket') {
            $itemRows = '';
            foreach ($items as $item) {
                $desc = htmlspecialchars((string) ($item['description'] ?? ''), ENT_QUOTES, 'UTF-8');
                $qty  = number_format((float) ($item['qty'] ?? 0), 2);
                $unit = htmlspecialchars((string) ($item['unit'] ?? ''), ENT_QUOTES, 'UTF-8');
                $code = htmlspecialchars((string) ($item['code'] ?? ''), ENT_QUOTES, 'UTF-8');
                $itemRows .= "<tr><td style=\"font-size:8px;font-weight:700\">{$desc}</td></tr>\n";
                $itemRows .= "<tr><td style=\"font-size:7px\"><div style=\"display:flex;justify-content:space-between\"><span style=\"color:#555\">{$code} {$unit}</span><span style=\"font-weight:700\">{$qty}</span></div></td></tr>\n";
            }
            if ($itemRows === '') {
                $itemRows = '<tr><td style="text-align:center;font-size:8px">Sin items</td></tr>';
            }

            $transportInfo = '';
            if ($modoLabel === 'Publico' && $transporterName !== '') {
                $transportInfo = "<div class=\"info-row\"><span class=\"info-label\">TRANSPORTISTA:</span><span class=\"info-value\">{$transporterName}</span></div>"
                    . "<div class=\"info-row\"><span class=\"info-label\">RUC:</span><span class=\"info-value\">{$transporterDoc}</span></div>";
            } elseif ($modoLabel === 'Privado') {
                if ($vehiclePlaca !== '') {
                    $transportInfo .= "<div class=\"info-row\"><span class=\"info-label\">VEHICULO:</span><span class=\"info-value\">{$vehiclePlaca}</span></div>";
                }
                if ($vehicleMarca !== '') {
                    $transportInfo .= "<div class=\"info-row\"><span class=\"info-label\">MARCA:</span><span class=\"info-value\">{$vehicleMarca}</span></div>";
                }
                if ($vehicleLicense !== '') {
                    $transportInfo .= "<div class=\"info-row\"><span class=\"info-label\">LIC. VEHICULO:</span><span class=\"info-value\">{$vehicleLicense}</span></div>";
                }
                if ($driverName !== '') {
                    $transportInfo .= "<div class=\"info-row\"><span class=\"info-label\">CONDUCTOR:</span><span class=\"info-value\">{$driverName}</span></div>"
                        . "<div class=\"info-row\"><span class=\"info-label\">DOC:</span><span class=\"info-value\">{$driverDoc}</span></div>";
                }
                if ($driverLicense !== '') {
                    $transportInfo .= "<div class=\"info-row\"><span class=\"info-label\">LICENCIA:</span><span class=\"info-value\">{$driverLicense}</span></div>";
                }
            }

            $sunatInfo = '';
            if ($sunatLink !== '') {
                $sunatInfo .= "<div style=\"font-size:7px;color:#555;word-break:break-all;margin:0.3mm 0\">SUNAT: {$sunatLink}</div>";
                if ($sunatQr !== '') {
                    $sunatInfo .= "<div style=\"text-align:center;margin-top:1mm\"><a href=\"{$sunatLink}\" target=\"_blank\" rel=\"noopener\"><img src=\"{$sunatQr}\" alt=\"QR SUNAT\" style=\"width:26mm;height:26mm;border:1px solid #111;background:#fff\" /></a></div>";
                }
            }

            return <<<HTML
<!doctype html><html>
<head>
<meta charset="utf-8">
<title>GRE {$identifier}</title>
<style>
  @media print { @page { size: 80mm auto; margin: 0; } .no-print { display: none !important; } body { margin: 0; padding: 0; } }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: 'Courier New', Courier, monospace; color: #000; font-size: 9px; line-height: 1.35; background: #fff; width: 80mm; margin: 0 auto; }
  .print-bar { background: linear-gradient(120deg, #0f172a 0%, #1e3a8a 100%); color: #fff; padding: 6px 8px; font-family: sans-serif; font-size: 12px; display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; border-radius: 8px; white-space: nowrap; }
  .print-bar .print-bar-title { font-weight: 700; letter-spacing: 0.2px; font-size: 11px; }
  .print-bar button { background: #fff; color: #0f172a; border: 1px solid #cbd5e1; padding: 4px 10px; font-size: 10px; font-weight: 700; border-radius: 8px; cursor: pointer; }
    .sheet { width: 80mm; margin: 0; padding: 2mm 3mm; }
    .header-logo { width: 18mm; height: 18mm; object-fit: contain; border: 1px solid #111; border-radius: 4px; display: block; margin: 0 auto 1mm; background: #fff; }
  .divider { border-top: 1px dashed #000; margin: 2mm 0; opacity: 0.6; }
  .c { text-align: center; }
  .b { font-weight: bold; }
  .title { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 1mm; }
  .docno { font-size: 11px; font-weight: 700; margin-bottom: 0.5mm; letter-spacing: 1px; }
  .section-title { font-weight: 700; text-transform: uppercase; font-size: 8px; margin-bottom: 1mm; border-bottom: 1px solid #000; padding-bottom: 0.5mm; }
  .info-row { display: flex; justify-content: space-between; font-size: 8px; margin: 0.3mm 0; }
  .info-label { font-weight: 600; flex: 0 0 auto; margin-right: 2mm; }
    .info-value { flex: 1; text-align: right; word-break: break-word; overflow-wrap: anywhere; }
  .items { margin-bottom: 2mm; border-top: 1px solid #000; border-bottom: 1px solid #000; padding: 1mm 0; }
  table { width: 100%; border-collapse: collapse; }
  td { padding: 0.5mm 0; font-size: 8px; }
  .footer { text-align: center; font-size: 7px; color: #555; margin-top: 2mm; border-top: 1px dashed #000; padding-top: 1mm; line-height: 1.2; }
</style>
</head>
<body>
<div class="print-bar no-print">
  <span class="print-bar-title">GRE &mdash; Ticket 80mm</span>
  <button onclick="window.print()">Imprimir</button>
</div>
<div class="sheet">
    {$logoHtmlTicket}
  <div class="c b" style="font-size:11px">{$companyName}</div>
  <div class="c" style="font-size:8px;color:#555">R.U.C. {$companyRuc}</div>
    <div class="c" style="font-size:8px;color:#555;word-break:break-word;overflow-wrap:anywhere">{$companyAddress}</div>
  <div class="divider"></div>
  <div class="c title">GUIA DE REMISION ELECTRONICA</div>
  <div class="c docno">{$identifier}</div>
  <div class="c" style="font-size:8px;color:#555">Tipo: {$guideType}</div>
  <div class="c" style="font-size:8px;color:#555">Comprobante relacionado: {$relatedDocumentNumber}</div>
  <div class="divider"></div>
  <div class="section-title">Destinatario</div>
  <div class="info-row"><span class="info-label">NOMBRE:</span><span class="info-value">{$destName}</span></div>
  <div class="info-row"><span class="info-label">DOC:</span><span class="info-value">{$destDoc}</span></div>
  <div class="divider"></div>
  <div class="section-title">Traslado</div>
    <div class="info-row"><span class="info-label">EMISION:</span><span class="info-value">{$issueDateText}</span></div>
  <div class="info-row"><span class="info-label">TRASLADO:</span><span class="info-value">{$transferDate}</span></div>
  <div class="info-row"><span class="info-label">MOTIVO:</span><span class="info-value">{$motivo}</span></div>
  <div class="info-row"><span class="info-label">MODO:</span><span class="info-value">{$modoLabel}</span></div>
  <div class="info-row"><span class="info-label">PARTIDA:</span><span class="info-value">{$partida}</span></div>
  <div class="info-row"><span class="info-label">LLEGADA:</span><span class="info-value">{$llegada}</span></div>
  {$transportInfo}
  <div class="divider"></div>
  <div class="section-title">Mercaderia</div>
  <div class="items"><table><tbody>{$itemRows}</tbody></table></div>
  <div class="info-row"><span class="info-label">PESO:</span><span class="info-value">{$weightKg} kg</span></div>
  <div class="info-row"><span class="info-label">BULTOS:</span><span class="info-value">{$packages}</span></div>
  <div class="footer">
    <div>Estado: {$status}</div>
    {$sunatInfo}
    <div class="divider" style="margin:1mm 0"></div>
    <div>Guia de Remision {$guideType}</div>
  </div>
</div>
</body></html>
HTML;
        }

        // ── A4 format ────────────────────────────────────────────────────────────
        $itemRowsA4 = '';
        foreach ($items as $idx => $item) {
            $desc = htmlspecialchars((string) ($item['description'] ?? ''), ENT_QUOTES, 'UTF-8');
            $qty  = number_format((float) ($item['qty'] ?? 0), 3);
            $code = htmlspecialchars((string) ($item['code'] ?? ''), ENT_QUOTES, 'UTF-8');
            $unit = htmlspecialchars((string) ($item['unit'] ?? ''), ENT_QUOTES, 'UTF-8');
            $no   = $idx + 1;
            $itemRowsA4 .= "<tr><td class=\"ta-c\">{$no}</td><td class=\"ta-c\">{$code}</td><td>{$desc}</td><td class=\"ta-r\">{$qty}</td><td class=\"ta-c\">{$unit}</td></tr>";
        }
        if ($itemRowsA4 === '') {
            $itemRowsA4 = "<tr><td colspan=\"5\" class=\"ta-c\">Sin items</td></tr>";
        }

        $transportRowsA4 = '';
        if ($modoLabel === 'Publico') {
            if ($transporterName !== '') {
                $transportRowsA4 = "<tr><td class=\"label\">Transportista:</td><td class=\"value\">{$transporterName} &mdash; {$transporterDoc}</td></tr>";
            }
        } else {
            if ($vehiclePlaca !== '') {
                $transportRowsA4 .= "<tr><td class=\"label\">Vehiculo (placa):</td><td class=\"value\">{$vehiclePlaca}</td></tr>";
            }
            if ($vehicleMarca !== '') {
                $transportRowsA4 .= "<tr><td class=\"label\">Vehiculo (marca):</td><td class=\"value\">{$vehicleMarca}</td></tr>";
            }
            if ($vehicleLicense !== '') {
                $transportRowsA4 .= "<tr><td class=\"label\">Licencia vehiculo:</td><td class=\"value\">{$vehicleLicense}</td></tr>";
            }
            if ($driverName !== '') {
                $transportRowsA4 .= "<tr><td class=\"label\">Conductor:</td><td class=\"value\">{$driverName} &mdash; {$driverDoc}</td></tr>";
            }
            if ($driverLicense !== '') {
                $transportRowsA4 .= "<tr><td class=\"label\">Licencia conductor:</td><td class=\"value\">{$driverLicense}</td></tr>";
            }
        }

        $sunatRowsA4 = "<tr><td class=\"label\">Estado:</td><td class=\"value\">{$status}</td></tr>";
        if ($sunatLink !== '') {
            $sunatRowsA4 .= "<tr><td class=\"label\">Consulta SUNAT:</td><td class=\"value\" style=\"word-break:break-all\">{$sunatLink}</td></tr>";
            if ($sunatQr !== '') {
                $sunatRowsA4 .= "<tr><td class=\"label\">QR SUNAT:</td><td class=\"value\"><a href=\"{$sunatLink}\" target=\"_blank\" rel=\"noopener\"><img src=\"{$sunatQr}\" alt=\"QR SUNAT\" style=\"width:120px;height:120px;border:1px solid #111;background:#fff\" /></a></td></tr>";
            }
        }

        return <<<HTML
<!doctype html><html>
<head>
<meta charset="utf-8">
<title>GRE {$identifier}</title>
<style>
    @page { size: A4 portrait; margin: 10mm; }
  * { box-sizing: border-box; }
    body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #111; }
    .print-bar { background: #111; color: #fff; padding: 8px 12px; display: flex; align-items: center; justify-content: space-between; font-size: 12px; }
    .print-bar button { background: #fff; color: #111; border: 1px solid #111; padding: 6px 10px; font-size: 12px; font-weight: 700; cursor: pointer; margin-left: 8px; }
    .sheet { width: 100%; max-width: 188mm; border: 1px solid #111; padding: 5mm; margin: 0 auto; }
    .head { width: 100%; display: table; table-layout: fixed; border-collapse: separate; border-spacing: 8px 0; }
    .head > article { display: table-cell; vertical-align: top; }
    .brand { border: 1px solid #111; padding: 8px; }
    .brand-logo { width: 74px; height: 74px; object-fit: contain; border: 1px solid #111; background: #fff; margin-bottom: 6px; }
    .brand h1 { margin: 0; font-size: 20px; letter-spacing: 0.2px; text-transform: uppercase; }
    .brand p { margin: 2px 0; font-size: 11px; color: #111; word-break: break-word; overflow-wrap: anywhere; }
    .voucher { border: 1px solid #111; padding: 8px; text-align: center; }
    .voucher .ruc { font-size: 24px; font-weight: 700; letter-spacing: 0.6px; }
    .voucher .v-title { font-size: 13px; margin-top: 6px; letter-spacing: 0.8px; text-transform: uppercase; font-weight: 700; }
    .voucher .docno { margin-top: 8px; font-size: 20px; font-weight: 700; letter-spacing: 0.6px; }
    .voucher .sub { font-size: 10px; color: #111; margin-top: 4px; }
    .party { margin-top: 8px; border: 1px solid #111; padding: 6px 8px; font-size: 12px; display: table; width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 8px 0; }
    .party > article { display: table-cell; vertical-align: top; }
  .kv { margin: 2px 0; }
    .kv b { display: inline-block; min-width: 116px; }
    .section-label { font-size: 11px; text-transform: uppercase; font-weight: 700; color: #111; border: 1px solid #111; border-bottom: none; padding: 4px 6px; margin: 8px 0 0; }
    .table-wrap { margin-top: 0; border: 1px solid #111; border-top: none; }
    table.meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; table-layout: fixed; }
    table.meta td { padding: 4px 8px; font-size: 11px; vertical-align: top; border-bottom: 1px solid #111; }
    table.meta tr:last-child td { border-bottom: none; }
    table.meta .label { width: 160px; font-weight: 700; color: #111; text-align: right; border-right: 1px solid #111; }
    table.meta .value { word-break: break-word; overflow-wrap: anywhere; }
    table.items { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.items th { background: #f1f5f9; color: #111; font-size: 11px; text-transform: uppercase; letter-spacing: 0.2px; padding: 5px 6px; border: 1px solid #111; }
    table.items td { border: 1px solid #111; font-size: 11px; padding: 5px 6px; vertical-align: top; }
  .ta-r { text-align: right; }
  .ta-c { text-align: center; }
    .obs { margin-top: 10px; border-top: 1px solid #111; padding-top: 6px; font-size: 11px; color: #111; }
  @media print { .no-print { display: none !important; } }
</style>
</head>
<body>
<section class="sheet">
  <section class="head">
    <article class="brand">
            {$logoHtmlA4}
      <h1>{$companyName}</h1>
      <p>R.U.C.: {$companyRuc}</p>
      <p>{$companyTrade}</p>
      <p>{$companyAddress}</p>
            <p>Fecha emision: {$issueDateText}</p>
    </article>
    <article class="voucher">
            <div class="ruc">RUC {$companyRuc}</div>
      <div class="v-title">Guia de Remision Electronica</div>
      <div class="docno">{$identifier}</div>
      <div class="sub">Tipo: {$guideType} | Modo: {$modoLabel}</div>
      <div class="sub">Motivo: {$motivo}</div>
    </article>
  </section>

  <section class="party">
    <article>
      <p class="kv"><b>Destinatario:</b> {$destName}</p>
      <p class="kv"><b>RUC / DNI:</b> {$destDoc}</p>
      <p class="kv"><b>Direccion:</b> {$destAddress}</p>
    </article>
    <article>
            <p class="kv"><b>Fecha Emision:</b> {$issueDateText}</p>
      <p class="kv"><b>Fecha Traslado:</b> {$transferDate}</p>
      <p class="kv"><b>Motivo:</b> {$motivo}</p>
            <p class="kv"><b>Comprobante relacionado:</b> {$relatedDocumentNumber}</p>
    </article>
  </section>

  <div class="section-label">Traslado</div>
  <table class="meta">
    <tr><td class="label">Punto partida:</td><td class="value">{$partida}</td></tr>
    <tr><td class="label">Punto llegada:</td><td class="value">{$llegada}</td></tr>
    <tr><td class="label">Peso bruto:</td><td class="value">{$weightKg} kg</td></tr>
    <tr><td class="label">N&deg; bultos:</td><td class="value">{$packages}</td></tr>
    {$transportRowsA4}
  </table>

  <div class="section-label">Mercaderia</div>
  <div class="table-wrap">
    <table class="items">
      <thead>
        <tr>
          <th style="width:36px">#</th>
          <th style="width:80px">Codigo</th>
          <th>Descripcion</th>
          <th style="width:80px;text-align:right">Cantidad</th>
          <th style="width:70px;text-align:center">Unidad</th>
        </tr>
      </thead>
      <tbody>{$itemRowsA4}</tbody>
    </table>
  </div>

  <div class="section-label">SUNAT</div>
  <table class="meta">
    {$sunatRowsA4}
  </table>

  <section class="obs">
    Documento generado electronicamente. Guia de Remision {$guideType}.
  </section>
</section>
</body></html>
HTML;
    }

    private function buildGrePayload(int $companyId, object $row, array $config): array
    {
        $items = $this->normalizeGuideItems(
            is_array(json_decode((string) ($row->items ?? '[]'), true))
                ? json_decode((string) ($row->items ?? '[]'), true)
                : []
        );

        $destinatario = json_decode((string) ($row->destinatario ?? '{}'), true);
        $destinatario = is_array($destinatario) ? $destinatario : [];

        $transporter = json_decode((string) ($row->transporter ?? '{}'), true);
        $transporter = is_array($transporter) ? $transporter : [];

        $vehicle = json_decode((string) ($row->vehicle ?? '{}'), true);
        $vehicle = is_array($vehicle) ? $vehicle : [];

        $driver = json_decode((string) ($row->driver ?? '{}'), true);
        $driver = is_array($driver) ? $driver : [];

        $empresa = $this->buildCompanyAuthBlock($companyId, $config);

        $modalidad = (string) ($row->transport_mode_code ?? '02');

        $cabecera = [
            'tipo_documento' => '09',
            'guia_serie' => (string) ($row->series ?? ''),
            // Legacy bridge accepts unpadded guide number and null ticket.
            'guia_numero' => (string) ($row->number ?? 0),
            'ticket' => null,
            'motivo_codigo' => (string) ($row->motivo_traslado ?? '01'),
            'motivo_descripcion' => mb_strtoupper($this->resolveTransferReasonDescription((string) ($row->motivo_traslado ?? '01')), 'UTF-8'),
            'modalidad_codigo' => $modalidad,
            'peso_total' => number_format((float) ($row->weight_kg ?? 0), 2, '.', ''),
            'numero_bultos' => (int) ($row->packages_count ?? 1),
            'ubigeo_partida' => (string) ($row->partida_ubigeo ?? ''),
            'partida_direccion' => (string) ($row->punto_partida ?? ''),
            'ubigeo_llegada' => (string) ($row->llegada_ubigeo ?? ''),
            'llegada_direccion' => (string) ($row->punto_llegada ?? ''),
            'destinatario_codigo' => (string) ($destinatario['doc_type'] ?? '6'),
            'destinatario_ruc' => (string) ($destinatario['doc_number'] ?? ''),
            'destinatario_razon_social' => (string) ($destinatario['name'] ?? ''),
            // Keep transporter fields in payload for bridge compatibility even in private mode.
            'transporte_codigo' => (string) ($transporter['doc_type'] ?? '6'),
            'transporte_ruc' => (string) (($transporter['doc_number'] ?? '') !== '' ? $transporter['doc_number'] : ($empresa['ruc'] ?? '')),
            'transporte_razon_social' => (string) (($transporter['name'] ?? '') !== '' ? $transporter['name'] : ($empresa['razon_social'] ?? '')),
        ];

        if ($modalidad === '02') {
            $cabecera['vehiculo_placa'] = (string) ($vehicle['placa'] ?? '');
            $cabecera['conductor_codigo'] = (string) ($driver['doc_type'] ?? '1');
            $cabecera['conductor_ruc'] = (string) ($driver['doc_number'] ?? '');
            $cabecera['conductor_licencia'] = (string) ($driver['license'] ?? ($driver['licencia'] ?? ''));
            $cabecera['conductor_razon_social'] = (string) ($driver['name'] ?? '');
        } else {
            $nroMtc = trim((string) ($transporter['nro_mtc'] ?? ($transporter['mtc'] ?? '')));
            if ($nroMtc !== '') {
                $cabecera['nro_mtc'] = $nroMtc;
            }
        }

        // Some tenants store company address metadata already truncated (with "...").
        // Bridge may reject silently when these values are malformed.
        $empresaDireccion = trim((string) ($empresa['direccion'] ?? ''));
        if ($this->isLikelyTruncatedBridgeText($empresaDireccion)) {
            $empresa['direccion'] = (string) ($cabecera['partida_direccion'] ?? $empresaDireccion);
        }

        $empresaUrbanizacion = trim((string) ($empresa['urbanizacion'] ?? ''));
        if ($this->isLikelyTruncatedBridgeText($empresaUrbanizacion)) {
            $empresa['urbanizacion'] = '';
        }

        $detalle = [];
        foreach ($items as $item) {
            $detalle[] = [
                'sunat' => '',
                'codigo' => (string) ($item['code'] ?? ''),
                'descripcion' => (string) ($item['description'] ?? ''),
                'cantidad' => (string) ($item['qty'] ?? 0),
                'unidad' => (string) ($item['unit'] ?? 'NIU'),
            ];
        }

        return [
            'empresa' => $empresa,
            'cabecera' => $cabecera,
            'detalle' => $detalle,
        ];
    }

    private function isLikelyTruncatedBridgeText(string $value): bool
    {
        $normalized = trim($value);
        if ($normalized === '') {
            return false;
        }

        return str_contains($normalized, '...') || str_ends_with($normalized, '..');
    }

    private function buildCompanyAuthBlock(int $companyId, array $config): array
    {
        $company = DB::table('core.companies as c')
            ->leftJoin('core.company_settings as cs', 'cs.company_id', '=', 'c.id')
            ->where('c.id', $companyId)
            ->select(
                'c.tax_id',
                'c.legal_name',
                'c.trade_name',
                'c.address',
                'cs.address as settings_address',
                'cs.phone as settings_phone',
                'cs.email as settings_email',
                'cs.extra_data as settings_extra_data'
            )
            ->first();

        $extraData = [];
        if (is_object($company) && isset($company->settings_extra_data)) {
            $decoded = json_decode((string) ($company->settings_extra_data ?? '{}'), true);
            if (is_array($decoded)) {
                $extraData = $decoded;
            }
        }

        $direccion = trim((string) (($company->settings_address ?? '') ?: ($company->address ?? '')));
        $pseEnabled = trim((string) ($config['envio_pse'] ?? '')) !== '';
        $bridgeUser = $pseEnabled
            ? trim((string) ($config['sol_user'] ?? ''))
            : trim((string) (($config['sunat_secondary_user'] ?? '') ?: ($config['sol_user'] ?? '')));
        $bridgePass = $pseEnabled
            ? (string) ($config['sol_pass'] ?? '')
            : (string) (($config['sunat_secondary_pass'] ?? '') !== ''
                ? $config['sunat_secondary_pass']
                : ($config['sol_pass'] ?? ''));

        return [
            'ruc' => (string) ($company->tax_id ?? ''),
            'user' => $bridgeUser,
            'pass' => $bridgePass,
            'client_id' => (string) (($config['client_id'] ?? '') !== ''
                ? $config['client_id']
                : env('TAX_BRIDGE_GRE_CLIENT_ID', '70bae3cc-53cc-49c5-a69e-d2d6d1090e93')),
            'client_secret' => (string) (($config['client_secret'] ?? '') !== ''
                ? $config['client_secret']
                : env('TAX_BRIDGE_GRE_CLIENT_SECRET', 'd3zcun+948VLlHWCm9djig==')),
            'razon_social' => (string) ($company->legal_name ?? ''),
            'nombre_comercial' => (string) ($company->trade_name ?? ''),
            'direccion' => $direccion,
            'urbanizacion' => trim((string) ($extraData['urbanizacion'] ?? '')),
            'ubigeo' => trim((string) ($extraData['ubigeo'] ?? '')),
            'departamento' => trim((string) ($extraData['departamento'] ?? '')),
            'provincia' => trim((string) ($extraData['provincia'] ?? '')),
            'distrito' => trim((string) ($extraData['distrito'] ?? '')),
        ];
    }

    private function resolveTransferReasonDescription(string $code): string
    {
        $code = trim($code);
        if ($code === '') {
            return '';
        }

        $dbValue = DB::table('sales.gre_transfer_reasons')
            ->where('code', $code)
            ->value('name');

        if (is_string($dbValue) && trim($dbValue) !== '') {
            return trim($dbValue);
        }

        $fallback = [
            '01' => 'Venta',
            '02' => 'Compra',
            '04' => 'Traslado entre establecimientos de la misma empresa',
            '08' => 'Importacion',
            '09' => 'Exportacion',
            '13' => 'Otros',
            '14' => 'Venta sujeta a confirmacion del comprador',
        ];

        return $fallback[$code] ?? $code;
    }

    private function resolveGreOutcomeStatus(?string $cdrCode, ?string $cdrDesc): ?string
    {
        $code = trim((string) ($cdrCode ?? ''));
        if ($code !== '' && ctype_digit($code)) {
            $codeInt = (int) $code;
            if ($codeInt === 0 || $codeInt >= 4000) {
                return self::STATUS_ACCEPTED;
            }
            if ($codeInt >= 2000 && $codeInt <= 3999) {
                return self::STATUS_REJECTED;
            }
        }

        $desc = mb_strtoupper(trim((string) ($cdrDesc ?? '')), 'UTF-8');
        if ($desc === '') {
            return null;
        }

        if (str_contains($desc, 'ACEPTAD') || str_contains($desc, 'APROBAD')) {
            return self::STATUS_ACCEPTED;
        }
        if (str_contains($desc, 'RECHAZ')) {
            return self::STATUS_REJECTED;
        }

        return null;
    }

    private function formatIssueDateTimeForPrint(array $guide): string
    {
        $issueDate = trim((string) ($guide['issue_date'] ?? ''));
        $createdAt = trim((string) ($guide['created_at'] ?? ''));

        try {
            if ($issueDate !== '' && $createdAt !== '') {
                $datePart = Carbon::parse($issueDate, 'America/Lima')->toDateString();
                $timePart = Carbon::parse($createdAt)->setTimezone('America/Lima')->format('H:i:s');
                return Carbon::parse($datePart . ' ' . $timePart, 'America/Lima')->format('d/m/Y H:i:s');
            }

            if ($createdAt !== '') {
                return Carbon::parse($createdAt)->setTimezone('America/Lima')->format('d/m/Y H:i:s');
            }
        } catch (\Throwable $e) {
            // Fallback below.
        }

        return $issueDate !== '' ? $issueDate : ($createdAt !== '' ? $createdAt : '-');
    }

    private function resolveCompanyLogoUrl(?string $logoPath): string
    {
        $raw = trim((string) ($logoPath ?? ''));
        if ($raw === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $raw) === 1 || str_starts_with($raw, 'data:image/')) {
            return $raw;
        }

        $normalized = ltrim(str_replace('\\', '/', $raw), '/');
        if (str_starts_with($normalized, 'storage/')) {
            $normalized = ltrim(substr($normalized, strlen('storage/')), '/');
        }
        if (str_starts_with($normalized, 'public/')) {
            $normalized = ltrim(substr($normalized, strlen('public/')), '/');
        }

        if ($normalized === '') {
            return '';
        }

        try {
            if (Storage::disk('public')->exists($normalized)) {
                $absolutePath = Storage::disk('public')->path($normalized);
                $logoBinary = @file_get_contents($absolutePath);
                if ($logoBinary !== false && $logoBinary !== '') {
                    $mimeType = $this->resolveImageMimeType($absolutePath);
                    if ($mimeType !== '') {
                        return 'data:' . $mimeType . ';base64,' . base64_encode($logoBinary);
                    }
                }
                return Storage::disk('public')->url($normalized);
            }
        } catch (\Throwable $e) {
            // Ignore and fall back.
        }

        $appUrl = rtrim((string) config('app.url', ''), '/');
        if ($appUrl !== '') {
            return $appUrl . '/storage/' . ltrim($normalized, '/');
        }

        $request = request();
        if ($request !== null) {
            return rtrim((string) $request->getSchemeAndHttpHost(), '/') . '/storage/' . ltrim($normalized, '/');
        }

        return '/storage/' . ltrim($normalized, '/');
    }

    private function resolveImageMimeType(string $path): string
    {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'bmp' => 'image/bmp',
            default => '',
        };
    }

    private function resolveBridgeEndpoint(string $rawBaseUrl, string $methodName): string
    {
        $url = trim($rawBaseUrl);
        $methodName = trim($methodName);

        if ($url === '' || $methodName === '') {
            return '';
        }

        $normalized = rtrim($url, '/');

        if (preg_match('#^(.*?/index\\.php/sunat/)([^/?\\#]+)(.*)$#i', $normalized, $m) === 1) {
            return $m[1] . $methodName . ($m[3] ?? '');
        }
        if (preg_match('#^(.*?/sunat/)([^/?\\#]+)(.*)$#i', $normalized, $m) === 1) {
            return $m[1] . $methodName . ($m[3] ?? '');
        }
        if (preg_match('#/index\\.php/sunat$#i', $normalized) === 1) {
            return $normalized . '/' . $methodName;
        }
        if (preg_match('#/sunat$#i', $normalized) === 1) {
            return $normalized . '/' . $methodName;
        }
        if (preg_match('#/index\\.php$#i', $normalized) === 1) {
            return $normalized . '/Sunat/' . $methodName;
        }

        return $normalized . '/index.php/Sunat/' . $methodName;
    }

    private function nextNumber(int $companyId, string $series): int
    {
        return (int) DB::table('sales.gre_guides')
                ->where('company_id', $companyId)
                ->where('series', $series)
                ->max('number') + 1;
    }

    private function listGreSeriesOptions(int $companyId, ?int $branchId = null): array
    {
        $aliases = self::GRE_SERIES_DOCUMENT_KIND_ALIASES;
        $aliasPlaceholders = implode(',', array_fill(0, count($aliases), '?'));

        if ($this->tableExists('sales.series_numbers')) {
            $query = DB::table('sales.series_numbers as sn')
                ->leftJoin('sales.document_kinds as dk', 'dk.id', '=', 'sn.document_kind_id')
                ->where('sn.company_id', $companyId)
                ->where('sn.is_enabled', true)
                ->whereRaw("COALESCE(NULLIF(TRIM(sn.series), ''), '') <> ''")
                ->where(function ($nested) use ($aliases, $aliasPlaceholders) {
                    $nested->whereRaw("UPPER(COALESCE(dk.code, sn.document_kind, '')) IN ($aliasPlaceholders)", $aliases)
                        ->orWhereRaw("COALESCE(NULLIF(TRIM(CAST(dk.sunat_code as text)), ''), '') = '09'");
                })
                ->selectRaw('MIN(sn.id) as id')
                ->selectRaw('UPPER(TRIM(sn.series)) as series')
                ->selectRaw("MIN(COALESCE(NULLIF(TRIM(dk.label), ''), NULLIF(TRIM(dk.code), ''), NULLIF(TRIM(sn.document_kind), ''), 'Guia de remision')) as name")
                ->groupByRaw('UPPER(TRIM(sn.series))')
                ->orderByRaw('UPPER(TRIM(sn.series))');

            if ($branchId !== null) {
                $query->where(function ($branchScope) use ($branchId) {
                    $branchScope->where('sn.branch_id', $branchId)
                        ->orWhereNull('sn.branch_id');
                });
            }

            $seriesRows = $query->get()
                ->map(function ($row) {
                    return [
                        'id' => (int) ($row->id ?? 0),
                        'series' => (string) ($row->series ?? ''),
                        'name' => (string) ($row->name ?? 'Guia de remision'),
                    ];
                })
                ->filter(function (array $row): bool {
                    return trim($row['series']) !== '';
                })
                ->values()
                ->all();

            if (!empty($seriesRows)) {
                return $seriesRows;
            }
        }

        if ($this->tableExists('core.series')) {
            return DB::table('core.series')
                ->where('company_id', $companyId)
                ->where('status', 1)
                ->whereRaw("UPPER(COALESCE(document_kind, '')) IN ($aliasPlaceholders)", $aliases)
                ->orderBy('series')
                ->get(['id', 'series', 'name'])
                ->map(function ($row) {
                    return [
                        'id' => (int) ($row->id ?? 0),
                        'series' => strtoupper(trim((string) ($row->series ?? ''))),
                        'name' => (string) ($row->name ?? 'Guia de remision'),
                    ];
                })
                ->filter(function (array $row): bool {
                    return trim($row['series']) !== '';
                })
                ->values()
                ->all();
        }

        return [];
    }

    private function isValidGreSeries(int $companyId, string $series, ?int $branchId = null): bool
    {
        $normalizedSeries = strtoupper(trim($series));
        if ($normalizedSeries === '') {
            return false;
        }

        $allowed = $this->listGreSeriesOptions($companyId, $branchId);
        foreach ($allowed as $row) {
            if ($normalizedSeries === strtoupper(trim((string) ($row['series'] ?? '')))) {
                return true;
            }
        }

        return false;
    }

    private function normalizeGuideRow(object $row): array
    {
        $decodedItems = json_decode((string) ($row->items ?? '[]'), true);

        $series = trim((string) ($row->series ?? ''));
        $number = (int) ($row->number ?? 0);
        $rawIdentifier = trim((string) ($row->identifier ?? ''));
        $resolvedIdentifier = $rawIdentifier;

        if ($resolvedIdentifier === '' && $series !== '' && $number > 0) {
            $resolvedIdentifier = sprintf('%s-%08d', $series, $number);
        }

        return [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'branch_id' => $row->branch_id !== null ? (int) $row->branch_id : null,
            'guide_type' => (string) $row->guide_type,
            'issue_date' => (string) $row->issue_date,
            'transfer_date' => $row->transfer_date !== null ? (string) $row->transfer_date : null,
            'series' => (string) $row->series,
            'number' => $number,
            'identifier' => $resolvedIdentifier,
            'status' => (string) $row->status,
            'notes' => $row->notes,
            'motivo_traslado' => (string) $row->motivo_traslado,
            'transport_mode_code' => (string) ($row->transport_mode_code ?? '02'),
            'weight_kg' => (float) $row->weight_kg,
            'packages_count' => (int) $row->packages_count,
            'partida_ubigeo' => $row->partida_ubigeo,
            'punto_partida' => (string) $row->punto_partida,
            'llegada_ubigeo' => $row->llegada_ubigeo,
            'punto_llegada' => (string) $row->punto_llegada,
            'related_document_id' => $row->related_document_id !== null ? (int) $row->related_document_id : null,
            'transporter' => json_decode((string) ($row->transporter ?? '{}'), true),
            'vehicle' => json_decode((string) ($row->vehicle ?? '{}'), true),
            'driver' => json_decode((string) ($row->driver ?? '{}'), true),
            'destinatario' => json_decode((string) ($row->destinatario ?? '{}'), true),
            'items' => $this->normalizeGuideItems(is_array($decodedItems) ? $decodedItems : []),
            'bridge_method' => $row->bridge_method,
            'bridge_endpoint' => $row->bridge_endpoint,
            'bridge_http_code' => $row->bridge_http_code !== null ? (int) $row->bridge_http_code : null,
            'sunat_ticket' => $row->sunat_ticket,
            'sunat_cdr_code' => $row->sunat_cdr_code,
            'sunat_cdr_desc' => $row->sunat_cdr_desc,
            'raw_response' => is_string($row->raw_response) ? json_decode($row->raw_response, true) : $row->raw_response,
            'sent_at' => $row->sent_at,
            'cancelled_at' => $row->cancelled_at,
            'cancelled_reason' => $row->cancelled_reason,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    private function normalizeGuideItems(array $items): array
    {
        return array_values(array_map(function ($item) {
            $row = is_array($item) ? $item : [];

            $description = trim((string) (
                $row['description']
                ?? $row['descripcion']
                ?? $row['product_name']
                ?? $row['name']
                ?? $row['producto']
                ?? ''
            ));

            return [
                'code' => trim((string) ($row['code'] ?? $row['codigo'] ?? $row['sku'] ?? '')),
                'description' => $description,
                'qty' => (float) ($row['qty'] ?? $row['cantidad'] ?? 0),
                'unit' => trim((string) ($row['unit'] ?? $row['unidad'] ?? 'NIU')),
            ];
        }, $items));
    }

    private function tableExists(string $qualifiedName): bool
    {
        if (strpos($qualifiedName, '.') === false) {
            return Schema::hasTable($qualifiedName);
        }

        [$schema, $table] = explode('.', $qualifiedName, 2);

        return DB::table('information_schema.tables')
            ->where('table_schema', $schema)
            ->where('table_name', $table)
            ->exists();
    }

    private function columnExists(string $qualifiedTable, string $column): bool
    {
        if (strpos($qualifiedTable, '.') === false) {
            return Schema::hasColumn($qualifiedTable, $column);
        }

        [$schema, $table] = explode('.', $qualifiedTable, 2);

        return DB::table('information_schema.columns')
            ->where('table_schema', $schema)
            ->where('table_name', $table)
            ->whereRaw('LOWER(column_name) = ?', [strtolower($column)])
            ->exists();
    }

    private function detectUbigeoSource(): ?array
    {
        $candidates = DB::table('information_schema.columns')
            ->select('table_schema', 'table_name', DB::raw('array_agg(lower(column_name)) as cols'))
            ->whereIn('table_schema', ['core', 'public', 'sunat'])
            ->where('table_name', 'ILIKE', '%ubigeo%')
            ->groupBy('table_schema', 'table_name')
            ->get();

        foreach ($candidates as $candidate) {
            $cols = is_string($candidate->cols)
                ? array_map(
                    static fn($value) => strtolower(trim(str_replace('"', '', $value))),
                    explode(',', trim($candidate->cols, '{}'))
                )
                : [];

            $code = $this->firstColumn($cols, ['code', 'codigo', 'ubigeo']);
            $district = $this->firstColumn($cols, ['district', 'distrito']);
            $province = $this->firstColumn($cols, ['province', 'provincia']);
            $department = $this->firstColumn($cols, ['department', 'departamento']);

            if ($code && $district && $province && $department) {
                return [
                    'table' => $candidate->table_schema . '.' . $candidate->table_name,
                    'code' => $code,
                    'district' => $district,
                    'province' => $province,
                    'department' => $department,
                ];
            }
        }

        return null;
    }

    private function firstColumn(array $columns, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $columns, true)) {
                return $candidate;
            }
        }

        return null;
    }

    private function buildEffectivePayloadForValidation(object $row, array $incoming): array
    {
        $current = [
            'guide_type' => (string) ($row->guide_type ?? 'REMITENTE'),
            'motivo_traslado' => (string) ($row->motivo_traslado ?? '01'),
            'transport_mode_code' => (string) ($row->transport_mode_code ?? '02'),
            'weight_kg' => (float) ($row->weight_kg ?? 0),
            'packages_count' => (int) ($row->packages_count ?? 0),
            'partida_ubigeo' => (string) ($row->partida_ubigeo ?? ''),
            'llegada_ubigeo' => (string) ($row->llegada_ubigeo ?? ''),
            'punto_partida' => (string) ($row->punto_partida ?? ''),
            'punto_llegada' => (string) ($row->punto_llegada ?? ''),
            'related_document_id' => $row->related_document_id ?? null,
            'destinatario' => json_decode((string) ($row->destinatario ?? '{}'), true) ?: [],
            'transporter' => json_decode((string) ($row->transporter ?? '{}'), true) ?: [],
            'vehicle' => json_decode((string) ($row->vehicle ?? '{}'), true) ?: [],
            'driver' => json_decode((string) ($row->driver ?? '{}'), true) ?: [],
            'items' => json_decode((string) ($row->items ?? '[]'), true) ?: [],
        ];

        return array_replace_recursive($current, $incoming);
    }

    private function enforceBusinessRules(array $payload): void
    {
        $guideType = strtoupper(trim((string) ($payload['guide_type'] ?? '')));
        if (!in_array($guideType, ['REMITENTE', 'TRANSPORTISTA'], true)) {
            throw new TaxBridgeException('Tipo de guia invalido', 422);
        }

        $motivo = trim((string) ($payload['motivo_traslado'] ?? ''));
        if ($motivo === '') {
            throw new TaxBridgeException('Motivo de traslado es obligatorio', 422);
        }

        $transportMode = trim((string) ($payload['transport_mode_code'] ?? ''));
        if (!in_array($transportMode, ['01', '02'], true)) {
            throw new TaxBridgeException('Tipo de transporte invalido (01 publico / 02 privado)', 422);
        }

        $partidaUbigeo = trim((string) ($payload['partida_ubigeo'] ?? ''));
        $llegadaUbigeo = trim((string) ($payload['llegada_ubigeo'] ?? ''));
        if ($partidaUbigeo === '' || preg_match('/^\d{6}$/', $partidaUbigeo) !== 1) {
            throw new TaxBridgeException('Ubigeo de partida invalido (debe tener 6 digitos)', 422);
        }
        if ($llegadaUbigeo === '' || preg_match('/^\d{6}$/', $llegadaUbigeo) !== 1) {
            throw new TaxBridgeException('Ubigeo de llegada invalido (debe tener 6 digitos)', 422);
        }

        if (trim((string) ($payload['punto_partida'] ?? '')) === '' || trim((string) ($payload['punto_llegada'] ?? '')) === '') {
            throw new TaxBridgeException('Puntos de partida y llegada son obligatorios', 422);
        }

        $weightRaw = $payload['weight_kg'] ?? 0;
        $weight = (float) $weightRaw;
        $packages = (int) ($payload['packages_count'] ?? 0);
        if ($weight <= 0) {
            throw new TaxBridgeException('Peso bruto debe ser mayor a 0', 422);
        }
        if (!is_numeric((string) $weightRaw) || abs($weight - round($weight, 3)) > 0.0000001) {
            throw new TaxBridgeException('Peso bruto debe ser numerico y tener maximo 3 decimales', 422);
        }
        if ($packages <= 0) {
            throw new TaxBridgeException('Numero de bultos debe ser mayor a 0', 422);
        }

        $dest = is_array($payload['destinatario'] ?? null) ? $payload['destinatario'] : [];
        if (trim((string) ($dest['doc_type'] ?? '')) === '' || trim((string) ($dest['doc_number'] ?? '')) === '' || trim((string) ($dest['name'] ?? '')) === '') {
            throw new TaxBridgeException('Destinatario requiere tipo de documento, numero y razon social/nombre', 422);
        }

        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if (count($items) === 0) {
            throw new TaxBridgeException('Debe incluir al menos un item en la guia', 422);
        }

        foreach ($items as $index => $item) {
            $description = trim((string) ($item['description'] ?? ''));
            $qty = (float) ($item['qty'] ?? 0);
            if ($description === '' || $qty <= 0) {
                throw new TaxBridgeException('Item ' . ($index + 1) . ' invalido: descripcion y cantidad son obligatorias', 422);
            }
        }

        if (in_array($motivo, ['01', '02', '14'], true)) {
            $relatedDocumentId = (int) ($payload['related_document_id'] ?? 0);
            if ($relatedDocumentId <= 0) {
                throw new TaxBridgeException('Para este motivo se requiere comprobante relacionado', 422);
            }
        }

        if ($transportMode === '01') {
            $transporter = is_array($payload['transporter'] ?? null) ? $payload['transporter'] : [];
            if (trim((string) ($transporter['doc_type'] ?? '')) === '' || trim((string) ($transporter['doc_number'] ?? '')) === '' || trim((string) ($transporter['name'] ?? '')) === '') {
                throw new TaxBridgeException('Transporte publico requiere tipo y datos de transportista', 422);
            }
        }

        if ($transportMode === '02') {
            $vehicle = is_array($payload['vehicle'] ?? null) ? $payload['vehicle'] : [];
            $driver = is_array($payload['driver'] ?? null) ? $payload['driver'] : [];
            $driverLicense = trim((string) ($driver['license'] ?? ($driver['licencia'] ?? '')));
            if (trim((string) ($vehicle['placa'] ?? '')) === '') {
                throw new TaxBridgeException('Transporte privado requiere placa de vehiculo', 422);
            }
            if (trim((string) ($driver['doc_type'] ?? '')) === '' || trim((string) ($driver['doc_number'] ?? '')) === '' || trim((string) ($driver['name'] ?? '')) === '') {
                throw new TaxBridgeException('Transporte privado requiere tipo y datos de conductor', 422);
            }
            if ($driverLicense === '') {
                throw new TaxBridgeException('Transporte privado requiere licencia de conductor', 422);
            }
        }
    }

    private function resolveFeatureResolutionForCompany(int $companyId, string $featureCode, bool $defaultEnabled = false): array
    {
        $normalizedFeatureCode = strtoupper(trim($featureCode));
        $cacheKey = $companyId . ':' . $normalizedFeatureCode . ':' . ($defaultEnabled ? '1' : '0');
        if (array_key_exists($cacheKey, $this->featureResolutionCache)) {
            return $this->featureResolutionCache[$cacheKey];
        }

        $companyRow = DB::table('appcfg.company_feature_toggles')
            ->where('company_id', $companyId)
            ->whereRaw('UPPER(feature_code) = ?', [$normalizedFeatureCode])
            ->first(['is_enabled']);

        $companyEnabled = $companyRow && $companyRow->is_enabled !== null ? (bool) $companyRow->is_enabled : null;
        $isEnabled = $companyEnabled !== null ? $companyEnabled : $defaultEnabled;

        $verticalPreference = $this->resolveVerticalFeaturePreference($companyId, $normalizedFeatureCode);
        if ($verticalPreference['resolved'] && $verticalPreference['is_enabled'] !== null) {
            $isEnabled = (bool) $verticalPreference['is_enabled'];
        }

        $resolved = [
            'is_enabled' => (bool) $isEnabled,
            'vertical_source' => $verticalPreference['source'],
        ];

        $this->featureResolutionCache[$cacheKey] = $resolved;
        return $resolved;
    }

    private function resolveFeatureResolutionForContext(int $companyId, ?int $branchId, string $featureCode, bool $defaultEnabled = false): array
    {
        $normalizedFeatureCode = strtoupper(trim($featureCode));

        if ($branchId !== null && $this->tableExists('appcfg.branch_feature_toggles')) {
            $branchRow = DB::table('appcfg.branch_feature_toggles')
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereRaw('UPPER(feature_code) = ?', [$normalizedFeatureCode])
                ->first(['is_enabled']);

            if ($branchRow && $branchRow->is_enabled !== null) {
                $base = $this->resolveFeatureResolutionForCompany($companyId, $normalizedFeatureCode, $defaultEnabled);
                return [
                    'is_enabled' => (bool) $branchRow->is_enabled,
                    'vertical_source' => $base['vertical_source'] ?? null,
                ];
            }
        }

        return $this->resolveFeatureResolutionForCompany($companyId, $normalizedFeatureCode, $defaultEnabled);
    }

    private function resolveVerticalFeaturePreference(int $companyId, string $featureCode): array
    {
        $normalizedFeatureCode = strtoupper(trim($featureCode));
        $cacheKey = $companyId . ':' . $normalizedFeatureCode;
        if (array_key_exists($cacheKey, $this->verticalFeaturePreferenceCache)) {
            return $this->verticalFeaturePreferenceCache[$cacheKey];
        }

        $default = [
            'resolved' => false,
            'is_enabled' => null,
            'source' => null,
        ];

        if (!$this->tableExists('appcfg.verticals')
            || !$this->tableExists('appcfg.company_verticals')
            || !$this->tableExists('appcfg.vertical_feature_templates')
            || !$this->tableExists('appcfg.company_vertical_feature_overrides')) {
            $this->verticalFeaturePreferenceCache[$cacheKey] = $default;
            return $default;
        }

        $activeVertical = $this->resolveActiveCompanyVertical($companyId);
        if ($activeVertical === null) {
            $this->verticalFeaturePreferenceCache[$cacheKey] = $default;
            return $default;
        }

        $override = DB::table('appcfg.company_vertical_feature_overrides')
            ->where('company_id', $companyId)
            ->where('vertical_id', (int) $activeVertical['id'])
            ->whereRaw('UPPER(feature_code) = ?', [$normalizedFeatureCode])
            ->first(['is_enabled']);

        if ($override && $override->is_enabled !== null) {
            $resolved = [
                'resolved' => true,
                'is_enabled' => (bool) $override->is_enabled,
                'source' => 'COMPANY_VERTICAL_OVERRIDE',
            ];
            $this->verticalFeaturePreferenceCache[$cacheKey] = $resolved;
            return $resolved;
        }

        $template = DB::table('appcfg.vertical_feature_templates')
            ->where('vertical_id', (int) $activeVertical['id'])
            ->whereRaw('UPPER(feature_code) = ?', [$normalizedFeatureCode])
            ->first(['is_enabled']);

        if ($template && $template->is_enabled !== null) {
            $resolved = [
                'resolved' => true,
                'is_enabled' => (bool) $template->is_enabled,
                'source' => 'VERTICAL_TEMPLATE',
            ];
            $this->verticalFeaturePreferenceCache[$cacheKey] = $resolved;
            return $resolved;
        }

        $this->verticalFeaturePreferenceCache[$cacheKey] = $default;
        return $default;
    }

    private function resolveActiveCompanyVertical(int $companyId): ?array
    {
        if (array_key_exists($companyId, $this->activeVerticalCache)) {
            return $this->activeVerticalCache[$companyId];
        }

        if (!$this->tableExists('appcfg.verticals') || !$this->tableExists('appcfg.company_verticals')) {
            $this->activeVerticalCache[$companyId] = null;
            return null;
        }

        $row = DB::table('appcfg.company_verticals as cv')
            ->join('appcfg.verticals as v', 'v.id', '=', 'cv.vertical_id')
            ->where('cv.company_id', $companyId)
            ->where('cv.status', 1)
            ->where('v.status', 1)
            ->where('cv.is_primary', true)
            ->select('v.id', 'v.code', 'v.name')
            ->first();

        if (!$row) {
            $this->activeVerticalCache[$companyId] = null;
            return null;
        }

        $resolved = [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'name' => (string) $row->name,
        ];

        $this->activeVerticalCache[$companyId] = $resolved;
        return $resolved;
    }

    private function resolveGreSunatConstancyLink(array $rawResponse, string $cdrDesc): string
    {
        $link = $this->extractBridgeField($rawResponse, ['link', 'enlace', 'reference', 'cdr_link', 'cdrReference', 'url', 'consulta_url']) ?? '';
        if ($link !== '' && preg_match('/^https?:\/\//i', $link) === 1) {
            return trim($link);
        }

        if (preg_match('/https?:\/\/[^\s<>"]+/i', $cdrDesc, $match) === 1) {
            return trim((string) $match[0]);
        }

        return '';
    }
}
