<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FinanceSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Tests require isolated in-memory SQLite.');
        }
        DB::unprepared(file_get_contents(__DIR__.'/../Fixtures/shared-schema.sql'));
        app(FinanceSchema::class)->install();
        $this->withoutVite();
    }

    private function admin(array $permissions = ['donations.view', 'donations.manage'], string $role = 'moderator'): User
    {
        $user = User::factory()->create(['role' => $role]);
        foreach ($permissions as $p) {
            DB::table('user_permissions')->insert(['user_id' => $user->id, 'permission_code' => $p]);
        }
        $this->actingAs($user)->withSession(['shared_token_version' => 1, 'shared_expires_at' => time() + 3600]);

        return $user;
    }

    private function donation(?int $campaign = null): int
    {
        return DB::table('donations')->insertGetId(['reference_no' => 'TEST-ONE', 'donor_name' => 'متبرع اختبار', 'amount' => 125.50, 'campaign_id' => $campaign, 'status' => 'pending', 'created_at' => '2026-12-01 10:00:00']);
    }

    private function news(string $scope = 'fund'): int
    {
        return DB::table('news_items')->insertGetId(['title_ar' => 'خبر اختبار', 'slug' => 'test-'.$scope, 'content_ar' => 'محتوى الخبر', 'scope' => $scope]);
    }

    public function test_anonymous_requests_require_authentication(): void
    {
        $this->getJson('/api/v1/donations')->assertUnauthorized();
    }

    public function test_login_uses_existing_hash_and_does_not_replace_it(): void
    {
        $u = User::factory()->create();
        $hash = $u->password_hash;
        $this->postJson('/api/v1/login', ['identity' => $u->username, 'password' => 'password'])->assertOk()->assertJsonPath('user.id', $u->id)->assertJsonMissingPath('user.password_hash');
        $this->assertSame($hash, $u->fresh()->password_hash);
        $this->getJson('/api/v1/me')->assertOk();
    }

    #[TestWith(['member'])] #[TestWith(['branch_admin'])]
    public function test_accounts_outside_fund_administration_can_login_to_site_but_cannot_access_admin_routes(string $role): void
    {
        $u = User::factory()->create(['role' => $role]);
        $this->postJson('/api/v1/login', ['identity' => $u->username, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.is_admin', false);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('user.is_admin', false);
        $this->getJson('/api/v1/dashboard')->assertForbidden();
        $this->getJson('/api/v1/donations')->assertForbidden();
    }

    public function test_wrong_password_does_not_authenticate(): void
    {
        $u = User::factory()->create();
        $this->postJson('/api/v1/login', ['identity' => $u->email, 'password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('identity');
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_stopping_account_revokes_current_session(): void
    {
        $u = $this->admin();
        DB::table('users')->where('id', $u->id)->update(['status' => 'suspended']);
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_token_version_change_revokes_current_session(): void
    {
        $u = $this->admin();
        DB::table('users')->where('id', $u->id)->update(['token_version' => 2]);
        $this->getJson('/api/v1/donations')->assertUnauthorized();
    }

    public function test_removing_shared_permission_takes_effect_immediately(): void
    {
        $u = $this->admin(['donations.view']);
        $this->getJson('/api/v1/donations')->assertOk();
        DB::table('user_permissions')->where('user_id', $u->id)->delete();
        $this->getJson('/api/v1/donations')->assertForbidden();
    }

    public function test_read_permission_cannot_change_a_donation(): void
    {
        $this->admin(['donations.view']);
        $id = $this->donation();
        $this->postJson('/api/v1/donations/'.$id.'/status', ['status' => 'approved', 'note' => 'تحقق الاستلام'])->assertForbidden();
        $this->assertDatabaseHas('donations', ['id' => $id, 'status' => 'pending']);
    }

    public function test_approval_is_idempotent_and_refund_reverses_campaign_total(): void
    {
        $this->admin();
        $c = DB::table('donation_campaigns')->insertGetId(['title_ar' => 'حملة اختبار']);
        $id = $this->donation($c);
        $this->postJson('/api/v1/donations/'.$id.'/status', ['status' => 'approved', 'note' => 'تم تأكيد الاستلام'])->assertOk();
        $this->postJson('/api/v1/donations/'.$id.'/status', ['status' => 'approved', 'note' => 'طلب مكرر'])->assertOk();
        $this->assertSame(125.50, (float) DB::table('donation_campaigns')->where('id', $c)->value('raised_amount'));
        $this->postJson('/api/v1/donations/'.$id.'/status', ['status' => 'refunded', 'note' => 'تم رد المبلغ للمتبرع'])->assertOk();
        $this->assertSame(0.0, (float) DB::table('donation_campaigns')->where('id', $c)->value('raised_amount'));
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'management.refunded', 'target_id' => (string) $id]);
    }

    public function test_closed_donation_cannot_be_reapproved(): void
    {
        $this->admin();
        $id = $this->donation();
        DB::table('donations')->where('id', $id)->update(['status' => 'rejected']);
        $this->postJson('/api/v1/donations/'.$id.'/status', ['status' => 'approved', 'note' => 'محاولة إعادة الاعتماد'])->assertConflict();
    }

    public function test_manual_entry_stays_pending_and_cannot_set_protected_fields(): void
    {
        $this->admin();
        $this->postJson('/api/v1/donations', ['donor_name' => 'متبرع', 'amount' => '99.95', 'is_anonymous' => true, 'payment_method' => 'bank_transfer', 'status' => 'approved', 'user_id' => 999])->assertCreated()->assertJsonPath('record.status', 'pending')->assertJsonPath('record.public_display_name', 'فاعل خير');
        $this->assertDatabaseHas('donations', ['status' => 'pending', 'user_id' => null, 'amount' => 99.95]);
    }

    public function test_zero_amount_is_rejected_without_creating_a_record(): void
    {
        $this->admin();
        $this->postJson('/api/v1/donations', ['donor_name' => 'متبرع', 'amount' => 0, 'is_anonymous' => false, 'payment_method' => 'cash'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertDatabaseCount('donations', 0);
    }

    public function test_fund_news_cannot_read_or_modify_family_news(): void
    {
        $this->admin(['news.view', 'news.edit']);
        $family = $this->news('family');
        $fund = $this->news();
        $this->getJson('/api/v1/fund-news')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $fund);
        $this->getJson('/api/v1/fund-news/'.$family)->assertNotFound();
        $this->putJson('/api/v1/fund-news/'.$family, ['title_ar' => 'تعديل', 'content_ar' => 'محتوى', 'status' => 'draft', 'visibility' => 'public'])->assertNotFound();
        $this->assertDatabaseHas('news_items', ['id' => $family, 'title_ar' => 'خبر اختبار']);
    }

    public function test_news_creation_forces_fund_scope_and_ignores_other_scope_input(): void
    {
        $this->admin(['news.view', 'news.create']);
        $this->postJson('/api/v1/fund-news', ['title_ar' => 'مبادرة', 'content_ar' => 'أثر مستدام', 'status' => 'draft', 'visibility' => 'public', 'scope' => 'family', 'branch_id' => 999])->assertCreated()->assertJsonPath('record.scope', 'fund')->assertJsonPath('record.branch_id', null);
    }

    public function test_fund_about_preserves_unknown_settings_and_rejects_stale_edits(): void
    {
        $this->admin(['cms.manage']);
        DB::table('family_settings')->insert(['setting_key' => 'fund_about', 'setting_value' => '{"mission":"قديمة","custom_sections":[{"id":"keep"}]}']);
        $v = $this->getJson('/api/v1/fund/about')->assertOk()->json('version');
        $this->putJson('/api/v1/fund/about', ['version' => $v, 'mission' => 'رسالة جديدة', 'untrusted' => 'ignored'])->assertOk()->assertJsonPath('data.custom_sections.0.id', 'keep')->assertJsonMissingPath('data.untrusted');
        $this->putJson('/api/v1/fund/about', ['version' => $v, 'mission' => 'نسخة قديمة'])->assertConflict();
        $stored = json_decode(DB::table('family_settings')->value('setting_value'), true);
        $this->assertSame('رسالة جديدة', $stored['mission']);
    }

    public function test_image_upload_uses_shared_media_and_private_media_is_not_public(): void
    {
        $this->admin(['news.media_upload']);
        $r = $this->postJson('/api/v1/uploads', ['file' => UploadedFile::fake()->image('cover.jpg', 20, 20)])->assertCreated();
        $url = $r->json('url');
        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        DB::table('media_files')->update(['is_private' => 1]);
        $this->get($url)->assertNotFound();
    }

    public function test_forged_shared_token_is_refused(): void
    {
        config(['shared.auth_url' => 'https://identity.example']);
        Http::preventStrayRequests();
        Http::fake(['https://identity.example/api/auth/me' => Http::response([], 401)]);
        $this->postJson('/api/v1/session/bridge', ['token' => 'forged'])->assertUnauthorized();
        Http::assertSentCount(1);
    }

    public function test_bridge_accepts_only_current_identity_from_shared_service(): void
    {
        $u = User::factory()->create();
        config(['shared.auth_url' => 'https://identity.example']);
        Http::preventStrayRequests();
        Http::fake(['https://identity.example/api/auth/me' => Http::response(['user' => ['id' => $u->id, 'token_version' => 1]], 200)]);
        $this->postJson('/api/v1/session/bridge', ['token' => 'valid-from-service'])->assertOk()->assertJsonPath('user.id', $u->id);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer valid-from-service'));
    }

    public function test_contact_settings_can_be_published_with_cms_permission_and_keep_other_content(): void
    {
        $this->admin(['cms.manage']);
        DB::table('family_settings')->insert(['setting_key' => 'fund_about', 'setting_value' => '{"mission":"keep","private_notes":"keep-private"}']);
        $version = $this->getJson('/api/v1/fund/about')->assertOk()->json('version');
        $this->putJson('/api/v1/fund/about', ['version' => $version, 'contact_email' => 'info@example.org', 'contact_phone' => '+966554459369'])->assertOk()->assertJsonPath('data.mission', 'keep')->assertJsonPath('data.contact_email', 'info@example.org');
        $this->getJson('/api/v1/public/fund')->assertOk()->assertJsonPath('about.contact_email', 'info@example.org')->assertJsonMissingPath('about.private_notes');
        $version = $this->getJson('/api/v1/fund/about')->json('version');
        $this->putJson('/api/v1/fund/about', ['version' => $version, 'contact_email' => 'javascript:bad', 'contact_phone' => 'https://bad.example'])->assertUnprocessable()->assertJsonValidationErrors(['contact_email', 'contact_phone']);
        $this->assertSame('info@example.org', json_decode(DB::table('family_settings')->where('setting_key', 'fund_about')->value('setting_value'), true)['contact_email']);
    }

    public function test_contact_settings_cannot_be_changed_without_cms_permission(): void
    {
        $this->admin(['donations.view']);
        $this->putJson('/api/v1/fund/about', ['version' => str_repeat('0', 64), 'contact_email' => 'wrong@example.org'])->assertForbidden();
        $this->assertDatabaseCount('family_settings', 0);
    }
}
