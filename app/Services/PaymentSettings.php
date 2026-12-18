<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class PaymentSettings
{
    private const KEY = 'payment_gateway';

    public const SECRETS = ['moyasar_secret_key', 'tuwaiq_secret_key', 'tuwaiq_publishable_key', 'tuwaiq_webhook_secret'];

    public const PLAIN = ['provider', 'mode', 'public_base_url', 'tuwaiq_api_base_url'];

    /**
     * @return array<string, mixed>
     */
    public function stored(): array
    {
        $json = DB::table('family_settings')->where('setting_key', self::KEY)->value('setting_value');

        return json_decode((string) $json, true) ?: [];
    }

    public function value(string $field): string
    {
        $stored = $this->stored()[$field] ?? '';
        if ($stored === '' || $stored === null) {
            return $this->fallback($field);
        }
        if (in_array($field, self::SECRETS, true)) {
            try {
                return Crypt::decryptString($stored);
            } catch (\Throwable) {
                return '';
            }
        }

        return (string) $stored;
    }

    private function fallback(string $field): string
    {
        return match ($field) {
            'moyasar_secret_key' => (string) config('fund-payments.moyasar_secret_key'),
            'public_base_url' => (string) config('fund-payments.public_base_url'),
            'provider' => 'moyasar',
            'mode' => 'test',
            default => '',
        };
    }

    /**
     * Admin-safe view: secrets are never returned, only whether they are set and their last 4 characters.
     *
     * @return array<string, mixed>
     */
    public function masked(): array
    {
        $out = [];
        foreach (self::PLAIN as $field) {
            $out[$field] = $this->value($field);
        }
        foreach (self::SECRETS as $field) {
            $secret = $this->value($field);
            $out['has_'.$field] = $secret !== '';
            $out[$field.'_hint'] = $secret !== '' ? '••••'.substr($secret, -4) : '';
        }

        return $out;
    }

    /**
     * Empty or missing secret fields keep their stored value; a null clears nothing.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(array $data): void
    {
        $current = $this->stored();
        foreach (self::PLAIN as $field) {
            if (array_key_exists($field, $data)) {
                $current[$field] = trim((string) $data[$field]);
            }
        }
        foreach (self::SECRETS as $field) {
            if (isset($data['clear_'.$field]) && $data['clear_'.$field]) {
                unset($current[$field]);
            } elseif (isset($data[$field]) && trim((string) $data[$field]) !== '') {
                $current[$field] = Crypt::encryptString(trim((string) $data[$field]));
            }
        }
        $json = json_encode($current, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        DB::table('family_settings')->updateOrInsert(['setting_key' => self::KEY], ['setting_value' => $json, 'updated_at' => now('UTC')->format('Y-m-d H:i:s')]);
    }
}
