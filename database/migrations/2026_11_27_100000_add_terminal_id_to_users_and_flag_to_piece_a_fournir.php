<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'terminal_id')) {
                $table->foreignId('terminal_id')
                    ->nullable()
                    ->constrained('terminals')
                    ->nullOnDelete();
            }
        });

        Schema::table('piece_a_fournir', function (Blueprint $table) {
            if (! Schema::hasColumn('piece_a_fournir', 'validated_by_terminal_admin')) {
                $table->boolean('validated_by_terminal_admin')
                    ->default(false);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('piece_a_fournir', function (Blueprint $table) {
            if (Schema::hasColumn('piece_a_fournir', 'validated_by_terminal_admin')) {
                $table->dropColumn('validated_by_terminal_admin');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'terminal_id')) {
                $table->dropForeign(['terminal_id']);
                $table->dropColumn('terminal_id');
            }
        });
    }
};
