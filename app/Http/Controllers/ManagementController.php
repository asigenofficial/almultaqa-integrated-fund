<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecordRequest;
use App\Services\DonationLedger;
use App\Services\DonationReports;
use App\Services\FundRecords;
use App\Services\SharedAccess;
use App\Services\SharedChangeLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ManagementController extends Controller
{
    public function __construct(private SharedAccess $access, private FundRecords $records, private DonationLedger $donations, private SharedChangeLog $audit) {}

    public function index(Request $request, string $resource): JsonResponse
    {
        $d = $this->records->definition($resource);
        $this->access->require($request->user(), ...$d['read']);
        $this->access->global($request->user());
        if ($resource === 'donations') {
            $request->validate(['page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
            $reports = app(DonationReports::class);

            return response()->json($reports->ordered($reports->query($request), $request)->paginate($request->integer('per_page', 15)));
        }
        $filters = $request->validate(['q' => 'nullable|string|max:160', 'status' => $resource === 'payment-methods' ? 'prohibited' : 'nullable|string|max:32', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        $query = $this->records->query($resource, $request->user());
        if (! empty($filters['q'])) {
            $query->where(function ($q) use ($filters, $d, $resource): void {
                $q->where($d['search'], 'like', '%'.$filters['q'].'%');
                if ($resource === 'donations') {
                    $q->orWhere('reference_no', 'like', '%'.$filters['q'].'%');
                }
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return response()->json($query->orderByDesc('id')->paginate($filters['per_page'] ?? 15));
    }

    public function show(Request $request, string $resource, int $id): JsonResponse
    {
        $d = $this->records->definition($resource);
        $this->access->require($request->user(), ...$d['read']);
        $data = ['record' => $this->records->find($resource, $id, $request->user())];
        if ($resource === 'fund-news') {
            $data['media'] = DB::table('news_media')->where('news_id', $id)->orderBy('sort_order')->get();
        }
        if (in_array($resource, ['achievements', 'library'], true)) {
            $data['media'] = \Illuminate\Support\Facades\Schema::hasTable('fund_showcase_media')
                ? DB::table('fund_showcase_media')->where('showcase_item_id', $id)->orderBy('sort_order')->get()
                : [];
        }
        if ($resource === 'donations') {
            $detail = DB::table('fund_donation_details')->where('donation_id', $id)->first();
            $data['payment_detail'] = $detail ? ['payment_method_id' => $detail->payment_method_id, 'method_name' => $detail->method_name, 'transfer_reference' => $detail->transfer_reference, 'proof_url' => $detail->proof_path ? route('fund.proof', ['id' => $id], false) : null] : null;
            $data['reviews'] = DB::table('fund_donation_reviews')->where('donation_id', $id)->orderByDesc('id')->get();
            $data['electronic'] = DB::table('fund_payment_attempts')->where('donation_id', $id)->exists();
        }

        return response()->json($data);
    }

    public function store(RecordRequest $request, string $resource): JsonResponse
    {
        $row = $resource === 'donations' ? $this->donations->create($request->validated(), $request->user()) : $this->records->save($resource, $request->validated(), $request->user());

        return response()->json(['record' => $row, 'message' => 'تمت إضافة السجل بنجاح.'], 201);
    }

    public function update(RecordRequest $request, string $resource, int $id): JsonResponse
    {
        abort_if($resource === 'donations', 405);

        return response()->json(['record' => $this->records->save($resource, $request->validated(), $request->user(), $id), 'message' => 'تم حفظ التغييرات.']);
    }

    public function destroy(Request $request, string $resource, int $id): JsonResponse
    {
        $d = $this->records->definition($resource);
        abort_unless(isset($d['delete']), 405);
        $this->access->require($request->user(), $d['delete']);
        $this->records->archive($resource, $id, $request->user());

        return response()->json(['message' => 'تمت أرشفة السجل.']);
    }

    public function donationStatus(Request $request, int $id): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.manage');
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected', 'cancelled', 'refunded'])], 'note' => 'required|string|min:3|max:1000']);

        return response()->json(['record' => $this->donations->status($id, $data['status'], strip_tags($data['note']), $request->user()), 'message' => 'تم تحديث حالة التبرع.']);
    }

    public function options(Request $request): JsonResponse
    {
        $a = $request->user();
        $this->access->global($a);
        $categories = $this->access->allows($a, 'news.view', 'news.create', 'news.edit') ? DB::table('news_categories')->orderBy('id')->get() : [];
        $campaigns = $this->access->allows($a, 'donations.view', 'donations.manage') ? DB::table('donation_campaigns')->orderBy('id')->get(['id', 'title_ar', 'status']) : [];

        $payment_methods = $this->access->allows($a, 'donations.view', 'donations.manage') ? DB::table('fund_payment_methods')->orderBy('sort_order')->get(['id', 'name_ar', 'type', 'is_active', 'requires_proof']) : [];

        return response()->json(compact('categories', 'campaigns', 'payment_methods'));
    }

    public function category(Request $request): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'news.create');
        $data = $request->validate(['name_ar' => 'required|string|max:120', 'name_en' => 'nullable|string|max:120']);
        $data['slug'] = 'category-'.Str::uuid();
        $id = DB::transaction(function () use ($data, $request): int {
            $id = DB::table('news_categories')->insertGetId($data);
            $this->audit->record($request->user(), 'created', 'news_categories', $id);

            return $id;
        });

        return response()->json(['record' => DB::table('news_categories')->find($id)], 201);
    }
}
