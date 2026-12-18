<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FundSections
{
    public const KEYS = ['achievements', 'library'];

    private const SETTING = 'fund_sections';

    /**
     * Section visibility; sections are shown unless the manager hid them.
     *
     * @return array<string, bool>
     */
    public function visibility(): array
    {
        $stored = json_decode((string) DB::table('family_settings')->where('setting_key', self::SETTING)->value('setting_value'), true) ?: [];

        return collect(self::KEYS)->mapWithKeys(fn (string $key) => [$key => (bool) ($stored[$key] ?? true)])->all();
    }

    /**
     * @param  array<string, bool>  $changes
     * @return array<string, bool>
     */
    public function save(array $changes): array
    {
        $merged = array_merge($this->visibility(), array_intersect_key($changes, array_flip(self::KEYS)));
        DB::table('family_settings')->updateOrInsert(['setting_key' => self::SETTING], ['setting_value' => json_encode($merged), 'updated_at' => now('UTC')->format('Y-m-d H:i:s')]);

        return $merged;
    }

    public function tableReady(): bool
    {
        return Schema::hasTable('fund_showcase_items');
    }
}
