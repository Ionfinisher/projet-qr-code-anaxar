<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLE = 'demandes_rdv';

    private const COLUMN = 'status';

    private const WIDTH = 255;

    private const PREVIOUS_WIDTH = 20;

    public function up(): void
    {
        $this->resize(self::WIDTH);
    }

    public function down(): void
    {
        $hasLongerStatus = DB::table(self::TABLE)
            ->whereRaw('LENGTH('.self::COLUMN.') > ?', [self::PREVIOUS_WIDTH])
            ->exists();

        if ($hasLongerStatus) {
            throw new RuntimeException(
                'Impossible de rétrécir demandes_rdv.status à 20 : des valeurs plus longues existent.'
            );
        }

        $this->resize(self::PREVIOUS_WIDTH);
    }

    private function resize(int $width): void
    {
        match (DB::getDriverName()) {
            'pgsql' => DB::statement(sprintf(
                'ALTER TABLE %s ALTER COLUMN %s TYPE varchar(%d)',
                self::TABLE,
                self::COLUMN,
                $width
            )),
            'mysql', 'mariadb' => DB::statement(sprintf(
                "ALTER TABLE %s MODIFY %s VARCHAR(%d) NOT NULL DEFAULT 'en_attente'",
                self::TABLE,
                self::COLUMN,
                $width
            )),
            // SQLite n'applique pas les longueurs VARCHAR : rien à faire.
            'sqlite' => null,
            default => throw new RuntimeException(
                'Driver de base de données non supporté pour redimensionner demandes_rdv.status.'
            ),
        };
    }
};
