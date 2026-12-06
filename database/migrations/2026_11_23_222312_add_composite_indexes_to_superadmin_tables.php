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
        Schema::table('pengguna', function (Blueprint $table) {
            $table->index(['peran', 'created_at'], 'idx_pengguna_peran_created_at');
        });

        Schema::table('profil_perusahaan', function (Blueprint $table) {
            $table->index(['status_verifikasi', 'created_at'], 'idx_profil_perusahaan_status_created_at');
            $table->index('created_at', 'idx_profil_perusahaan_created_at');
        });

        Schema::table('profil_pelamar', function (Blueprint $table) {
            $table->index('created_at', 'idx_profil_pelamar_created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pengguna', function (Blueprint $table) {
            $table->dropIndex('idx_pengguna_peran_created_at');
        });

        Schema::table('profil_perusahaan', function (Blueprint $table) {
            $table->dropIndex('idx_profil_perusahaan_status_created_at');
            $table->dropIndex('idx_profil_perusahaan_created_at');
        });

        Schema::table('profil_pelamar', function (Blueprint $table) {
            $table->dropIndex('idx_profil_pelamar_created_at');
        });
    }
};
