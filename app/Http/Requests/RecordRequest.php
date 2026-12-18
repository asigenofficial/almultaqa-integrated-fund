<?php

namespace App\Http\Requests;

use App\Services\SharedAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        $d = config('management.'.$this->route('resource'));
        if (! $d || ! $this->user()) {
            return false;
        }
        $a = app(SharedAccess::class);
        $a->global($this->user());

        return $a->allows($this->user(), $d[$this->isMethod('POST') ? 'create' : 'edit']);
    }

    public function rules(): array
    {
        $text = ['nullable', 'string', 'max:12000'];
        $short = ['nullable', 'string', 'max:240'];
        $url = ['nullable', 'string', 'max:2048', 'regex:~^(https?://[^\\s]+|/(?!/)[^\\s]*)$~u'];

        return match ($this->route('resource')) {
            'payment-methods' => [
                'name_ar' => 'required|string|max:160', 'name_en' => 'nullable|string|max:160',
                'type' => ['required', Rule::in(['bank_transfer', 'cash', 'other'])],
                'bank_name' => $short, 'account_name' => $short, 'account_number' => $short,
                'iban' => ['nullable', 'required_if:type,bank_transfer', 'string', 'regex:/^SA[0-9]{22}$/'],
                'instructions' => $text, 'requires_proof' => 'required|boolean', 'is_active' => 'required|boolean',
                'sort_order' => 'required|integer|min:0|max:99999',
            ],
            'fund-news' => [
                'title_ar' => 'required|string|max:240', 'title_en' => $short, 'content_ar' => 'required|string|max:30000', 'content_en' => $text,
                'summary_ar' => 'nullable|string|max:1200', 'summary_en' => 'nullable|string|max:1200',
                'category_id' => ['nullable', 'integer', Rule::exists('news_categories', 'id')],
                'status' => ['required', Rule::in(['draft', 'published', 'archived'])], 'visibility' => ['required', Rule::in(['public', 'hidden'])],
                'published_at' => 'nullable|date', 'cover_image' => $url, 'video_url' => $url,
                'media' => 'sometimes|array|max:20', 'media.*.url' => array_merge(['required'], $url), 'media.*.media_type' => ['required', Rule::in(['image', 'video'])], 'media.*.caption_ar' => $short,
            ],
            'campaigns' => [
                'title_ar' => 'required|string|max:240', 'title_en' => $short, 'description_ar' => $text, 'description_en' => $text,
                'target_amount' => 'required|numeric|min:0|max:999999999.99|decimal:0,2', 'min_amount' => 'required|numeric|min:1|max:999999999.99|decimal:0,2',
                'start_date' => 'nullable|date_format:Y-m-d', 'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
                'status' => ['required', Rule::in(['draft', 'active', 'paused', 'completed', 'archived'])], 'visibility' => ['required', Rule::in(['public', 'hidden'])],
                'sort_order' => 'required|integer|min:0|max:99999', 'cover_image' => $url,
            ],
            'achievements', 'library' => [
                'title_ar' => 'required|string|max:240', 'title_en' => $short, 'summary_ar' => 'nullable|string|max:3000', 'summary_en' => 'nullable|string|max:3000',
                'image_url' => $url, 'link_url' => $url,
                'status' => ['required', Rule::in(['draft', 'published', 'archived'])], 'visibility' => ['required', Rule::in(['public', 'hidden'])],
                'sort_order' => 'required|integer|min:0|max:99999',
                'media' => 'sometimes|array|max:20', 'media.*.url' => array_merge(['required'], $url), 'media.*.media_type' => ['required', Rule::in(['image', 'video'])], 'media.*.caption_ar' => $short,
            ],
            'donations' => [
                'payment_method_id' => ['nullable', 'integer', Rule::exists('fund_payment_methods', 'id')],
                'proof' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|extensions:jpg,jpeg,png,webp,pdf|max:8192',
                'transfer_reference' => 'nullable|string|max:160',
                'donor_name' => 'required|string|max:160', 'donor_phone' => 'nullable|string|max:32', 'donor_email' => 'nullable|email|max:160',
                'amount' => 'required|numeric|min:1|max:500000|decimal:0,2', 'is_anonymous' => 'required|boolean',
                'campaign_id' => ['nullable', 'integer', Rule::exists('donation_campaigns', 'id')],
                'payment_method' => ['required', Rule::in(['bank_transfer', 'cash', 'other'])], 'note' => $text,
            ], default => [],
        };
    }

    public function messages(): array
    {
        return ['iban.regex' => 'أدخل آيبانًا سعوديًا يبدأ بـ SA ثم ٢٢ رقمًا، دون مسافات.', 'iban.required_if' => 'أدخل الآيبان البنكي عند اختيار التحويل البنكي.', 'required' => 'هذا الحقل مطلوب.', 'date' => 'أدخل تاريخًا صحيحًا.', 'after_or_equal' => 'تاريخ النهاية يجب ألا يسبق البداية.', 'exists' => 'السجل المحدد غير موجود.', 'email' => 'أدخل بريدًا إلكترونيًا صحيحًا.', 'numeric' => 'أدخل مبلغًا صحيحًا.', 'decimal' => 'يسمح بمنزلتين عشريتين كحد أقصى.', 'regex' => 'أدخل رابطًا صالحًا يبدأ بـ https:// أو مسارًا محليًا.'];
    }
}
