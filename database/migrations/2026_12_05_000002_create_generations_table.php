<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            // Our own id. Sent as the Idempotency-Key and in metadata, so we can
            // match webhooks that arrive before the create request returns.
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider_id')->nullable()->unique();
            $table->string('status')->index();

            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');

            // Money, all integer nanodollars.
            $table->bigInteger('estimated_price_nano');
            $table->bigInteger('max_price_nano');
            $table->unsignedInteger('markup_bps');
            $table->bigInteger('provider_cost_nano')->nullable();
            $table->bigInteger('price_nano')->nullable();

            // Rates this generation is billed at (nanodollars per 1M tokens), from Pixelforge.
            $table->bigInteger('rate_input_text_nano')->nullable();
            $table->bigInteger('rate_input_image_nano')->nullable();
            $table->bigInteger('rate_output_nano')->nullable();
            $table->bigInteger('rate_reasoning_nano')->nullable();

            $table->unsignedInteger('input_text_tokens')->nullable();
            $table->unsignedInteger('input_image_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            $table->unsignedSmallInteger('submit_attempts')->default(0);
            // True once a create request ended without a clear answer (timeout,
            // 5xx). Pixelforge may then have the generation, so we keep retrying
            // with the same Idempotency-Key instead of ever giving up as "failed".
            $table->boolean('submission_uncertain')->default(false);
            $table->timestamp('last_submit_attempt_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();

            $table->timestamp('provider_created_at')->nullable();
            $table->timestamp('started_at')->nullable();
            // Pixelforge bills on the UTC day a generation completed.
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
