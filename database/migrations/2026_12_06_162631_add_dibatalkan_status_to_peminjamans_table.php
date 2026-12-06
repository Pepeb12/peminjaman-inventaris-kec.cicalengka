<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE peminjamans MODIFY COLUMN status ENUM('Menunggu Proses', 'Menunggu Cetak Bukti', 'Dipinjam', 'Selesai', 'Ditolak', 'Dibatalkan') DEFAULT 'Menunggu Proses'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE peminjamans MODIFY COLUMN status ENUM('Menunggu Proses', 'Menunggu Cetak Bukti', 'Dipinjam', 'Selesai', 'Ditolak') DEFAULT 'Menunggu Proses'");
    }
};
