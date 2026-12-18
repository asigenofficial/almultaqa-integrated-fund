<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MoyasarCheckout
{
    public function __construct(private PaymentSettings $settings) {}

    public function enabled(): bool
    {
        $base = $this->settings->value('public_base_url');

        return $this->settings->value('provider') === 'moyasar'
            && str_starts_with($this->settings->value('moyasar_secret_key'), 'sk_test_')
            && filter_var($base, FILTER_VALIDATE_URL)
            && parse_url($base, PHP_URL_SCHEME) === 'https';
    }

    private function client(): PendingRequest
    {
        abort_unless($this->enabled(), 503, 'ميسر التجريبي غير مهيأ بعد.');

        return Http::baseUrl('https://api.moyasar.com/v1')->acceptJson()->withBasicAuth($this->settings->value('moyasar_secret_key'), '')->connectTimeout(5)->timeout(15);
    }

    public function create(array $data, Request $request): array
    {
        abort_unless($this->enabled(), 503, 'ميسر التجريبي غير مهيأ بعد.');
        $id = $data['submission_key'];
        unset($data['submission_key'],$data['website']);
        $data['donor_name'] = strip_tags($data['donor_name']);
        $minor = (int) round((float) $data['amount'] * 100);
        $hash = hash('sha256', json_encode($data));
        $existing = DB::table('fund_payment_attempts')->find($id);
        if ($existing) {
            abort_unless(hash_equals($existing->payload_hash, $hash) && hash_equals($existing->access_hash, hash('sha256', (string) $request->session()->get('fund_payment_'.$id))), 409, 'سبق استخدام هذا الطلب. أعد تحميل النموذج.');
            abort_unless($existing->checkout_url, 409, 'هذا الطلب قيد المعالجة أو تعذّر إنشاؤه. راجع الإدارة قبل المحاولة مجددًا.');

            return ['checkout_url' => $existing->checkout_url, 'attempt_id' => $id, 'test_mode' => true];
        }
        $access = Str::random(64);
        DB::transaction(function () use ($id, $data, $minor, $hash, $access): void {
            if (! empty($data['campaign_id'])) {
                $today = now('Asia/Riyadh')->format('Y-m-d');
                $c = DB::table('donation_campaigns')->where('id', $data['campaign_id'])->lockForUpdate()->first();
                if (! $c || $c->status !== 'active' || $c->visibility !== 'public' || ($c->start_date && $c->start_date > $today) || ($c->end_date && $c->end_date < $today) || $minor < (int) round($c->min_amount * 100)) {
                    throw ValidationException::withMessages(['campaign_id' => 'الحملة غير متاحة أو المبلغ أقل من حدها الأدنى.']);
                }
            }
            DB::table('fund_payment_attempts')->insert(['id' => $id, 'access_hash' => hash('sha256', $access), 'payload_hash' => $hash, 'donor_data' => Crypt::encryptString(json_encode($data)), 'amount_minor' => $minor, 'currency' => 'SAR', 'status' => 'creating', 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
        });
        $request->session()->put('fund_payment_'.$id, $access);
        $base = rtrim($this->settings->value('public_base_url'), '/');
        try {
            $invoice = $this->client()->post('/invoices', [
                'amount' => $minor, 'currency' => 'SAR', 'description' => 'مساهمة تجريبية في صندوق الملتقى',
                'callback_url' => $base.'/api/v1/public/payments/webhook',
                'success_url' => $base.'/fund/payment/'.$id, 'back_url' => $base.'/fund/payment/'.$id,
                'expired_at' => now('UTC')->addMinutes(30)->toIso8601String(),
            ])->throw()->json();
            $url = $invoice['url'] ?? '';
            abort_unless(Str::isUuid($invoice['id'] ?? '') && ($invoice['amount'] ?? null) === $minor && ($invoice['currency'] ?? '') === 'SAR'
                && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === 'checkout.moyasar.com', 502, 'تعذر التحقق من صفحة الدفع.');
            DB::table('fund_payment_attempts')->where('id', $id)->update(['invoice_id' => $invoice['id'], 'checkout_url' => $url, 'status' => 'initiated', 'updated_at' => now('UTC')]);

            return ['checkout_url' => $url, 'attempt_id' => $id, 'test_mode' => true];
        } catch (\Throwable $e) {
            DB::table('fund_payment_attempts')->where('id', $id)->update(['status' => 'creation_unknown', 'updated_at' => now('UTC')]);
            abort(502, 'تعذّر تجهيز صفحة الدفع. لا تُكرر الطلب قبل التأكد من حالته.');
        }
    }

    public function reconcile(string $invoiceId): void
    {
        $snapshot = DB::table('fund_payment_attempts')->where('invoice_id', $invoiceId)->first();
        abort_unless($snapshot, 404);
        $invoice = $this->client()->get('/invoices/'.$invoiceId)->throw()->json();
        abort_unless(($invoice['id'] ?? '') === $invoiceId && ($invoice['amount'] ?? null) === (int) $snapshot->amount_minor && ($invoice['currency'] ?? '') === 'SAR', 409, 'بيانات الدفع لا تطابق الطلب.');
        $status = $invoice['status'] ?? '';
        abort_unless(in_array($status, ['initiated', 'paid', 'failed', 'refunded', 'canceled', 'on_hold', 'expired', 'voided'], true), 409);
        $payment = collect($invoice['payments'] ?? [])->first(fn ($p) => ($p['invoice_id'] ?? '') === $invoiceId && (int) ($p['amount'] ?? 0) === (int) $snapshot->amount_minor && ($p['currency'] ?? '') === 'SAR'
            && in_array($p['status'] ?? '', ['paid', 'captured', 'refunded'], true)
        );
        if (in_array($status, ['paid', 'refunded'], true)) {
            abort_unless($payment && Str::isUuid($payment['id'] ?? ''), 409, 'لم يتم العثور على دفعة مؤكدة مطابقة.');
            if ($status === 'refunded') {
                abort_unless((int) ($payment['refunded'] ?? 0) === (int) $snapshot->amount_minor, 409, 'الاسترداد الجزئي يحتاج تسوية مالية مستقلة.');
            }
        }
        DB::transaction(function () use ($snapshot, $status): void {
            $attempt = DB::table('fund_payment_attempts')->where('id', $snapshot->id)->lockForUpdate()->first();
            if (in_array($attempt->status, ['paid', 'refunded'], true) && ! in_array($status, ['paid', 'refunded'], true)) {
                return;
            }
            if ($attempt->status === 'refunded' && $status !== 'refunded') {
                return;
            }
            DB::table('fund_payment_attempts')->where('id',$attempt->id)->update(['status' => $status, 'updated_at' => now('UTC')]);
        }, 3);
    }
}
