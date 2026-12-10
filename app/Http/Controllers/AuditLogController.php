<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Consultation du journal d'audit (admin.sensitive). Plus récent en premier. */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'user_id' => ['nullable', 'integer'],
            // Préfixe d'action, ex. « auth. » ou « http.post. ».
            'action' => ['nullable', 'string', 'max:100'],
            'outcome' => ['nullable', 'in:success,denied,failed'],
            'since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $logs = AuditLog::query()
            ->with('user:id,name')
            ->when($filters['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            // Préfixe littéral : % et _ échappés pour qu'ils ne servent pas de jokers.
            ->when($filters['action'] ?? null, fn ($q, $a) => $q->where('action', 'like', addcslashes($a, '%_\\').'%'))
            ->when($filters['outcome'] ?? null, fn ($q, $o) => $q->where('outcome', $o))
            ->when($filters['since'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 50);

        return response()->json(['audit_logs' => $logs]);
    }
}
