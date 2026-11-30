<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passage_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('demande_rdv_id')->constrained('demandes_rdv')->cascadeOnDelete();
            $table->foreignId('demande_camion_id')->constrained('demande_camions')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('terminal_id')->nullable()->constrained('terminals')->nullOnDelete();
            $table->string('type', 20);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->timestamp('occurred_at');
            $table->boolean('is_derogation')->default(false);
            $table->string('derogation_reason', 500)->nullable();
            $table->json('meta')->nullable();
            $table->string('prev_hash', 64)->nullable();
            $table->string('hash', 64);
            $table->timestamps();

            $table->index(['demande_camion_id', 'occurred_at'], 'passage_events_camion_occurred_idx');
            $table->index(['demande_rdv_id', 'occurred_at'], 'passage_events_demande_occurred_idx');
            $table->index(['type', 'occurred_at'], 'passage_events_type_occurred_idx');
            $table->index(['terminal_id', 'occurred_at'], 'passage_events_terminal_occurred_idx');
            $table->index('hash', 'passage_events_hash_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passage_events');
    }
};
