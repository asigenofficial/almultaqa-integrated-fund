<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FinanceSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentSettingsTest extends TestCase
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
        $this->withoutVite();
    }

    private function admin(array $permissions): User
    {
        $user = User::factory()->create(['role' => 'moderator']);
        foreach ($permissions as $permission) {
            DB::table('user_permissions')->insert(['user_id' => $user->id, 'permission_code' => $permission]);
        }
        $this->actingAs($user)->withSession(['shared_token_version' => 1, 'shared_expires_at' => time() + 3600]);

        return $user;
    }

    public function test_settings_require_manage_permission(): void
    {
        $this->admin(['donations.view']);

        $this->getJson('/api/v1/finance/settings')->assertForbidden();
        $this->putJson('/api/v1/finance/settings', ['provider' => 'tuwaiq'])->assertForbidden();
    }

    public function test_secrets_are_encrypted_masked_and_kept_when_left_blank(): void
    {
        $this->admin(['donations.manage']);

        $this->putJson('/api/v1/finance/settings', ['provider' => 'tuwaiq', 'tuwaiq_api_base_url' => 'https://api.example.test', 'tuwaiq_secret_key' => 'tw_secret_123456'])
            ->assertOk()
            ->assertJsonPath('settings.has_tuwaiq_secret_key', true)
            ->assertJsonPath('settings.tuwaiq_secret_key_hint', '••••3456')
            ->assertJsonMissingPath('settings.tuwaiq_secret_key');
        $this->assertStringNotContainsString('tw_secret_123456', (string) DB::table('family_settings')->where('setting_key', 'payment_gateway')->value('setting_value'));

        $this->putJson('/api/v1/finance/settings', ['mode' => 'live', 'tuwaiq_secret_key' => ''])->assertOk()->assertJsonPath('settings.has_tuwaiq_secret_key', true);
        $this->putJson('/api/v1/finance/settings', ['clear_tuwaiq_secret_key' => true])->assertOk()->assertJsonPath('settings.has_tuwaiq_secret_key', false);
    }

    public function test_settings_reject_non_https_urls(): void
    {
        $this->admin(['donations.manage']);

        $this->putJson('/api/v1/finance/settings', ['public_base_url' => 'http://insecure.example'])->assertUnprocessable();
    }
}
