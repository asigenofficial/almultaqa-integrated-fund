<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DonationReports
{
    public function query(Request $request): Builder
    {
        $f = $request->validate([
            'q' => 'nullable|string|max:160', 'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'cancelled', 'refunded'])],
            'campaign_id' => 'nullable|integer|min:0', 'payment_method' => ['nullable', Rule::in(['bank_transfer', 'cash', 'other', 'mada', 'visa', 'master', 'creditcard'])],
            'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'min_amount' => 'nullable|numeric|min:0|max:500000', 'max_amount' => ['nullable', 'numeric', 'min:0', 'max:500000', ...($request->filled('min_amount') ? ['gte:min_amount'] : [])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'highest', 'lowest'])],
        ]);
        $q = DB::table('donations');
        if (! empty($f['q'])) {
            $q->where(fn ($b) => $b->where('donor_name', 'like', '%'.$f['q'].'%')->orWhere('reference_no', 'like', '%'.$f['q'].'%')->orWhere('donor_phone', 'like', '%'.$f['q'].'%'));
        }
        foreach (['status', 'payment_method'] as $field) {
            if (! empty($f[$field])) {
                $q->where('donations.'.$field, $f[$field]);
            }
        }
        if (isset($f['campaign_id'])) {
            (int) $f['campaign_id'] === 0 ? $q->whereNull('donations.campaign_id') : $q->where('donations.campaign_id', $f['campaign_id']);
        }
        foreach (['min_amount' => '>=', 'max_amount' => '<='] as $key => $op) {
            if (isset($f[$key])) {
                $q->where('donations.amount', $op, $f[$key]);
            }
        }
        if (! empty($f['date_from'])) {
            $q->where('donations.created_at', '>=', Carbon::parse($f['date_from'], 'Asia/Riyadh')->utc()->format('Y-m-d H:i:s'));
        }
        if (! empty($f['date_to'])) {
            $q->where('donations.created_at', '<', Carbon::parse($f['date_to'], 'Asia/Riyadh')->addDay()->utc()->format('Y-m-d H:i:s'));
        }

        return $q;
    }

    public function ordered(Builder $q, Request $request): Builder
    {
        return match ($request->input('sort', 'newest')) {
            'oldest' => $q->orderBy('id'),
            'highest' => $q->orderByDesc('amount')->orderByDesc('id'),
            'lowest' => $q->orderBy('amount')->orderByDesc('id'),
            default => $q->orderByDesc('id'),
        };
    }

    public function summary(Request $request): array
    {
        $q = $this->query($request);
        $approved = (clone $q)->where('donations.status', 'approved');
        $month = now('Asia/Riyadh')->startOfMonth()->utc()->format('Y-m-d H:i:s');

        return [
            'approved_amount' => round((float) (clone $approved)->sum('amount'), 2),
            'month_amount' => round((float) (clone $approved)->where('donations.created_at', '>=', $month)->sum('amount'), 2),
            'pending_count' => (clone $q)->where('donations.status', 'pending')->count(),
            'donations_count' => (clone $q)->count(),
            'average_amount' => round((float) (clone $approved)->avg('amount'), 2),
            'unique_donors' => DB::query()->fromSub((clone $approved)->select('donor_name', 'donor_phone', 'donor_email')->distinct(), 'donors')->count(),
            'statuses' => (clone $q)->select('status')->selectRaw('COUNT(*) AS count, SUM(amount) AS amount')->groupBy('status')->get(),
            'campaigns' => (clone $approved)->leftJoin('donation_campaigns as c', 'c.id', '=', 'donations.campaign_id')->select('donations.campaign_id', 'c.title_ar')->selectRaw('COUNT(*) AS count, SUM(donations.amount) AS amount')->groupBy('donations.campaign_id', 'c.title_ar')->orderByDesc('amount')->get(),
            'months' => collect(range(5, 0))->map(function ($offset) use ($approved) {
                $start = now('Asia/Riyadh')->startOfMonth()->subMonths($offset);
                $end = $start->copy()->addMonth();

                return ['month' => $start->format('Y-m'), 'amount' => round((float) (clone $approved)->where('donations.created_at', '>=', $start->utc()->format('Y-m-d H:i:s'))->where('donations.created_at', '<', $end->utc()->format('Y-m-d H:i:s'))->sum('amount'), 2)];
            }),
        ];
    }
}
