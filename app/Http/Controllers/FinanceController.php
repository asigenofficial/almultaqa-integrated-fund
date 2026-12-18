<?php

namespace App\Http\Controllers;

use App\Services\DonationReports;
use App\Services\MoyasarCheckout;
use App\Services\PaymentSettings;
use App\Services\SharedChangeLog;
use App\Services\SharedAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinanceController extends Controller
{
    public function __construct(private SharedAccess $access, private DonationReports $reports) {}

    public function reports(Request $request): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.view');

        return response()->json($this->reports->summary($request));
    }

    public function export(Request $request): StreamedResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.view');
        $query = $this->reports->ordered($this->reports->query($request), $request);

        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['المرجع', 'المتبرع', 'المبلغ', 'طريقة الدفع', 'الحالة', 'تاريخ التسجيل'], escape: '');
            foreach ($query->cursor() as $row) {
                $cells = [$row->reference_no, $row->donor_name, $row->amount, $row->payment_method, $row->status, $row->created_at];
                fputcsv($handle, array_map(fn ($value) => preg_match('/^[\s]*[=+\-@]/u', (string) $value) ? "'".$value : $value, $cells), escape: '');
            }
            fclose($handle);
        }, 'fund-donations.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function attempts(Request $request, MoyasarCheckout $gateway): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.view');

        return response()->json(['configured' => $gateway->enabled(), 'mode' => 'test', 'attempts' => DB::table('fund_payment_attempts')->orderByDesc('created_at')->paginate(20, ['id', 'amount_minor', 'currency', 'status', 'invoice_id', 'donation_id', 'created_at', 'updated_at'])]);
    }

    public function syncAttempt(Request $request, string $id, MoyasarCheckout $gateway): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.manage');
        $attempt = DB::table('fund_payment_attempts')->find($id);
        abort_unless($attempt?->invoice_id, 404);
        $gateway->reconcile($attempt->invoice_id);

        return response()->json(['message' => 'تم التحقق من حالة المحاولة لدى بوابة الدفع.']);
    }

    public function settings(Request $request, PaymentSettings $settings): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.manage');

        return response()->json($this->settingsPayload($settings));
    }

    public function updateSettings(Request $request, PaymentSettings $settings, SharedChangeLog $audit): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.manage');
        $rules = [
            'provider' => 'sometimes|in:moyasar,tuwaiq', 'mode' => 'sometimes|in:test,live',
            'public_base_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
            'tuwaiq_api_base_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
        ];
        foreach (PaymentSettings::SECRETS as $field) {
            $rules[$field] = 'sometimes|nullable|string|max:500';
            $rules['clear_'.$field] = 'sometimes|boolean';
        }
        $settings->save($request->validate($rules));
        $audit->record($request->user(), 'updated', 'settings', 'payment_gateway');

        return response()->json($this->settingsPayload($settings) + ['message' => 'تم حفظ إعدادات بوابة الدفع.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(PaymentSettings $settings): array
    {
        $base = rtrim($settings->value('public_base_url') ?: url('/'), '/');

        return ['settings' => $settings->masked(), 'webhook_url' => $base.'/api/v1/public/payments/webhook'];
    }

    public function proof(Request $request, int $id): StreamedResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.view');
        $detail = DB::table('fund_donation_details')->where('donation_id', $id)->first();
        abort_unless($detail?->proof_path && Storage::disk('local')->exists($detail->proof_path), 404);

        return Storage::disk('local')->download($detail->proof_path, 'donation-'.$id.'.'.pathinfo($detail->proof_path, PATHINFO_EXTENSION), [
            'Content-Type' => $detail->proof_mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function checkout(Request $request, MoyasarCheckout $gateway): JsonResponse
    {
        $data = $request->validate([
            'donor_name' => 'required|string|max:160', 'donor_phone' => 'nullable|required_without:donor_email|string|max:32',
            'donor_email' => 'nullable|required_without:donor_phone|email|max:160', 'amount' => 'required|numeric|min:1|max:500000|decimal:0,2',
            'campaign_id' => 'nullable|integer', 'is_anonymous' => 'required|boolean', 'submission_key' => 'required|uuid', 'website' => 'nullable|string|max:0',
        ]);

        return response()->json($gateway->create($data, $request), 201);
    }

    public function receipt(Request $request, string $id, MoyasarCheckout $gateway): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id), 404);
        $attempt = DB::table('fund_payment_attempts')->find($id);
        abort_unless($attempt && hash_equals($attempt->access_hash, hash('sha256', (string) $request->session()->get('fund_payment_'.$id))), 404);
        if ($attempt->invoice_id) {
            $gateway->reconcile($attempt->invoice_id);
        }
        $attempt = DB::table('fund_payment_attempts')->find($id);

        return response()->json(['status' => $attempt->status, 'reference_no' => in_array($attempt->status, ['paid', 'refunded'], true) ? 'TEST-'.strtoupper(str_replace('-', '', $attempt->id)) : null, 'test_mode' => true])->header('Cache-Control', 'no-store');
    }

    public function webhook(Request $request, MoyasarCheckout $gateway): JsonResponse
    {
        $id = $request->validate(['id' => 'required|uuid'])['id'];
        abort_unless(DB::table('fund_payment_attempts')->where('invoice_id', $id)->exists(), 404);
        $gateway->reconcile($id);

        return response()->json(['received' => true]);
    }

    public function sync(Request $request, int $id, MoyasarCheckout $gateway): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'donations.manage');
        $attempt = DB::table('fund_payment_attempts')->where('donation_id', $id)->first();
        abort_unless($attempt?->invoice_id, 404);
        $gateway->reconcile($attempt->invoice_id);

        return response()->json(['message' => 'تم التحقق من حالة الدفع لدى بوابة الدفع.']);
    }
}
