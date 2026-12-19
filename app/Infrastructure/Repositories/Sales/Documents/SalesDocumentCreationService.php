<?php

namespace App\Infrastructure\Repositories\Sales\Documents;

use App\Application\DTOs\Sales\CreateCommercialDocumentResultDTO;
use App\Application\Commands\Sales\CreateCommercialDocumentCommand;
use App\Domain\Sales\Policies\CommercialDocumentPolicy;
use App\Domain\Sales\Repositories\CommercialDocumentRepositoryInterface;
use App\Services\Sales\Documents\SalesDocumentLinePersistenceService;
use App\Services\Sales\Documents\SalesDocumentException;
use App\Services\Sales\Documents\SalesDocumentNoteValidationService;
use App\Services\Sales\Documents\SalesDocumentPaymentMetadataService;
use App\Services\Sales\Documents\SalesDocumentSeriesService;
use App\Services\Sales\TaxBridge\DailySummaryService;
use App\Services\Sales\TaxBridge\TaxBridgeService;
use DomainException;
use Illuminate\Support\Facades\DB;

class SalesDocumentCreationService
{
    public function __construct(
        private TaxBridgeService $taxBridgeService,
        private DailySummaryService $dailySummaryService,
        private SalesDocumentSupportService $support,
        private SalesStockProjectionService $stockProjectionService,
        private SalesDocumentTaxMetadataService $taxMetadataService,
        private SalesDocumentPaymentMetadataService $paymentMetadataService,
        private SalesDocumentSeriesService $seriesService,
        private SalesDocumentItemPreparationService $itemPreparationService,
        private SalesDocumentNoteValidationService $noteValidationService,
        private SalesDocumentLinePersistenceService $linePersistenceService,
        private SalesDocumentCashPostingService $cashPostingService,
        private CommercialDocumentRepositoryInterface $documentRepository,
        private CommercialDocumentPrintCacheService $printCacheService,
    )
    {
    }

    public function create(object $authUser, array $payload, int $companyId, $branchId, $warehouseId, $cashRegisterId): array
    {
        return $this->createFromCommand(
            CreateCommercialDocumentCommand::fromInput(
                $authUser,
                $payload,
                $companyId,
                $branchId !== null ? (int) $branchId : null,
                $warehouseId !== null ? (int) $warehouseId : null,
                $cashRegisterId !== null ? (int) $cashRegisterId : null
            )
        );
    }

    public function createFromCommand(CreateCommercialDocumentCommand $command): array
    {
        $authUser = $command->authUser;
        $payload = $command->payload;
        if (is_array($payload['items'] ?? null)) {
            $payload['items'] = array_values(array_filter(array_map(function ($item) {
                if (!is_array($item)) {
                    return null;
                }

                if (!array_key_exists('qty', $item) && array_key_exists('quantity', $item)) {
                    $item['qty'] = $item['quantity'];
                }

                return $item;
            }, $payload['items']), fn ($item) => is_array($item)));
        }
        $companyId = $command->companyId;
        $branchId = $command->branchId;
        $warehouseId = $command->warehouseId;
        $cashRegisterId = $command->cashRegisterId;

        $this->stockProjectionService->reset();

        try {
            $result = DB::transaction(function () use ($payload, $authUser, $companyId, $branchId, $warehouseId, $cashRegisterId) {
                $isSellerToCashierMode = $this->isCommerceFeatureEnabledForContext($companyId, $branchId, 'SALES_SELLER_TO_CASHIER');
                $isPreDocument = in_array($payload['document_kind'], ['SALES_ORDER', 'QUOTATION'], true);
                $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
                $clientRequestId = $this->extractClientRequestId($metadata);
                if ($clientRequestId !== null) {
                    $existing = $this->findCommercialDocumentByClientRequestId($companyId, (int) $authUser->id, $clientRequestId);
                    if ($existing !== null) {
                        return $this->mapExistingDocumentToCreateResult($existing);
                    }

                    $metadata['client_request_id'] = $clientRequestId;
                    $payload['metadata'] = $metadata;
                }

                $isConversionFlow = array_key_exists('source_document_id', $metadata)
                    || strtoupper((string) ($metadata['conversion_origin'] ?? '')) === 'SALES_MODULE';
                $roleCode = strtoupper(trim((string) ($authUser->role_code ?? '')));
                $roleProfile = strtoupper(trim((string) ($authUser->role_profile ?? '')));

                if ($roleCode === '' && $roleProfile === '') {
                    $roleContext = $this->resolveAuthRoleContext((int) $authUser->id, $companyId);
                    $roleCode = strtoupper(trim((string) ($roleContext['role_code'] ?? '')));
                    $roleProfile = strtoupper(trim((string) ($roleContext['role_profile'] ?? '')));
                }

                if ($isSellerToCashierMode) {
                    if ($isPreDocument && $this->isCashierActor($roleProfile, $roleCode) && !$isConversionFlow) {
                        throw new SalesDocumentException('En este modo, caja no genera pedidos. Use Reporte para convertir pedidos pendientes.');
                    }

                    if (!$isPreDocument && $this->isCashierActor($roleProfile, $roleCode) && !$isConversionFlow) {
                        throw new SalesDocumentException('En este modo, caja no emite comprobantes directos. Debe convertir una solicitud o nota de pedido pendiente.');
                    }

                    if (!$isPreDocument && $this->isSellerActor($roleProfile, $roleCode)) {
                        throw new SalesDocumentException('En este modo, vendedor no emite comprobantes finales. Debe generar pedido para caja.');
                    }
                }

                if ($isSellerToCashierMode && $isPreDocument && !$isConversionFlow) {
                    $payload['status'] = 'DRAFT';
                    $payload['payments'] = [];
                    $cashRegisterId = null;
                }

                $cashRegisterId = $this->resolveActorCashRegisterId(
                    $authUser,
                    $cashRegisterId,
                    $roleProfile,
                    $roleCode
                );

                $documentStatus = $payload['status'] ?? 'DRAFT';
                $normalizedDocumentKind = $this->normalizeDocumentKind((string) $payload['document_kind']);
                $stockDirection = CommercialDocumentPolicy::stockDirectionForDocument((string) $payload['document_kind']);
                $stockAlreadyDiscounted = false;

                $requiresOpenCashSession = !$isPreDocument
                    && $stockDirection < 0
                    && strtoupper((string) $documentStatus) === 'ISSUED';

                if ($requiresOpenCashSession) {
                    $cashRegisterId = $this->resolveCashRegisterIdForIssuedSale(
                        (int) $companyId,
                        $branchId !== null ? (int) $branchId : null,
                        $cashRegisterId !== null ? (int) $cashRegisterId : null
                    );
                }

                if (array_key_exists('stock_already_discounted', $metadata)) {
                    $stockAlreadyDiscounted = filter_var($metadata['stock_already_discounted'], FILTER_VALIDATE_BOOLEAN);
                }

                $isTributaryIssued = strtoupper((string) $documentStatus) === 'ISSUED'
                    && in_array($normalizedDocumentKind, ['INVOICE', 'RECEIPT', 'CREDIT_NOTE', 'DEBIT_NOTE'], true);

                $affectsStock = !$stockAlreadyDiscounted && CommercialDocumentPolicy::shouldAffectStock((string) $payload['document_kind'], (string) $documentStatus);
                $settings = $this->inventorySettingsForCompany($companyId);
                $resolvedDocumentKindId = isset($payload['document_kind_id']) && $payload['document_kind_id'] !== null
                    ? (int) $payload['document_kind_id']
                    : $this->resolveDocumentKindId((string) $payload['document_kind']);

                $nextNumber = $this->seriesService->reserveNextNumber(
                    $companyId,
                    (string) $payload['document_kind'],
                    (string) $payload['series'],
                    $branchId,
                    $warehouseId,
                    (int) $authUser->id,
                    $resolvedDocumentKindId
                );

                $payload['items'] = $this->itemPreparationService->applyItemDiscountPolicy(
                    $payload['items'],
                    $this->isCommerceFeatureEnabledForContext($companyId, $branchId, 'SALES_ITEM_DISCOUNT_ENABLED')
                );

                $processedItems = $this->itemPreparationService->prepareProcessedItems(
                    $companyId,
                    $warehouseId,
                    $payload['items'],
                    $affectsStock,
                    $stockDirection,
                    $settings
                );

                $totals = $this->itemPreparationService->calculateDocumentTotals($payload['items']);
                $subtotal = $totals->subtotal;
                $taxTotal = $totals->taxTotal;
                $discountTotal = $totals->discountTotal;
                $grandTotal = $totals->grandTotal;

                $globalDiscount = CommercialDocumentPolicy::resolveGlobalDiscount(
                    $metadata,
                    $this->isCommerceFeatureEnabledForContext($companyId, $branchId, 'SALES_GLOBAL_DISCOUNT_ENABLED'),
                    $grandTotal
                );
                $metadata['discount_total'] = $globalDiscount;
                $payload['metadata'] = $metadata;
                $discountTotal += $globalDiscount;
                $grandTotal = max($grandTotal - $globalDiscount, 0.0);

                $this->noteValidationService->validateSourceAndAvailableAmount(
                    $payload,
                    $metadata,
                    $companyId,
                    $grandTotal
                );

                $metadata = $this->taxMetadataService->validateAndEnrich(
                    $metadata,
                    (string) $payload['document_kind'],
                    $grandTotal,
                    $companyId,
                    $branchId
                );

                $isCreditSale = strtoupper(trim((string) ($metadata['payment_condition'] ?? ''))) === 'CREDITO';
                $sourceDocumentId = isset($metadata['source_document_id']) ? (int) $metadata['source_document_id'] : 0;
                $sourceDocumentKind = strtoupper(trim((string) ($metadata['source_document_kind'] ?? '')));
                $isSalesOrderConversion = $sourceDocumentId > 0
                    && $sourceDocumentKind === 'SALES_ORDER'
                    && in_array($normalizedDocumentKind, ['INVOICE', 'RECEIPT'], true);
                $sourcePaidPayments = $isSalesOrderConversion
                    ? $this->linePersistenceService->listPaidPayments($sourceDocumentId)
                    : [];

                $checkoutPaymentOverride = (bool) ($metadata['checkout_payment_override'] ?? false);
                if ($sourcePaidPayments !== [] && !$checkoutPaymentOverride) {
                    $pendingPayments = array_values(array_filter(
                        is_array($payload['payments'] ?? null) ? $payload['payments'] : [],
                        static fn ($payment): bool => is_array($payment)
                            && strtoupper(trim((string) ($payment['status'] ?? ''))) === 'PENDING'
                    ));
                    $payload['payments'] = [
                        ...array_map(static fn (array $payment): array => [
                            'payment_method_id' => (int) $payment['payment_method_id'],
                            'amount' => round((float) $payment['amount'], 2),
                            'status' => 'PAID',
                            'paid_at' => $payment['paid_at'] ?? null,
                            'due_at' => $payment['due_at'] ?? null,
                            'notes' => $payment['notes'] ?? null,
                        ], $sourcePaidPayments),
                        ...$pendingPayments,
                    ];
                }

                if ($isCreditSale) {
                    $payload['payment_method_id'] = null;
                    if ($sourcePaidPayments === []) {
                        $payload['payments'] = array_values(array_filter(
                            is_array($payload['payments'] ?? null) ? $payload['payments'] : [],
                            static fn ($payment): bool => is_array($payment)
                                && strtoupper(trim((string) ($payment['status'] ?? ''))) === 'PENDING'
                        ));
                    }
                    $metadata['advance_amount'] = 0;
                    $metadata['has_advance'] = false;
                    $metadata['payment_breakdown'] = [];
                }

                $paymentSummary = $this->paymentMetadataService->summarizePayments($payload['payments'] ?? []);
                $paidTotal = $paymentSummary->paidTotal;
                $paymentTotal = $paymentSummary->paymentTotal;
                $pendingPayments = $paymentSummary->pendingPayments;

                if (!$isCreditSale && $paidTotal > 0) {
                    $paidPayment = collect($payload['payments'] ?? [])
                        ->first(static function ($payment): bool {
                            return is_array($payment)
                                && strtoupper(trim((string) ($payment['status'] ?? 'PENDING'))) === 'PAID'
                                && (int) ($payment['payment_method_id'] ?? 0) > 0
                                && (float) ($payment['amount'] ?? 0) > 0;
                        });

                    if (is_array($paidPayment)) {
                        $payload['payment_method_id'] = (int) $paidPayment['payment_method_id'];
                    }
                }

                $this->paymentMetadataService->assertIssuedDocumentPaymentConsistency(
                    $isPreDocument,
                    (string) $documentStatus,
                    $paymentTotal,
                    $grandTotal,
                    $pendingPayments
                );

                $metadata = $this->paymentMetadataService->enrichPaymentMetadata(
                    $metadata,
                    $pendingPayments,
                    $paidTotal,
                    $companyId,
                    $branchId,
                    $payload['payments'] ?? [],
                    $isPreDocument
                );

                if ($isTributaryIssued) {
                    $metadata['inventory_pending_sunat'] = !$stockAlreadyDiscounted;
                    $metadata['inventory_sunat_settled'] = false;
                    $metadata['stock_already_discounted'] = $stockAlreadyDiscounted || $affectsStock;
                } else {
                    $metadata['inventory_pending_sunat'] = false;
                    $metadata['inventory_sunat_settled'] = $affectsStock;
                    if ($affectsStock) {
                        $metadata['stock_already_discounted'] = true;
                    }
                }

                $payload['metadata'] = $metadata;

                $resolvedIssueAt = $this->resolveIssueAtForStorage($payload['issue_at'] ?? null);

                $documentId = $this->documentRepository->create([
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'warehouse_id' => $warehouseId,
                    'document_kind' => $payload['document_kind'],
                    'document_kind_id' => $resolvedDocumentKindId,
                    'series' => $payload['series'],
                    'number' => $nextNumber,
                    'issue_at' => $resolvedIssueAt,
                    'due_at' => $payload['due_at'] ?? null,
                    'customer_id' => $payload['customer_id'],
                    'customer_vehicle_id' => $payload['customer_vehicle_id'] ?? null,
                    'currency_id' => $payload['currency_id'],
                    'payment_method_id' => $payload['payment_method_id'] ?? null,
                    'exchange_rate' => $payload['exchange_rate'] ?? null,
                    'vehicle_plate_snapshot' => $payload['vehicle_plate_snapshot'] ?? null,
                    'vehicle_brand_snapshot' => $payload['vehicle_brand_snapshot'] ?? null,
                    'vehicle_model_snapshot' => $payload['vehicle_model_snapshot'] ?? null,
                    'subtotal' => round($subtotal, 2),
                    'tax_total' => round($taxTotal, 2),
                    'total' => round($grandTotal, 2),
                    'paid_total' => round($paidTotal, 2),
                    'balance_due' => round($grandTotal - $paidTotal, 2),
                    'discount_total' => round($discountTotal, 2),
                    'status' => $documentStatus,
                    'notes' => $payload['notes'] ?? null,
                    'metadata' => array_merge($payload['metadata'] ?? [], [
                        'cash_register_id' => $cashRegisterId !== null ? (int) $cashRegisterId : null,
                    ]),
                    'seller_user_id' => $authUser->id,
                    'created_by' => $authUser->id,
                    'updated_by' => $authUser->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->syncRestaurantTableOnSalesOrderCreate(
                    $companyId,
                    $branchId,
                    (string) $payload['document_kind'],
                    (string) $documentStatus,
                    is_array($payload['metadata'] ?? null) ? $payload['metadata'] : []
                );

                $this->linePersistenceService->persistItemsAndStockMovements(
                    $processedItems,
                    $payload,
                    $stockDirection,
                    $companyId,
                    $warehouseId,
                    $settings,
                    (int) $documentId,
                    $authUser,
                    $resolvedIssueAt,
                    (int) $nextNumber
                );

                $transferredSourcePayments = false;
                if ($sourcePaidPayments !== [] && !$checkoutPaymentOverride) {
                    $transferredSourcePayments = $this->linePersistenceService->transferPaidPayments(
                        $sourceDocumentId,
                        (int) $documentId
                    ) > 0;
                }

                $paymentsToPersist = $transferredSourcePayments
                    ? array_values(array_filter(
                        $payload['payments'] ?? [],
                        static fn ($payment): bool => is_array($payment)
                            && strtoupper(trim((string) ($payment['status'] ?? ''))) !== 'PAID'
                    ))
                    : ($payload['payments'] ?? []);

                if (!empty($paymentsToPersist)) {
                    $this->linePersistenceService->persistPayments((int) $documentId, $paymentsToPersist);
                }

                $metadataPayload = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
                $skipCashPostingForConvertedSalesOrder = $sourceDocumentId > 0
                    && $sourceDocumentKind === 'SALES_ORDER'
                    && !$checkoutPaymentOverride;

                $movedFromOrder = $skipCashPostingForConvertedSalesOrder
                    && $this->cashPostingService->reassignOrderMovementsToDocument($companyId, $sourceDocumentId, (int) $documentId);

                if ($checkoutPaymentOverride && $sourceDocumentId > 0 && $sourceDocumentKind === 'SALES_ORDER') {
                    $this->cashPostingService->removeOrderMovements($companyId, $sourceDocumentId);
                }

                if (!$movedFromOrder && !$transferredSourcePayments) {
                    $this->cashPostingService->registerCashIncomeFromDocument(
                        $companyId,
                        $branchId !== null ? (int) $branchId : null,
                        $cashRegisterId !== null ? (int) $cashRegisterId : null,
                        (int) $documentId,
                        (string) $payload['document_kind'],
                        (string) $payload['series'],
                        (int) $nextNumber,
                        (float) $paidTotal,
                        (int) $authUser->id,
                        $payload['payments'] ?? []
                    );
                }

                $resultDto = new CreateCommercialDocumentResultDTO(
                    id: (int) $documentId,
                    documentKind: (string) $payload['document_kind'],
                    series: (string) $payload['series'],
                    number: (int) $nextNumber,
                    issueAt: (string) $resolvedIssueAt,
                    total: round($grandTotal, 2),
                    paidTotal: round($paidTotal, 2),
                    balanceDue: round($grandTotal - $paidTotal, 2),
                    status: (string) $documentStatus,
                    branchId: $branchId,
                    warehouseId: $warehouseId,
                    cashRegisterId: $cashRegisterId,
                );

                return $resultDto->toArray();
            });
        } catch (SalesDocumentException $e) {
            throw $e;
        } catch (DomainException $e) {
            throw new SalesDocumentException($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            throw new SalesDocumentException($e->getMessage(), 422);
        }

        $documentKind = $this->normalizeDocumentKind((string) ($result['document_kind'] ?? ''));
        $documentStatus = strtoupper((string) ($result['status'] ?? ''));
        $receiptSendMode = strtoupper(trim((string) (($payload['metadata']['receipt_send_mode'] ?? 'DIRECT'))));
        if (!in_array($receiptSendMode, ['DIRECT', 'SUMMARY'], true)) {
            $receiptSendMode = 'DIRECT';
        }
        $deferSunatSend = filter_var($payload['metadata']['defer_sunat_send'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Cache print templates for the newly created document (async, non-blocking)
        try {
            $this->cacheDocumentPrintTemplatesAsync($companyId, (int) $result['id']);
        } catch (\Throwable $e) {
            \Log::warning('Failed to queue print template caching', ['error' => $e->getMessage()]);
            // Don't fail document creation if caching queue fails
        }

        if ($this->taxBridgeService->supportsDocumentKind(
            (string) ($result['document_kind'] ?? ''),
            isset($payload['document_kind_id']) && $payload['document_kind_id'] !== null ? (int) $payload['document_kind_id'] : null
        )
            && $documentStatus === 'ISSUED') {
            if ($deferSunatSend) {
                $this->taxBridgeService->deferDispatch(
                    (int) $companyId,
                    (int) $result['id']
                );
            } elseif ($documentKind === 'RECEIPT' && $receiptSendMode === 'SUMMARY') {
                $issueDate = $this->resolveIssueDateForSummary($payload['issue_at'] ?? null);

                $this->dailySummaryService->appendDocumentToOpenSummary(
                    (int) $companyId,
                    DailySummaryService::TYPE_DECLARATION,
                    (int) $result['id'],
                    (int) $authUser->id,
                    $result['branch_id'] !== null ? (int) $result['branch_id'] : null,
                    $issueDate
                );
            } else {
                $this->taxBridgeService->dispatchOnIssue(
                    (int) $companyId,
                    $result['branch_id'] !== null ? (int) $result['branch_id'] : null,
                    (int) $result['id']
                );
            }
        }

        return $result;
    }

    private function syncRestaurantTableOnSalesOrderCreate(
        int $companyId,
        ?int $branchId,
        string $documentKind,
        string $documentStatus,
        array $metadata
    ): void {
        if (strtoupper($documentKind) !== 'SALES_ORDER') {
            return;
        }

        if (in_array(strtoupper($documentStatus), ['VOID', 'CANCELED'], true)) {
            return;
        }

        $tableLabel = trim((string) ($metadata['table_label'] ?? ''));
        if ($tableLabel === '' || !$this->restaurantTablesStorageExists()) {
            return;
        }

        $table = DB::table('restaurant.tables')
            ->where('company_id', $companyId)
            ->when($branchId !== null, function ($query) use ($branchId) {
                $query->where('branch_id', $branchId);
            })
            ->where(function ($query) use ($tableLabel) {
                $query->whereRaw('UPPER(name) = ?', [mb_strtoupper($tableLabel)])
                    ->orWhereRaw('UPPER(code) = ?', [mb_strtoupper($tableLabel)]);
            })
            ->first(['id', 'status']);

        $currentStatus = $table ? strtoupper((string) $table->status) : '';

        if (!$table || in_array($currentStatus, ['DISABLED', 'RESERVED'], true)) {
            return;
        }

        DB::table('restaurant.tables')
            ->where('id', (int) $table->id)
            ->where('company_id', $companyId)
            ->update([
                'status' => 'OCCUPIED',
                'updated_at' => now(),
            ]);
    }

    private function restaurantTablesStorageExists(): bool
    {
        return DB::table('information_schema.tables')
            ->where('table_schema', 'restaurant')
            ->where('table_name', 'tables')
            ->exists();
    }

    private function resolveIssueAtForStorage($issueAt)
    {
        if ($issueAt === null || $issueAt === '') {
            return now('America/Lima')->format('Y-m-d H:i:sP');
        }

        $text = trim((string) $issueAt);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
            $limaNow = now('America/Lima');
            return $text . ' ' . $limaNow->format('H:i:sP');
        }

        try {
            return \Carbon\Carbon::parse($text)->setTimezone('America/Lima')->format('Y-m-d H:i:sP');
        } catch (\Throwable $e) {
            return $issueAt;
        }
    }

    private function resolveIssueDateForSummary($issueAt): string
    {
        if ($issueAt === null || $issueAt === '') {
            return now('America/Lima')->toDateString();
        }

        $text = trim((string) $issueAt);

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $text, $matches) === 1) {
            return $matches[1];
        }

        try {
            return \Carbon\Carbon::parse($text, 'America/Lima')
                ->setTimezone('America/Lima')
                ->toDateString();
        } catch (\Throwable $e) {
            return now('America/Lima')->toDateString();
        }
    }

    private function resolveDocumentKindId(string $documentKind): ?int
    {
        $row = DB::table('sales.document_kinds')
            ->whereRaw('UPPER(TRIM(code)) = ?', [strtoupper(trim($documentKind))])
            ->select('id')
            ->first();

        return $row ? (int) $row->id : null;
    }

    private function normalizeDocumentKind(string $documentKind): string
    {
        $normalized = strtoupper(trim($documentKind));

        if ($normalized === 'CREDIT_NOTE' || str_starts_with($normalized, 'CREDIT_NOTE_')) {
            return 'CREDIT_NOTE';
        }

        if ($normalized === 'DEBIT_NOTE' || str_starts_with($normalized, 'DEBIT_NOTE_')) {
            return 'DEBIT_NOTE';
        }

        return $normalized;
    }

    private function inventorySettingsForCompany(int $companyId): array
    {
        $row = DB::table('inventory.inventory_settings')->where('company_id', $companyId)->first();
        if (!$row) {
            return [
                'complexity_mode' => 'BASIC',
                'inventory_mode' => 'KARDEX_SIMPLE',
                'lot_outflow_strategy' => 'MANUAL',
                'enable_inventory_pro' => false,
                'enable_lot_tracking' => false,
                'enable_expiry_tracking' => false,
                'enable_advanced_reporting' => false,
                'enable_graphical_dashboard' => false,
                'enable_location_control' => false,
                'allow_negative_stock' => false,
                'enforce_lot_for_tracked' => false,
            ];
        }
        return [
            'complexity_mode' => (string) ($row->complexity_mode ?? 'BASIC'),
            'inventory_mode' => (string) ($row->inventory_mode ?? 'KARDEX_SIMPLE'),
            'lot_outflow_strategy' => (string) ($row->lot_outflow_strategy ?? 'MANUAL'),
            'enable_inventory_pro' => (bool) ($row->enable_inventory_pro ?? false),
            'enable_lot_tracking' => (bool) ($row->enable_lot_tracking ?? false),
            'enable_expiry_tracking' => (bool) ($row->enable_expiry_tracking ?? false),
            'enable_advanced_reporting' => (bool) ($row->enable_advanced_reporting ?? false),
            'enable_graphical_dashboard' => (bool) ($row->enable_graphical_dashboard ?? false),
            'enable_location_control' => (bool) ($row->enable_location_control ?? false),
            'allow_negative_stock' => (bool) $row->allow_negative_stock,
            'enforce_lot_for_tracked' => (bool) $row->enforce_lot_for_tracked,
        ];
    }

    private function isCommerceFeatureEnabledForContext(int $companyId, ?int $branchId, string $featureCode): bool
    {
        return $this->isCommerceFeatureEnabledForContextWithDefault($companyId, $branchId, $featureCode, false);
    }

    private function isCommerceFeatureEnabledForContextWithDefault(int $companyId, ?int $branchId, string $featureCode, bool $defaultEnabled): bool
    {
        return $this->support->isCommerceFeatureEnabledForContextWithDefault($companyId, $branchId, $featureCode, $defaultEnabled);
    }

    private function isSellerActor(string $roleProfile, string $roleCode): bool
    {
        return $this->support->isSellerActor($roleProfile, $roleCode);
    }

    private function isCashierActor(string $roleProfile, string $roleCode): bool
    {
        return $this->support->isCashierActor($roleProfile, $roleCode);
    }

    private function isAdminActor(string $roleCode): bool
    {
        return $this->support->isAdminActor($roleCode);
    }

    private function resolveAuthRoleContext(int $userId, int $companyId): array
    {
        return $this->support->resolveAuthRoleContext($userId, $companyId);
    }

    private function resolveCashRegisterIdForIssuedSale(int $companyId, ?int $branchId, ?int $cashRegisterId): ?int
    {
        if (!$this->cashSessionsTableExists()) {
            throw new SalesDocumentException('La caja debe aperturarse antes de realizar la venta.');
        }

        $openSessionsBase = DB::table('sales.cash_sessions')
            ->where('company_id', $companyId)
            ->where('status', 'OPEN')
            ->when($branchId !== null, function ($query) use ($branchId) {
                $query->where(function ($nested) use ($branchId) {
                    $nested->where('branch_id', $branchId)
                        ->orWhereNull('branch_id');
                });
            });

        // POS resilience: if no cash_register_id was provided but exactly one OPEN session exists,
        // infer and persist that cash register so the movement lands in the active cash session.
        if ($cashRegisterId === null || $cashRegisterId <= 0) {
            $openSessions = (clone $openSessionsBase)
                ->select('cash_register_id')
                ->orderByDesc('opened_at')
                ->limit(2)
                ->get();

            $openCount = $openSessions->count();

            if ($openCount === 0) {
                throw new SalesDocumentException('La caja debe aperturarse antes de realizar la venta.');
            }

            if ($openCount > 1) {
                throw new SalesDocumentException('Hay multiples cajas abiertas. Selecciona la caja activa para continuar.');
            }

            $resolvedCashRegisterId = (int) ($openSessions->first()->cash_register_id ?? 0);
            if ($resolvedCashRegisterId <= 0) {
                throw new SalesDocumentException('No se pudo resolver la caja activa para la venta.');
            }

            return $resolvedCashRegisterId;
        }

        $openSessionExists = (clone $openSessionsBase)
            ->where('company_id', $companyId)
            ->where('cash_register_id', $cashRegisterId)
            ->exists();

        if (!$openSessionExists) {
            throw new SalesDocumentException('La caja debe aperturarse antes de realizar la venta.');
        }

        return $cashRegisterId;
    }

    private function cashSessionsTableExists(): bool
    {
        return DB::table('information_schema.tables')
            ->where('table_schema', 'sales')
            ->where('table_name', 'cash_sessions')
            ->exists();
    }

    private function resolveActorCashRegisterId(object $authUser, $cashRegisterId, string $roleProfile, string $roleCode): ?int
    {
        $providedCashRegisterId = $cashRegisterId !== null ? (int) $cashRegisterId : null;
        $preferredCashRegisterId = isset($authUser->preferred_cash_register_id)
            ? (int) $authUser->preferred_cash_register_id
            : 0;

        if ($providedCashRegisterId !== null && $providedCashRegisterId > 0) {
            return $providedCashRegisterId;
        }

        return $preferredCashRegisterId > 0 ? $preferredCashRegisterId : null;
    }

    private function extractClientRequestId(array $metadata): ?string
    {
        $rawValue = trim((string) ($metadata['client_request_id'] ?? ''));
        if ($rawValue === '') {
            return null;
        }

        $normalized = substr($rawValue, 0, 120);
        if (preg_match('/^[A-Za-z0-9._:-]+$/', $normalized) !== 1) {
            return null;
        }

        return $normalized;
    }

    private function findCommercialDocumentByClientRequestId(int $companyId, int $sellerUserId, string $clientRequestId): ?object
    {
        return DB::table('sales.commercial_documents')
            ->where('company_id', $companyId)
            ->where('seller_user_id', $sellerUserId)
            ->whereRaw("COALESCE(metadata->>'client_request_id', '') = ?", [$clientRequestId])
            ->orderByDesc('id')
            ->first([
                'id',
                'document_kind',
                'series',
                'number',
                'issue_at',
                'total',
                'paid_total',
                'balance_due',
                'status',
                'branch_id',
                'warehouse_id',
                DB::raw("metadata->>'cash_register_id' as cash_register_id"),
            ]);
    }

    private function mapExistingDocumentToCreateResult(object $existing): array
    {
        return [
            'id' => (int) ($existing->id ?? 0),
            'document_kind' => (string) ($existing->document_kind ?? ''),
            'series' => (string) ($existing->series ?? ''),
            'number' => (int) ($existing->number ?? 0),
            'issue_at' => (string) ($existing->issue_at ?? ''),
            'total' => round((float) ($existing->total ?? 0), 2),
            'paid_total' => round((float) ($existing->paid_total ?? 0), 2),
            'balance_due' => round((float) ($existing->balance_due ?? 0), 2),
            'status' => (string) ($existing->status ?? 'DRAFT'),
            'branch_id' => isset($existing->branch_id) ? (int) $existing->branch_id : null,
            'warehouse_id' => isset($existing->warehouse_id) ? (int) $existing->warehouse_id : null,
            'cash_register_id' => isset($existing->cash_register_id) && $existing->cash_register_id !== ''
                ? (int) $existing->cash_register_id
                : null,
        ];
    }

    /**
     * Queue print template caching for a newly created document (async, non-blocking).
     * Resolves SalesDocumentApplicationService from the container to avoid circular dependencies.
     *
     * @param int $companyId
     * @param int $documentId
     * @return void
     */
    private function cacheDocumentPrintTemplatesAsync(int $companyId, int $documentId): void
    {
        // Resolve SalesDocumentApplicationService from container to avoid circular injection
        $salesDocumentApplicationService = app(\App\Services\Sales\SalesDocumentApplicationService::class);

        $this->printCacheService->generateAndStorePrintTemplates(
            $companyId,
            $documentId,
            fn(string $format) => $salesDocumentApplicationService->buildPrintableCommercialDocumentHtml($companyId, $documentId, $format)
        );
    }

}
