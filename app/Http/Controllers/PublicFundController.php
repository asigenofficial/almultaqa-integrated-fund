<?php

namespace App\Http\Controllers;

use App\Services\FundSections;
use App\Services\MoyasarCheckout;
use App\Services\PaymentSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PublicFundController extends Controller
{
    private const ABOUT_FIELDS = ['hero_badge', 'hero_title', 'hero_subtitle', 'hero_image', 'mission', 'mission_title', 'vision', 'vision_title', 'objectives', 'objectives_title', 'bank_name', 'iban', 'general_fund_title', 'general_fund_desc', 'general_fund_btn', 'contact_email', 'contact_phone', 'contact_address', 'contact_hours'];

    private const NEWS_FIELDS = ['id', 'slug', 'title_ar', 'title_en', 'summary_ar', 'summary_en', 'cover_image', 'published_at'];

    private function about(): array
    {
        $raw = DB::table('family_settings')->where('setting_key', 'fund_about')->value('setting_value');
        $value = json_decode($raw ?? '{}', true);
        $data = is_array($value) ? $value : [];
        $keys = self::ABOUT_FIELDS;
        foreach (self::ABOUT_FIELDS as $key) {
            $keys[] = $key.'_en';
        }

        return Arr::only($data, $keys);
    }

    private function campaigns(): Builder
    {
        $today = now('Asia/Riyadh')->format('Y-m-d');

        return DB::table('donation_campaigns')->where('status', 'active')->where('visibility', 'public')
            ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '')->orWhere('start_date', '<=', $today))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '')->orWhere('end_date', '>=', $today));
    }

    private function newsQuery(): Builder
    {
        return DB::table('news_items')->where('scope', 'fund')->where('status', 'published')->where('visibility', 'public')
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '')->orWhere('published_at', '<=', now('UTC')->format('Y-m-d H:i:s')));
    }

    public function overview(): JsonResponse
    {
        $campaigns = $this->campaigns()->select(['id', 'title_ar', 'title_en', 'description_ar', 'description_en', 'target_amount', 'min_amount', 'cover_image', 'end_date'])
            ->selectSub(DB::table('donations')->selectRaw('COALESCE(SUM(amount),0)')->whereColumn('campaign_id', 'donation_campaigns.id')->where('status', 'approved'), 'raised_amount')
            ->orderBy('sort_order')->orderBy('id')->limit(24)->get();
        $about = $this->about();
        $paymentSettings = app(PaymentSettings::class);
        $provider = $paymentSettings->value('provider') ?: 'moyasar';
        $mode = $paymentSettings->value('mode') ?: 'test';

        return response()->json(['about' => (object) $about, 'campaigns' => $campaigns, 'news' => $this->newsQuery()->orderByDesc('published_at')->orderByDesc('id')->limit(3)->get(self::NEWS_FIELDS),
            'stats' => ['raised_amount' => round((float) DB::table('donations')->where('status', 'approved')->sum('amount'), 2), 'donations_count' => DB::table('donations')->where('status', 'approved')->count(), 'campaigns_count' => $this->campaigns()->count()],
            'bank_transfer_enabled' => DB::table('fund_payment_methods')->where('is_active', true)->exists() || (! DB::table('fund_payment_methods')->exists() && ! empty($about['iban'])),
            'payment_methods' => DB::table('fund_payment_methods')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name_ar', 'type', 'bank_name', 'account_name', 'account_number', 'iban', 'instructions', 'requires_proof']),
            'card_payment_enabled' => app(MoyasarCheckout::class)->enabled(), 'card_payment_provider' => $provider, 'card_payment_mode' => $mode, 'sections' => app(FundSections::class)->visibility()])->header('Cache-Control', 'no-store');
    }

    public function showcase(string $section, FundSections $sections): JsonResponse
    {
        abort_unless(in_array($section, FundSections::KEYS, true) && $sections->visibility()[$section], 404);
        $items = $sections->tableReady()
            ? DB::table('fund_showcase_items')->where('scope', $section)->where('status', 'published')->where('visibility', 'public')
                ->orderBy('sort_order')->orderByDesc('id')->limit(100)->get(['id', 'title_ar', 'title_en', 'summary_ar', 'summary_en', 'image_url', 'link_url'])
            : collect();
        if ($items->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('fund_showcase_media')) {
            $media = DB::table('fund_showcase_media')->whereIn('showcase_item_id', $items->pluck('id'))->orderBy('sort_order')->get(['showcase_item_id', 'media_type', 'url', 'caption_ar'])->groupBy('showcase_item_id');
            $items = $items->map(function ($item) use ($media) {
                $item->media = ($media->get($item->id) ?? collect())->values();

                return $item;
            });
        }

        return response()->json(['data' => $items])->header('Cache-Control', 'no-store');
    }

    public function news(Request $request): JsonResponse
    {
        $data = $request->validate(['page' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:120']);

        return response()->json($this->newsQuery()->when(! empty($data['q']), fn ($q) => $q->where('title_ar', 'like', '%'.$data['q'].'%'))->orderByDesc('published_at')->orderByDesc('id')->paginate(9, self::NEWS_FIELDS))->header('Cache-Control', 'no-store');
    }

    public function article(string $slug): JsonResponse
    {
        $row = $this->newsQuery()->where('slug', $slug)->first(array_merge(self::NEWS_FIELDS, ['content_ar', 'content_en', 'video_url']));
        abort_unless($row, 404, 'الخبر غير متاح.');
        $media = DB::table('news_media')->where('news_id', $row->id)->orderBy('sort_order')->get(['url', 'media_type', 'caption_ar']);

        return response()->json(['article' => $row, 'media' => $media])->header('Cache-Control', 'no-store');
    }

    public function donation(Request $request): JsonResponse
    {
        $data = $request->validate(['donor_name' => 'required|string|max:160', 'donor_phone' => 'nullable|required_without:donor_email|string|max:32', 'donor_email' => 'nullable|required_without:donor_phone|email|max:160',
            'payment_method_id' => 'nullable|integer', 'proof' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|extensions:jpg,jpeg,png,webp,pdf|max:8192',
            'amount' => 'required|numeric|min:1|max:500000|decimal:0,2', 'campaign_id' => 'nullable|integer', 'is_anonymous' => 'required|boolean', 'transfer_reference' => 'required|string|max:160',
            'transferred' => 'accepted', 'submission_key' => 'required|uuid', 'website' => 'nullable|string|max:0'],
            ['required' => 'هذا الحقل مطلوب.', 'accepted' => 'يجب تأكيد إتمام التحويل البنكي.', 'required_without' => 'أدخل رقم الجوال أو البريد الإلكتروني لنتواصل معك.', 'min.numeric' => 'الحد الأدنى للتبرع ريال واحد.', 'email' => 'أدخل بريدًا إلكترونيًا صحيحًا.']);
        $proof = $request->file('proof');
        unset($data['proof']);
        $path = null;
        try {
            return DB::transaction(function () use ($data, $proof, &$path): JsonResponse {
                $method = ! empty($data['payment_method_id']) ? DB::table('fund_payment_methods')->where('id', $data['payment_method_id'])->where('is_active', true)->lockForUpdate()->first() : null;
                if (! empty($data['payment_method_id'])) {
                    abort_unless($method, 422, 'طريقة الدفع غير متاحة.');
                } else {
                    abort_unless(! DB::table('fund_payment_methods')->exists() && ! empty($this->about()['iban']), 503, 'اختر طريقة دفع متاحة.');
                }
                if ($method?->requires_proof && ! $proof) {
                    throw ValidationException::withMessages(['proof' => 'يرجى إرفاق إثبات الدفع.']);
                }
                $fingerprint = hash('sha256', json_encode($data).'|'.($proof ? hash_file('sha256', $proof->getRealPath()) : ''));
                if (! empty($data['campaign_id'])) {
                    $campaign = $this->campaigns()->where('id', $data['campaign_id'])->lockForUpdate()->first();
                    abort_unless($campaign, 422, 'الحملة المحددة غير متاحة.');
                    if ((float) $data['amount'] < (float) $campaign->min_amount) {
                        throw ValidationException::withMessages(['amount' => 'المبلغ أقل من الحد الأدنى للحملة.']);
                    }
                }
                $reference = 'MLT-'.strtoupper(substr(hash('sha256', $data['submission_key']), 0, 24));
                $values = ['reference_no' => $reference, 'donor_name' => strip_tags($data['donor_name']), 'donor_phone' => $data['donor_phone'] ?? '', 'donor_email' => $data['donor_email'] ?? '', 'amount' => $data['amount'], 'campaign_id' => $data['campaign_id'] ?? null, 'is_anonymous' => (int) $data['is_anonymous']];
                $existing = DB::table('donations')->where('reference_no', $reference)->first();
                if (! $existing) {
                    DB::table('donations')->insertOrIgnore($values + ['public_display_name' => $data['is_anonymous'] ? 'فاعل خير' : strip_tags($data['donor_name']), 'status' => 'pending', 'payment_method' => $method?->type ?? 'bank_transfer', 'gateway_provider' => 'manual', 'payment_mode' => 'manual', 'note' => 'مرجع التحويل: '.strip_tags($data['transfer_reference']), 'created_at' => now('UTC')->format('Y-m-d H:i:s')]);
                    $existing = DB::table('donations')->where('reference_no', $reference)->first();
                }
                $detail = DB::table('fund_donation_details')->where('donation_id', $existing->id)->first();
                if ($detail) {
                    abort_unless(hash_equals($detail->submission_hash ?? '', $fingerprint), 409, 'سبق استخدام هذا الطلب ببيانات مختلفة.');
                } else {
                    if ($proof) {
                        $path = $proof->store('fund-proofs', 'local');
                        abort_unless($path, 500);
                    }
                    DB::table('fund_donation_details')->insert(['donation_id' => $existing->id, 'payment_method_id' => $method?->id, 'method_name' => $method?->name_ar ?? 'تحويل بنكي', 'transfer_reference' => strip_tags($data['transfer_reference']), 'proof_path' => $path, 'proof_mime' => $proof?->getMimeType(), 'proof_name' => $proof ? basename($proof->getClientOriginalName()) : null, 'submission_hash' => $fingerprint]);
                }
                foreach ($values as $key => $value) {
                    $matches = $key === 'amount' ? round((float) $existing->$key, 2) === round((float) $value, 2) : (string) ($existing->$key ?? '') === (string) ($value ?? '');
                    abort_unless($matches, 409, 'سبق استخدام هذا الطلب ببيانات مختلفة. أعد تحميل النموذج.');
                }

                return response()->json(['reference_no' => $reference, 'status' => $existing->status, 'message' => 'تم استلام بيانات التحويل للمراجعة. يُعتمد التبرع بعد التحقق من وصول المبلغ.'], 201);
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }
}
