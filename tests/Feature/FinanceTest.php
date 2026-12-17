<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FinanceSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FinanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Finance tests require isolated SQLite.');
        }
        DB::unprepared(file_get_contents(__DIR__.'/../Fixtures/shared-schema.sql'));
        app(FinanceSchema::class)->install();
        config(['cache.limiter' => 'array']);
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->withoutVite();
    }

    private function admin(array $permissions = ['donations.view', 'donations.manage']): User
    {
        $u = User::factory()->create(['role' => 'moderator']);
        foreach ($permissions as $p) {
            DB::table('user_permissions')->insert(['user_id' => $u->id, 'permission_code' => $p]);
        }
        $this->actingAs($u)->withSession(['shared_token_version' => 1, 'shared_expires_at' => time() + 3600]);

        return $u;
    }

    private function method(bool $proof = true): int
    {
        return DB::table('fund_payment_methods')->insertGetId(['name_ar' => 'تحويل الاختبار', 'type' => 'bank_transfer', 'iban' => 'SA0000000000000000000000', 'requires_proof' => $proof, 'is_active' => true, 'created_at' => now()]);
    }

    private function payload(): array
    {
        return ['donor_name' => 'متبرع اختبار', 'donor_phone' => '0500000000', 'amount' => '75.50', 'campaign_id' => null, 'is_anonymous' => true, 'transfer_reference' => 'REF-123', 'transferred' => true, 'submission_key' => (string) Str::uuid()];
    }

    private function electronic(): array
    {
        return array_diff_key($this->payload(), array_flip(['transfer_reference', 'transferred']));
    }

    private function configure(): void
    {
        config(['fund-payments.moyasar_secret_key' => 'sk_test_fixture', 'fund-payments.public_base_url' => 'https://fund.example']);
    }

    private function invoice(string $id, string $status = 'initiated', int $amount = 7550): array
    {
        return ['id' => $id, 'status' => $status, 'amount' => $amount, 'currency' => 'SAR', 'url' => 'https://checkout.moyasar.com/invoices/'.$id,
            'payments' => $status === 'initiated' ? [] : [['id' => (string) Str::uuid(), 'invoice_id' => $id, 'amount' => $amount, 'currency' => 'SAR', 'status' => $status, 'refunded' => $status === 'refunded' ? $amount : 0, 'source' => ['company' => 'mada']]]];
    }

    public function test_installer_is_additive_idempotent_and_preserves_shared_data(): void
    {
        DB::table('donations')->insert(['reference_no' => 'KEEP', 'donor_name' => 'قديم', 'amount' => 10, 'status' => 'pending']);
        app(FinanceSchema::class)->install();
        $this->assertDatabaseHas('donations', ['reference_no' => 'KEEP', 'amount' => 10]);
        $this->assertDatabaseCount('fund_payment_methods', 0);
    }

    public function test_payment_methods_respect_shared_permissions_and_can_be_disabled(): void
    {
        $u = $this->admin(['donations.view']);
        $data = ['name_ar' => 'تحويل', 'type' => 'bank_transfer', 'iban' => 'SA0000000000000000000000', 'is_active' => true, 'requires_proof' => true, 'sort_order' => 0];
        $this->postJson('/api/v1/payment-methods', $data)->assertForbidden();
        DB::table('user_permissions')->insert(['user_id' => $u->id, 'permission_code' => 'donations.manage']);
        $id = $this->postJson('/api/v1/payment-methods', $data)->assertCreated()->json('record.id');
        $this->getJson('/api/v1/public/fund')->assertJsonCount(1, 'payment_methods');
        $this->putJson('/api/v1/payment-methods/'.$id, array_replace($data, ['is_active' => false]))->assertOk();
        $this->getJson('/api/v1/public/fund')->assertJsonCount(0, 'payment_methods')->assertJsonPath('bank_transfer_enabled', false);
        $this->postJson('/api/v1/public/donations', $this->payload() + ['payment_method_id' => $id])->assertUnprocessable();
    }

    public function test_public_proof_is_required_private_and_idempotent(): void
    {
        $id = $this->method();
        $data = $this->payload() + ['payment_method_id' => $id];
        $this->postJson('/api/v1/public/donations', $data)->assertUnprocessable()->assertJsonValidationErrors('proof');
        $proof = UploadedFile::fake()->image('proof.jpg');
        $response = $this->post('/api/v1/public/donations', $data + ['proof' => $proof], ['Accept' => 'application/json'])->assertCreated();
        $this->post('/api/v1/public/donations', $data + ['proof' => $proof], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('reference_no', $response->json('reference_no'));
        $row = DB::table('fund_donation_details')->first();
        Storage::disk('local')->assertExists($row->proof_path);
        $this->assertDatabaseCount('donations', 1);
        $this->assertDatabaseCount('fund_donation_details', 1);
        $this->get('/api/v1/donations/'.$row->donation_id.'/proof')->assertUnauthorized();
        $this->get('/storage/'.$row->proof_path)->assertDontSee($proof->getContent());
        $this->admin(['donations.view']);
        $this->get('/api/v1/donations/'.$row->donation_id.'/proof')->assertOk()->assertDownload()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson('/api/v1/donations/'.$row->donation_id)->assertOk()->assertJsonMissingPath('payment_detail.proof_path')->assertJsonMissingPath('payment_detail.submission_hash');
    }

    public function test_invalid_proof_and_reused_request_with_changed_method_are_rejected(): void
    {
        $id = $this->method(false);
        $data = $this->payload() + ['payment_method_id' => $id];
        $this->post('/api/v1/public/donations', $data + ['proof' => UploadedFile::fake()->create('bad.svg', 1, 'image/svg+xml')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->postJson('/api/v1/public/donations', $data)->assertCreated();
        $this->postJson('/api/v1/public/donations', array_replace($data, ['transfer_reference' => 'CHANGED']))->assertConflict();
        $this->assertDatabaseCount('donations', 1);
    }

    public function test_approval_and_rejection_store_actor_reason_time_without_repeated_history(): void
    {
        $u = $this->admin();
        $id = DB::table('donations')->insertGetId(['reference_no' => 'REVIEW', 'donor_name' => 'اختبار', 'amount' => 100, 'status' => 'pending']);
        $this->postJson('/api/v1/donations/'.$id.'/status', ['status' => 'rejected', 'note' => 'لم يصل التحويل'])->assertOk();
        $this->postJson('/api/v1/donations/'.$id.'/status', ['status' => 'rejected', 'note' => 'إعادة إرسال القرار'])->assertOk();
        $this->assertDatabaseHas('fund_donation_reviews', ['donation_id' => $id, 'actor_id' => $u->id, 'to_status' => 'rejected', 'note' => 'لم يصل التحويل']);
        $this->assertDatabaseCount('fund_donation_reviews', 1);
        $this->getJson('/api/v1/donations/'.$id)->assertJsonPath('reviews.0.actor_name', $u->name);
    }

    public function test_reports_and_lists_apply_same_amount_campaign_method_and_riyadh_date_filters(): void
    {
        $this->admin();
        foreach ([['A', 100, 'approved', '2026-12-16 21:00:00'], ['B', 50, 'approved', '2026-12-17 20:59:59'], ['C', 500, 'pending', '2026-12-17 21:00:00']] as [$ref,$amount,$status,$created]) {
            DB::table('donations')->insert(['reference_no' => $ref, 'donor_name' => 'اختبار', 'donor_phone' => '050', 'amount' => $amount, 'status' => $status, 'payment_method' => 'bank_transfer', 'created_at' => $created]);
        }
        $query = '?date_from=2026-12-17&date_to=2026-12-17&min_amount=60&max_amount=200&campaign_id=0&payment_method=bank_transfer';
        $this->getJson('/api/v1/finance/reports'.$query)->assertOk()->assertJsonPath('approved_amount', 100)->assertJsonPath('unique_donors', 1)->assertJsonPath('donations_count', 1);
        $this->getJson('/api/v1/donations'.$query.'&sort=highest')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.reference_no', 'A');
        $this->getJson('/api/v1/donations?sort=amount;DROP')->assertUnprocessable();
        $this->getJson('/api/v1/finance/reports?min_amount=100&max_amount=10')->assertUnprocessable();
    }

    public function test_reports_export_and_private_files_require_donation_view_permission(): void
    {
        $this->admin([]);
        foreach (['finance/reports', 'finance/export', 'finance/payments', 'donations/1/proof'] as $path) {
            $this->getJson('/api/v1/'.$path)->assertForbidden();
        }
    }

    public function test_csv_export_sanitizes_formula_cells_and_exports_all_matching_rows(): void
    {
        $this->admin(['donations.view']);
        DB::table('donations')->insert(['reference_no' => 'CSV', 'donor_name' => '=SUM(1,2)', 'amount' => 10, 'status' => 'approved']);
        $response = $this->get('/api/v1/finance/export?status=approved')->assertOk()->assertDownload('fund-donations.csv');
        $this->assertStringContainsString("'=SUM(1,2)", $response->streamedContent());
        $this->assertStringContainsString('CSV', $response->streamedContent());
    }

    public function test_card_payments_remain_disabled_without_keys_or_with_live_keys(): void
    {
        config(['fund-payments.moyasar_secret_key' => '', 'fund-payments.public_base_url' => 'https://fund.example']);
        Http::fake();
        $this->getJson('/api/v1/public/fund')->assertJsonPath('card_payment_enabled', false);
        $this->postJson('/api/v1/public/payments/checkout', $this->electronic())->assertStatus(503);
        config(['fund-payments.moyasar_secret_key' => 'sk_live_not_allowed']);
        $this->postJson('/api/v1/public/payments/checkout', $this->electronic())->assertStatus(503);
        Http::assertNothingSent();
        $this->assertDatabaseCount('fund_payment_attempts', 0);
    }

    public function test_checkout_uses_fixed_server_amount_and_safe_hosted_url_without_exposing_secrets(): void
    {
        $this->configure();
        $invoice = (string) Str::uuid();
        Http::fake(['api.moyasar.com/v1/invoices' => Http::response($this->invoice($invoice), 201)]);
        $data = $this->electronic();
        $r = $this->postJson('/api/v1/public/payments/checkout', $data)->assertCreated()->assertDontSee('sk_test_fixture')->assertJsonPath('test_mode', true);
        $this->postJson('/api/v1/public/payments/checkout', $data)->assertCreated()->assertJsonPath('checkout_url', $r->json('checkout_url'));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['amount'] === 7550 && $r['currency'] === 'SAR' && ! isset($r['phone']) && str_ends_with($r['callback_url'], '/api/v1/public/payments/webhook'));
        $attempt = DB::table('fund_payment_attempts')->first();
        $this->assertStringNotContainsString('0500000000', $attempt->donor_data);
        $this->postJson('/api/v1/public/payments/checkout', array_replace($data, ['amount' => '100']))->assertConflict();
    }

    public function test_provider_paid_and_refunded_reconciliation_is_idempotent_and_never_changes_real_fund_totals(): void
    {
        $this->configure();
        $invoice = (string) Str::uuid();
        Http::fake([
            'api.moyasar.com/v1/invoices' => Http::response($this->invoice($invoice), 201),
            'api.moyasar.com/v1/invoices/'.$invoice => Http::sequence()->push($this->invoice($invoice, 'paid'))->push($this->invoice($invoice, 'paid'))->push($this->invoice($invoice, 'refunded')),
        ]);
        $id = $this->postJson('/api/v1/public/payments/checkout', $this->electronic())->assertCreated()->json('attempt_id');
        $this->getJson('/api/v1/public/payments/'.$id.'?status=failed')->assertOk()->assertJsonPath('status', 'paid');
        $this->postJson('/api/v1/public/payments/webhook', ['id' => $invoice, 'status' => 'refunded'])->assertOk();
        $this->getJson('/api/v1/public/payments/'.$id)->assertOk()->assertJsonPath('status', 'refunded');
        $this->assertDatabaseCount('fund_payment_attempts', 1);
        $this->assertDatabaseCount('donations', 0);
        $this->getJson('/api/v1/public/fund')->assertJsonPath('stats.raised_amount', 0);
    }

    public function test_forged_callback_and_mismatched_remote_amount_cannot_mark_payment_paid(): void
    {
        $this->configure();
        $invoice = (string) Str::uuid();
        Http::fake(['api.moyasar.com/v1/invoices' => Http::response($this->invoice($invoice), 201), 'api.moyasar.com/v1/invoices/'.$invoice => Http::response($this->invoice($invoice, 'paid', 100))]);
        $this->postJson('/api/v1/public/payments/checkout', $this->electronic())->assertCreated();
        $this->postJson('/api/v1/public/payments/webhook', ['id' => $invoice, 'status' => 'paid', 'amount' => 7550])->assertConflict();
        $this->assertDatabaseHas('fund_payment_attempts', ['invoice_id' => $invoice, 'status' => 'initiated']);
        $this->assertDatabaseCount('donations', 0);
        $this->getJson('/api/v1/public/payments/'.Str::uuid())->assertNotFound();
    }

    public function test_provider_timeout_is_not_automatically_retried_and_receipt_is_session_bound(): void
    {
        $this->configure();
        Http::fake(['api.moyasar.com/*' => Http::failedConnection()]);
        $data = $this->electronic();
        $this->postJson('/api/v1/public/payments/checkout', $data)->assertStatus(502);
        $this->postJson('/api/v1/public/payments/checkout', $data)->assertConflict();
        $this->assertDatabaseHas('fund_payment_attempts', ['id' => $data['submission_key'], 'status' => 'creation_unknown']);
        $this->withSession(['fund_payment_'.$data['submission_key'] => 'wrong'])->getJson('/api/v1/public/payments/'.$data['submission_key'])->assertNotFound();
    }

    public function test_untrusted_checkout_hosts_are_rejected(): void
    {
        $this->configure();
        $invoice = $this->invoice((string) Str::uuid());
        $invoice['url'] = 'https://checkout.moyasar.com.evil.example/steal';
        Http::fake(['api.moyasar.com/*' => Http::response($invoice, 201)]);
        $this->postJson('/api/v1/public/payments/checkout', $this->electronic())->assertStatus(502);
        $this->assertDatabaseHas('fund_payment_attempts', ['status' => 'creation_unknown', 'checkout_url' => null]);
    }

    public function test_upper_date_and_amount_filters_work_independently(): void
    {
        $this->admin();
        DB::table('donations')->insert(['reference_no' => 'UPPER', 'donor_name' => 'اختبار', 'amount' => 25, 'status' => 'approved', 'created_at' => '2026-12-10 10:00:00']);
        $this->getJson('/api/v1/finance/reports?date_to=2026-12-17&max_amount=30')->assertOk()->assertJsonPath('approved_amount', 25);
        $this->getJson('/api/v1/payment-methods?status=active')->assertUnprocessable();
    }

    public function test_admin_proof_upload_respects_method_requirement_and_persists_private_details(): void
    {
        $this->admin();
        $method = $this->method();
        $data = ['donor_name' => 'تبرع يدوي', 'amount' => '25', 'is_anonymous' => false, 'payment_method' => 'bank_transfer', 'payment_method_id' => $method, 'transfer_reference' => 'ADMIN-REF'];
        $this->postJson('/api/v1/donations', $data)->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->post('/api/v1/donations', $data + ['proof' => UploadedFile::fake()->image('proof.png')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('record.status', 'pending');
        $detail = DB::table('fund_donation_details')->first();
        Storage::disk('local')->assertExists($detail->proof_path);
        $this->assertSame('ADMIN-REF', $detail->transfer_reference);
        $this->assertDatabaseCount('donations', 1);
    }

    public function test_browsing_does_not_consume_submission_limit_and_sixth_submission_is_throttled(): void
    {
        $this->method(false);
        for ($i = 0; $i < 6; $i++) {
            $this->getJson('/api/v1/public/fund')->assertOk();
        }
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/public/donations', [])->assertUnprocessable();
        }
        $this->postJson('/api/v1/public/donations', [])->assertStatus(429);
    }
}
