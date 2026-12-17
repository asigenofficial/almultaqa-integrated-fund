<?php

namespace Tests\Feature;

use App\Services\FinanceSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicFundTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Tests require isolated SQLite.');
        }
        DB::unprepared(file_get_contents(__DIR__.'/../Fixtures/shared-schema.sql'));
        app(FinanceSchema::class)->install();
        $this->withoutVite();
    }

    private function bank(): void
    {
        DB::table('family_settings')->insert(['setting_key' => 'fund_about', 'setting_value' => '{"hero_title":"عنوان الصندوق","iban":"SA0000000000000000000000","private_key":"must-not-leak"}']);
    }

    private function donationData(): array
    {
        return ['donor_name' => 'متبرع اختبار', 'donor_phone' => '0500000000', 'amount' => '75.50', 'campaign_id' => null, 'is_anonymous' => true, 'transfer_reference' => 'TEST-TRANSFER', 'transferred' => true, 'submission_key' => (string) Str::uuid()];
    }

    public function test_public_home_and_login_are_accessible_without_authentication(): void
    {
        $this->get('/')->assertOk();
        $this->get('/login')->assertOk();
        $this->getJson('/api/v1/public/fund')->assertOk()->assertJsonPath('stats.donations_count', 0)->assertJsonPath('bank_transfer_enabled', false);
        $this->getJson('/api/v1/dashboard')->assertUnauthorized();
    }

    public function test_public_overview_exposes_only_public_settings_and_approved_totals(): void
    {
        $this->bank();
        DB::table('donations')->insert([['reference_no' => 'PENDING', 'donor_name' => 'private-name', 'donor_phone' => 'private-phone', 'amount' => 900, 'status' => 'pending'], ['reference_no' => 'APPROVED', 'donor_name' => 'private-name', 'donor_phone' => 'private-phone', 'amount' => 100, 'status' => 'approved']]);
        $this->getJson('/api/v1/public/fund')->assertOk()->assertJsonPath('about.hero_title', 'عنوان الصندوق')->assertJsonMissingPath('about.private_key')->assertJsonPath('stats.raised_amount', 100)->assertJsonPath('stats.donations_count', 1)->assertDontSee('private-name')->assertDontSee('private-phone');
    }

    public function test_only_active_public_campaigns_within_dates_are_available(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17T00:00:00Z'));
        DB::table('donation_campaigns')->insert([['title_ar' => 'متاحة', 'status' => 'active', 'visibility' => 'public', 'end_date' => '2026-12-31'], ['title_ar' => 'مخفية', 'status' => 'active', 'visibility' => 'hidden', 'end_date' => '2026-12-31'], ['title_ar' => 'مؤرشفة', 'status' => 'archived', 'visibility' => 'public', 'end_date' => '2026-12-31'], ['title_ar' => 'منتهية', 'status' => 'active', 'visibility' => 'public', 'end_date' => '2026-12-01']]);
        $this->getJson('/api/v1/public/fund')->assertOk()->assertJsonCount(1, 'campaigns')->assertJsonPath('campaigns.0.title_ar', 'متاحة');
    }

    public function test_news_filters_scope_status_visibility_and_schedule(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17T00:00:00Z'));
        foreach ([['public', 'fund', 'published', 'public', '2026-12-01 00:00:00'], ['family', 'family', 'published', 'public', '2026-12-01 00:00:00'], ['draft', 'fund', 'draft', 'public', '2026-12-01 00:00:00'], ['hidden', 'fund', 'published', 'hidden', '2026-12-01 00:00:00'], ['future', 'fund', 'published', 'public', '2027-01-01 00:00:00']] as [$slug,$scope,$status,$visibility,$published]) {
            DB::table('news_items')->insert(['slug' => $slug, 'scope' => $scope, 'status' => $status, 'visibility' => $visibility, 'published_at' => $published, 'title_ar' => 'خبر '.$slug, 'content_ar' => 'محتوى الخبر', 'created_by_name' => 'private-author']);
        }
        $this->getJson('/api/v1/public/news')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.slug', 'public')->assertDontSee('private-author');
        $this->getJson('/api/v1/public/news/public')->assertOk()->assertJsonPath('article.content_ar', 'محتوى الخبر');
        $this->getJson('/api/v1/public/news/family')->assertNotFound();
        $this->getJson('/api/v1/public/news/future')->assertNotFound();
    }

    public function test_public_submission_is_pending_private_and_idempotent(): void
    {
        $this->bank();
        $data = $this->donationData();
        $first = $this->postJson('/api/v1/public/donations', $data + ['status' => 'approved'])->assertCreated()->assertJsonPath('status', 'pending')->assertJsonMissingPath('donor_phone');
        $second = $this->postJson('/api/v1/public/donations', $data)->assertCreated();
        $this->assertSame($first->json('reference_no'), $second->json('reference_no'));
        $this->assertDatabaseCount('donations', 1);
        $this->assertDatabaseHas('donations', ['status' => 'pending', 'public_display_name' => 'فاعل خير', 'gateway_provider' => 'manual']);
        $this->getJson('/api/v1/public/fund')->assertJsonPath('stats.raised_amount', 0);
    }

    public function test_submission_requires_bank_details_and_transfer_confirmation(): void
    {
        $data = $this->donationData();
        $this->postJson('/api/v1/public/donations', $data)->assertServiceUnavailable();
        $this->bank();
        $data['transferred'] = false;
        $this->postJson('/api/v1/public/donations', $data)->assertUnprocessable()->assertJsonValidationErrors('transferred');
        $this->assertDatabaseCount('donations', 0);
    }

    public function test_hidden_campaign_and_below_minimum_donations_are_refused(): void
    {
        $this->bank();
        $id = DB::table('donation_campaigns')->insertGetId(['title_ar' => 'حملة', 'visibility' => 'hidden', 'status' => 'active', 'min_amount' => 100]);
        $data = $this->donationData();
        $data['campaign_id'] = $id;
        $this->postJson('/api/v1/public/donations', $data)->assertUnprocessable();
        DB::table('donation_campaigns')->where('id', $id)->update(['visibility' => 'public']);
        $this->postJson('/api/v1/public/donations', $data)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertDatabaseCount('donations', 0);
    }

    public function test_idempotency_key_cannot_be_reused_for_different_amount(): void
    {
        $this->bank();
        $data = $this->donationData();
        $this->postJson('/api/v1/public/donations', $data)->assertCreated();
        $data['amount'] = 200;
        $this->postJson('/api/v1/public/donations', $data)->assertConflict();
        $this->assertDatabaseCount('donations', 1);
    }

    public function test_policies_and_contact_routes_are_accessible_without_authentication(): void
    {
        foreach (['/terms', '/privacy', '/refund-policy', '/contact'] as $path) {
            $this->get($path)->assertOk()->assertSee('id="root"', false);
        }
        $this->assertGuest();
    }

    public function test_public_contact_exposes_only_the_fields_intended_for_visitors(): void
    {
        DB::table('family_settings')->insert(['setting_key' => 'fund_about', 'setting_value' => json_encode(['contact_email' => 'info@example.org', 'contact_phone' => '+966554459369', 'contact_address' => 'عنوان معلن', 'contact_hours' => 'وقت معلن', 'contact_private_notes' => 'must-not-leak', 'private_key' => 'secret'])]);
        $this->getJson('/api/v1/public/fund')->assertOk()->assertJsonPath('about.contact_email', 'info@example.org')->assertJsonPath('about.contact_phone', '+966554459369')->assertJsonPath('about.contact_address', 'عنوان معلن')->assertJsonMissingPath('about.contact_private_notes')->assertDontSee('secret')->assertDontSee('must-not-leak');
    }
}
