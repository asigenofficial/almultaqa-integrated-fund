<?php

namespace App\Http\Controllers;

use App\Services\FundSections;
use App\Services\SharedAccess;
use App\Services\SharedChangeLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FundController extends Controller
{
    public function __construct(private SharedAccess $access, private SharedChangeLog $audit) {}

    public function show(Request $request): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'cms.manage');
        $value = DB::table('family_settings')->where('setting_key', 'fund_about')->value('setting_value') ?? '{}';

        return response()->json(['data' => json_decode($value, true) ?: [], 'version' => hash('sha256', $value)]);
    }

    public function sections(Request $request, FundSections $sections): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'cms.manage');

        return response()->json(['sections' => $sections->visibility()]);
    }

    public function updateSections(Request $request, FundSections $sections): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'cms.manage');
        $data = $request->validate(['achievements' => 'sometimes|boolean', 'library' => 'sometimes|boolean']);
        $saved = $sections->save($data);
        $this->audit->record($request->user(), 'updated', 'settings', 'fund_sections');

        return response()->json(['sections' => $saved, 'message' => 'تم تحديث ظهور الأقسام.']);
    }

    public function update(Request $request): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'cms.manage');
        $rules = ['version' => 'required|string|size:64', 'objectives' => 'sometimes|array|max:30', 'objectives.*' => 'required|string|max:600', 'objectives_en' => 'sometimes|array|max:30', 'objectives_en.*' => 'required|string|max:600'];
        foreach (['hero_badge', 'hero_title', 'hero_subtitle', 'mission', 'mission_badge', 'mission_title', 'vision', 'vision_badge', 'vision_title', 'objectives_title', 'bank_name', 'iban', 'general_fund_badge', 'general_fund_title', 'general_fund_desc', 'general_fund_btn'] as $field) {
            $rules[$field] = 'sometimes|nullable|string|max:5000';
            $rules[$field.'_en'] = 'sometimes|nullable|string|max:5000';
        }
        $rules['contact_email'] = 'sometimes|nullable|email|max:160';
        $rules['contact_phone'] = ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,32}$/'];
        $rules['contact_address'] = 'sometimes|nullable|string|max:500';
        $rules['contact_hours'] = 'sometimes|nullable|string|max:240';
        $rules['hero_image'] = ['sometimes', 'nullable', 'string', 'max:2048', 'regex:~^(https?://[^\\s]+|/(?!/)[^\\s]*)$~u'];
        $data = $request->validate($rules);

        return DB::transaction(function () use ($data, $request): JsonResponse {
            DB::table('family_settings')->insertOrIgnore(['setting_key' => 'fund_about', 'setting_value' => '{}', 'updated_at' => now('UTC')->format('Y-m-d H:i:s')]);
            $row = DB::table('family_settings')->where('setting_key', 'fund_about')->lockForUpdate()->first();
            abort_unless(hash_equals(hash('sha256', $row->setting_value), $data['version']), 409, 'تم تعديل المحتوى من جلسة أخرى. أعد تحميل الصفحة قبل الحفظ.');
            unset($data['version']);
            foreach ($data as $key => $value) {
                $data[$key] = is_array($value) ? array_map(fn ($v) => strip_tags($v), $value) : (is_string($value) ? strip_tags($value) : $value);
            }
            $merged = array_replace(json_decode($row->setting_value, true) ?: [], $data);
            $json = json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            DB::table('family_settings')->where('setting_key', 'fund_about')->update(['setting_value' => $json, 'updated_at' => now('UTC')->format('Y-m-d H:i:s')]);
            $this->audit->record($request->user(), 'updated', 'settings', 'fund_about');

            return response()->json(['data' => $merged, 'version' => hash('sha256', $json), 'message' => 'تم تحديث محتوى الصندوق.']);
        });
    }
}
