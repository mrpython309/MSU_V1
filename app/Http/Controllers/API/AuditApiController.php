<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AuditApiController extends Controller
{
    private function formatAssetForMobile(Asset $asset): array
    {
        $lastAudit = $asset->audits->first();

        $categoryName = $asset->category?->category_name ?? '--';
        $subCategoryName = $asset->subCategory?->sub_category_name ?? '--';

        $formattedHistory = $asset->audits->map(function ($h) {
            $auditedDate = $h->audited_at ?? $h->created_at;
            return [
                'id' => $h->id,
                'asset_id' => $h->asset_id,
                'audit_status' => $h->auditStatusLabel(),
                'status' => $h->auditStatusLabel(),
                'auditor' => $h->auditorName(),
                'auditor_name' => $h->auditorName(),
                'audited_by' => $h->auditorName(),
                'location_status' => $h->location_status ?? 'Matches',
                'remarks' => $h->remarks ?? '-',
                'date' => $auditedDate ? Carbon::parse($auditedDate)->format('d M Y') : '-',
                'time' => $auditedDate ? Carbon::parse($auditedDate)->format('h:i A') : '-',
                'date_time' => $auditedDate ? Carbon::parse($auditedDate)->format('d M Y, h:i A') : '-',
                'audited_at' => $auditedDate ? Carbon::parse($auditedDate)->toIso8601String() : null,
            ];
        })->values()->all();

        return [
            'id' => $asset->id,
            'asset_code' => $asset->asset_code ?? '',
            'asset_name' => $asset->asset_name ?? '',
            'operational_status' => $asset->operational_status ?? 'Working',
            'operational_status_label' => $asset->operational_status_label ?? 'Working',
            'audit_status' => $asset->auditStatusLabel(),
            'company' => $asset->company?->name ?? '--',
            'branch' => $asset->branch?->name ?? '--',
            'department' => $asset->department?->department_name ?? '--',
            'physical_location' => $asset->location?->location_name ?? '--',
            'asset_custodian' => $asset->custodian?->name ?? '--',
            'asset_structure' => $asset->asset_structure ?? 'Single',
            'asset_type' => $asset->assetType?->name ?? 'Purchased',
            'condition' => $asset->condition ?? 'Good',
            'category_sub_category' => "{$categoryName} / {$subCategoryName}",
            'serial_number' => (string) ($asset->serial_no ?? '--'),
            'model_no' => (string) ($asset->model_no ?? '--'),
            'brand' => $asset->brand?->brand_name ?? '--',
            'category' => $categoryName,
            'sub_category' => $subCategoryName,
            'purchase_cost' => (string) ($asset->purchase_cost ?? '--'),
            'purchase_date' => $asset->purchase_date ? Carbon::parse($asset->purchase_date)->format('d M Y') : '--',
            'last_audited_at' => $asset->audited_at ? Carbon::parse($asset->audited_at)->format('d M Y, h:i A') : null,
            'last_auditor' => $asset->auditByLabel(),
            'last_remarks' => $lastAudit?->remarks ?? null,
            'last_location_status' => $lastAudit?->location_status ?? null,
            'history' => $formattedHistory,
        ];
    }

    private const AUDIT_STATUS_SQL = "CASE
        WHEN LOWER(REPLACE(REPLACE(TRIM(audit_status), '-', '_'), ' ', '_')) IN ('audited', 'found') THEN 'audited'
        WHEN LOWER(REPLACE(REPLACE(TRIM(audit_status), '-', '_'), ' ', '_')) IN ('not_found', 'notfound') THEN 'not_found'
        ELSE 'pending'
        END";

    private function visibleAssets(): Builder
    {
        return Asset::query()->visibleToUser(auth()->user());
    }

    private function assetDetailsQuery(): Builder
    {
        return $this->visibleAssets()->with([
            'company', 'branch', 'location', 'department', 'custodian',
            'category', 'subCategory', 'brand', 'assetType', 'auditedBy', 'audits.auditor',
        ]);
    }

    private function counts(): array
    {
        $counts = $this->visibleAssets()
            ->selectRaw(self::AUDIT_STATUS_SQL.' as audit_state, COUNT(*) as total')
            ->groupBy('audit_state')
            ->pluck('total', 'audit_state');

        return [
            'pending_audit' => (int) ($counts['pending'] ?? 0),
            'audited' => (int) ($counts['audited'] ?? 0),
            'not_found' => (int) ($counts['not_found'] ?? 0),
            'total' => (int) $counts->sum(),
        ];
    }

    public function list(Request $request): JsonResponse
    {
        $query = $this->assetDetailsQuery();
        $counts = $this->counts();

        $status = match (strtolower((string) $request->query('status'))) {
            'pending', 'pending audit', 'pending_audit' => 'pending',
            'audited' => 'audited',
            'not found', 'not_found' => 'not_found',
            default => null,
        };
        if ($status !== null) {
            $query->whereRaw('('.self::AUDIT_STATUS_SQL.') = ?', [$status]);
        }

        $search = $request->query('search');
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('asset_name', 'like', "%{$search}%")
                  ->orWhere('asset_code', 'like', "%{$search}%")
                  ->orWhere('serial_no', 'like', "%{$search}%");
            });
        }

        if ($request->has('branch_id') && !empty($request->branch_id)) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->has('department_id') && !empty($request->department_id)) {
            $query->where('department_id', $request->department_id);
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 10)));
        $page = max(1, (int) $request->query('page', 1));

        $paginated = $query->orderBy('id', 'desc')->paginate($perPage, ['*'], 'page', $page);

        $data = collect($paginated->items())->map(function ($asset) {
            return $this->formatAssetForMobile($asset);
        });

        return response()->json([
            'status' => true,
            'message' => 'Audit list retrieved successfully',
            'counts' => ['all' => $counts['total']] + \Illuminate\Support\Arr::except($counts, ['total']),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'total' => $paginated->total(),
                'per_page' => $paginated->perPage(),
            ],
            'data' => $data,
        ], 200);
    }

    public function getStats(): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => 'Stats retrieved successfully',
            'data' => $this->counts(),
        ]);
    }

    private function findAsset(string $identifier, Builder $query): ?Asset
    {
        return $query->where(function ($match) use ($identifier) {
            $match->where('asset_code', $identifier);
            if (ctype_digit($identifier)) {
                $match->orWhere('id', $identifier);
            }
        })->first();
    }

    public function getAssetDetails(string|int $id): JsonResponse
    {
        $asset = $this->findAsset((string) $id, $this->assetDetailsQuery());

        if (!$asset) {
            return response()->json([
                'status' => false,
                'message' => 'Asset not found',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Asset details retrieved successfully',
            'data' => $this->formatAssetForMobile($asset),
        ], 200);
    }

    public function lookup(Request $request): JsonResponse
    {
        $rawCode = trim((string) $request->query('code', ''));

        if (empty($rawCode)) {
            return response()->json([
                'status' => false,
                'message' => 'Please provide an asset code parameter.',
            ], 400);
        }

        $code = $this->extractAssetCode($rawCode);

        $asset = $this->assetDetailsQuery()->whereRaw('UPPER(asset_code) = ?', [strtoupper($code)])->first();
        if (!$asset && ctype_digit($code)) {
            $asset = $this->assetDetailsQuery()->find($code);
        }

        if (!$asset) {
            return response()->json([
                'status' => false,
                'message' => "Invalid QR code. No asset found matching \"{$rawCode}\".",
            ], 404);
        }

        $isDuplicate = $asset->hasAuditRecord();
        $duplicateMessage = null;

        if ($isDuplicate) {
            $date = $asset->auditOnLabel();
            $auditor = $asset->auditByLabel();
            $duplicateMessage = "This asset has already been audited on {$date} by {$auditor}. Submitting again will append a new audit record.";
        }

        return response()->json([
            'status' => true,
            'message' => 'Asset retrieved successfully',
            'is_duplicate_scan' => $isDuplicate,
            'duplicate_message' => $duplicateMessage,
            'data' => $this->formatAssetForMobile($asset),
        ], 200);
    }

    public function submit(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'asset_id' => 'required|integer',
            'audit_status' => ['required', 'string', function ($attribute, $value, $fail) {
                if (Asset::normalizeAuditStatus($value) === null) {
                    $fail('Audit status must be Audited or Not Found.');
                }
            }],
            'location_status' => 'nullable|string|max:50',
            'remarks' => 'nullable|string|max:500',
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $asset = $this->visibleAssets()->find($request->asset_id);
        if (!$asset) {
            return response()->json(['status' => false, 'message' => 'Asset not found'], 404);
        }

        $previousStatus = $asset->auditStatusLabel();

        $asset->recordAudit($user->id, $request->audit_status, [
            'location_status' => $request->location_status,
            'remarks' => $request->remarks,
            'source' => 'mobile_app',
            'latitude' => $validator->validated()['latitude'] ?? null,
            'longitude' => $validator->validated()['longitude'] ?? null,
        ]);

        $newStatus = $asset->auditStatusLabel();
        $nowFormatted = $asset->audited_at->format('d M Y, h:i A');

        return response()->json([
            'status' => true,
            'message' => 'Asset audit recorded successfully and synchronized with web application.',
            'data' => [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'asset_name' => $asset->asset_name,
                'previous_audit_status' => $previousStatus,
                'new_audit_status' => $newStatus,
                'auditor' => $user->name,
                'date_time' => $nowFormatted,
                'audited_at' => $nowFormatted,
                'remarks' => $request->remarks ?: '-',
                'location_status' => $request->location_status ?: 'Matches',
            ],
        ], 200);
    }

    public function getHistory(string|int $id): JsonResponse
    {
        $asset = $this->findAsset((string) $id, $this->visibleAssets()->with('audits.auditor'));

        if (!$asset) {
            return response()->json([
                'status' => false,
                'message' => 'Asset not found',
            ], 404);
        }

        $formattedHistory = $asset->audits->map(function ($h) {
            return [
                'id' => $h->id,
                'asset_id' => $h->asset_id,
                'audit_status' => $h->auditStatusLabel(),
                'auditor_name' => $h->auditorName(),
                'location_status' => $h->location_status ?? 'Matches',
                'remarks' => $h->remarks ?? '-',
                'date' => Carbon::parse($h->audited_at ?? $h->created_at)->format('d M Y'),
                'time' => Carbon::parse($h->audited_at ?? $h->created_at)->format('h:i A'),
                'audited_at' => Carbon::parse($h->audited_at ?? $h->created_at)->toIso8601String(),
            ];
        })->values();

        return response()->json([
            'status' => true,
            'message' => 'Audit history retrieved successfully',
            'data' => [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'asset_name' => $asset->asset_name,
                'current_audit_status' => $asset->auditStatusLabel(),
                'total_audits' => $formattedHistory->count(),
                'history' => $formattedHistory,
            ],
        ], 200);
    }

    private function extractAssetCode(string $raw): string
    {
        $trimmed = trim($raw);

        if (str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                foreach (['asset_code', 'code', 'id'] as $key) {
                    $value = $decoded[$key] ?? null;
                    if (is_string($value) || is_int($value)) {
                        return trim((string) $value);
                    }
                }
            }
        }

        if (preg_match('/\/asset(?:s)?\/([a-zA-Z0-9_\-]+)\/?$/i', $trimmed, $matches)) {
            return $matches[1];
        }

        return $trimmed;
    }
}
