<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('demande_camions', function (Blueprint $table) {
            $table->string('passage_status', 20)->default('expected')->after('rdv_hash');
            $table->timestamp('arrived_at')->nullable()->after('passage_status');
            $table->timestamp('entered_at')->nullable()->after('arrived_at');
            $table->timestamp('yard_at')->nullable()->after('entered_at');
            $table->timestamp('exited_at')->nullable()->after('yard_at');
            $table->timestamp('closed_at')->nullable()->after('exited_at');
            $table->foreignId('current_terminal_id')->nullable()->after('closed_at')->constrained('terminals')->nullOnDelete();
            $table->unsignedBigInteger('last_passage_event_id')->nullable()->after('current_terminal_id');

            $table->index('passage_status', 'demande_camions_passage_status_idx');
            $table->index('arrived_at', 'demande_camions_arrived_at_idx');
            $table->index('entered_at', 'demande_camions_entered_at_idx');
            $table->index('exited_at', 'demande_camions_exited_at_idx');
            $table->index('current_terminal_id', 'demande_camions_current_terminal_idx');
        });
    }

    public function down(): void
    {
        Schema::table('demande_camions', function (Blueprint $table) {
            $table->dropIndex('demande_camions_passage_status_idx');
            $table->dropIndex('demande_camions_arrived_at_idx');
            $table->dropIndex('demande_camions_entered_at_idx');
            $table->dropIndex('demande_camions_exited_at_idx');
            $table->dropIndex('demande_camions_current_terminal_idx');
            $table->dropConstrainedForeignId('current_terminal_id');
            $table->dropColumn([
                'passage_status',
                'arrived_at',
                'entered_at',
                'yard_at',
                'exited_at',
                'closed_at',
                'last_passage_event_id',
            ]);
        });
    }
};
