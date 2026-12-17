<?php

namespace App\Http\Controllers;

use App\Services\FundRecords;
use App\Services\SharedAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function __construct(private SharedAccess $access, private FundRecords $records) {}

    public function __invoke(Request $request): JsonResponse
    {
        $actor = $request->user();
        $this->access->global($actor);
        $stats = [];
        $recent = [];
        $trend = [];
        foreach (['fund-news', 'donations', 'campaigns'] as $resource) {
            $d = config('management.'.$resource);
            if (! $this->access->allows($actor, ...$d['read'])) {
                continue;
            }
            $q = $this->records->query($resource, $actor);
            $stats[$resource] = ['total' => (clone $q)->count(), 'pending' => (clone $q)->where('status', $resource === 'donations' ? 'pending' : 'draft')->count(), 'active' => (clone $q)->where('status', 'active')->count()];
        }
        if ($this->access->allows($actor, 'donations.view')) {
            $stats['donations']['approved_amount'] = round((float) DB::table('donations')->where('status', 'approved')->sum('amount'), 2);
            $stats['donations']['approved_count'] = DB::table('donations')->where('status', 'approved')->count();
            for ($i = 5; $i >= 0; $i--) {
                $month = now('UTC')->subMonthsNoOverflow($i)->format('Y-m');
                $trend[] = ['month' => $month, 'amount' => round((float) DB::table('donations')->where('status', 'approved')->where('created_at', 'like', $month.'%')->sum('amount'), 2)];
            }
            $recent = DB::table('donations')->orderByDesc('id')->limit(5)->get(['id', 'donor_name', 'reference_no', 'amount', 'status', 'created_at']);
        }

        return response()->json(['stats' => $stats, 'trend' => $trend, 'recent_donations' => $recent, 'date' => now('Asia/Riyadh')->toIso8601String()]);
    }
}
