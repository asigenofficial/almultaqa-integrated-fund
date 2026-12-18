<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DonationLedger
{
    public function __construct(private SharedChangeLog $audit) {}

    public function create(array $data, User $actor): object
    {
        $proof = $data['proof'] ?? null;
        $methodId = $data['payment_method_id'] ?? null;
        $transferReference = $data['transfer_reference'] ?? null;
        unset($data['proof'], $data['payment_method_id'], $data['transfer_reference']);
        $path = null;
        try {
            return DB::transaction(function () use ($data, $actor, $proof, $methodId, $transferReference, &$path): object {
                $method = $methodId ? DB::table('fund_payment_methods')->where('id', $methodId)->where('is_active', true)->lockForUpdate()->first() : null;
                abort_if($methodId && ! $method, 422, 'طريقة الدفع غير مفعّلة.');
                if ($method?->requires_proof && ! $proof) {
                    throw ValidationException::withMessages(['proof' => 'يرجى إرفاق إثبات الدفع.']);
                }
                if ($method) {
                    $data['payment_method'] = $method->type;
                }
                if (! empty($data['campaign_id'])) {
                    $campaign = DB::table('donation_campaigns')->where('id', $data['campaign_id'])->lockForUpdate()->first();
                    abort_unless($campaign && $campaign->status === 'active', 422, 'الحملة غير متاحة لاستقبال التبرعات.');
                }
                $data['reference_no'] = 'MLT-'.strtoupper(Str::random(12));
                $data['status'] = 'pending';
                $data['payment_mode'] = 'manual';
                $data['gateway_provider'] = 'manual';
                $data['public_display_name'] = $data['is_anonymous'] ? 'فاعل خير' : $data['donor_name'];
                $data['created_at'] = now('UTC')->format('Y-m-d H:i:s');
                $id = DB::table('donations')->insertGetId($data);
                if ($proof) {
                    $path = $proof->store('fund-proofs', 'local');
                    abort_unless($path, 500);
                }
                DB::table('fund_donation_details')->insert(['donation_id' => $id, 'payment_method_id' => $method?->id, 'method_name' => $method?->name_ar ?? $data['payment_method'], 'transfer_reference' => $transferReference ? strip_tags($transferReference) : null, 'proof_path' => $path, 'proof_name' => $proof ? basename($proof->getClientOriginalName()) : null, 'proof_mime' => $proof?->getMimeType()]);
                $this->audit->record($actor, 'created', 'donations', $id);

                return DB::table('donations')->find($id);
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    public function status(int $id, string $status, string $note, ?User $actor, bool $verified = false): object
    {
        return DB::transaction(function () use ($id, $status, $note, $actor, $verified): object {
            $donation = DB::table('donations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($donation, 404);
            abort_if(! $verified && DB::table('fund_payment_attempts')->where('donation_id', $id)->exists(), 409, 'حالة الدفع الإلكتروني تُحدّث بعد التحقق من بوابة الدفع فقط.');
            if ($donation->status === $status) {
                return $donation;
            }
            $allowed = ['pending' => ['approved', 'rejected', 'cancelled'], 'approved' => ['refunded'], 'rejected' => [], 'cancelled' => [], 'refunded' => []];
            abort_unless(in_array($status, $allowed[$donation->status] ?? [], true), 409, 'تغيير حالة التبرع غير مسموح.');
            if ($donation->campaign_id) {
                $campaign = DB::table('donation_campaigns')->where('id', $donation->campaign_id)->lockForUpdate()->first();
                abort_unless($campaign, 409, 'الحملة المرتبطة غير موجودة.');
                $sum = (float) DB::table('donations')->where('campaign_id', $donation->campaign_id)->where('status', 'approved')->sum('amount');
                $delta = ($status === 'approved' ? (float) $donation->amount : 0) - ($donation->status === 'approved' ? (float) $donation->amount : 0);
                DB::table('donation_campaigns')->where('id', $campaign->id)->update(['raised_amount' => round($sum + $delta, 2)]);
            }
            DB::table('donations')->where('id', $id)->update(['status' => $status, 'note' => trim(($donation->note ?? '')."\n".$note)]);
            DB::table('fund_donation_reviews')->insert(['donation_id' => $id, 'from_status' => $donation->status, 'to_status' => $status, 'note' => $note, 'actor_id' => $actor?->id, 'actor_name' => $actor?->name ?? 'ميسر — تحقق آلي', 'created_at' => now('UTC')]);
            if ($actor) {
                $this->audit->record($actor, $status, 'donations', $id);
            }

            return DB::table('donations')->find($id);
        }, 3);
    }
}
