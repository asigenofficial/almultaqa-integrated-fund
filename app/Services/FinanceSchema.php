<?php

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanceSchema
{
    public function install(): void
    {
        DB::transaction(function (): void {
            if (! Schema::hasTable('fund_payment_methods')) {
                Schema::create('fund_payment_methods', function (Blueprint $t): void {
                    $t->id();
                    $t->string('name_ar', 160);
                    $t->string('name_en', 160)->nullable();
                    $t->string('type', 32);
                    foreach (['bank_name', 'account_name', 'account_number', 'iban'] as $field) {
                        $t->string($field)->nullable();
                    }
                    $t->text('instructions')->nullable();
                    $t->boolean('requires_proof')->default(false);
                    $t->boolean('is_active')->default(false)->index();
                    $t->unsignedInteger('sort_order')->default(0);
                    $t->timestamp('created_at');
                });
            }
            if (! Schema::hasTable('fund_donation_details')) {
                Schema::create('fund_donation_details', function (Blueprint $t): void {
                    $t->foreignId('donation_id')->primary()->constrained('donations')->restrictOnDelete();
                    $t->foreignId('payment_method_id')->nullable()->constrained('fund_payment_methods')->restrictOnDelete();
                    $t->string('method_name')->nullable();
                    $t->string('transfer_reference')->nullable();
                    $t->string('proof_path')->nullable();
                    $t->string('proof_mime', 80)->nullable();
                    $t->string('proof_name')->nullable();
                    $t->string('submission_hash', 64)->nullable();
                });
            }
            if (! Schema::hasTable('fund_donation_reviews')) {
                Schema::create('fund_donation_reviews', function (Blueprint $t): void {
                    $t->id();
                    $t->foreignId('donation_id')->constrained('donations')->restrictOnDelete();
                    $t->string('from_status', 32);
                    $t->string('to_status', 32);
                    $t->text('note');
                    $t->unsignedBigInteger('actor_id')->nullable();
                    $t->string('actor_name');
                    $t->timestamp('created_at')->index();
                });
            }
            if (! Schema::hasTable('fund_showcase_items')) {
                Schema::create('fund_showcase_items', function (Blueprint $t): void {
                    $t->id();
                    $t->string('scope', 32)->index();
                    $t->string('title_ar', 240);
                    $t->string('title_en', 240)->nullable();
                    $t->text('summary_ar')->nullable();
                    $t->text('summary_en')->nullable();
                    $t->string('image_url', 2048)->nullable();
                    $t->string('link_url', 2048)->nullable();
                    $t->string('status', 32)->default('published')->index();
                    $t->string('visibility', 32)->default('public');
                    $t->unsignedInteger('sort_order')->default(0);
                    $t->timestamp('created_at');
                });
            }
            if (! Schema::hasTable('fund_showcase_media')) {
                Schema::create('fund_showcase_media', function (Blueprint $t): void {
                    $t->id();
                    $t->foreignId('showcase_item_id')->constrained('fund_showcase_items')->cascadeOnDelete();
                    $t->string('media_type', 16)->default('image');
                    $t->string('url', 2048);
                    $t->string('caption_ar', 240)->nullable();
                    $t->unsignedInteger('sort_order')->default(0);
                    $t->timestamp('created_at');
                });
            }
            if (! Schema::hasTable('fund_payment_attempts')) {
                Schema::create('fund_payment_attempts', function (Blueprint $t): void {
                    $t->uuid('id')->primary();
                    $t->string('access_hash', 64);
                    $t->string('payload_hash', 64);
                    $t->text('donor_data');
                    $t->unsignedBigInteger('amount_minor');
                    $t->string('currency', 3)->default('SAR');
                    $t->string('status', 32)->default('creating')->index();
                    $t->uuid('invoice_id')->nullable()->unique();
                    $t->string('checkout_url', 2048)->nullable();
                    $t->foreignId('donation_id')->nullable()->unique()->constrained('donations')->restrictOnDelete();
                    $t->timestamp('created_at');
                    $t->timestamp('updated_at');
                });
            }
        });
    }
}
