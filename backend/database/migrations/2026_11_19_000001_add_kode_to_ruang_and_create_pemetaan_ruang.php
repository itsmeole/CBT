<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ruang', function (Blueprint $table) {
            $table->string('kode', 20)->nullable()->after('id');
        });

        // Pemetaan tetap siswa ke ruang ujian (sekali per tahun ajaran); dipakai saat menempatkan peserta pada jadwal.
        Schema::create('pemetaan_ruang', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tahun_ajaran_id')->constrained('tahun_ajaran')->cascadeOnDelete();
            $table->foreignId('siswa_id')->constrained('siswa')->cascadeOnDelete();
            $table->foreignId('ruang_id')->constrained('ruang')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['tahun_ajaran_id', 'siswa_id']);
            $table->index('ruang_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pemetaan_ruang');
        Schema::table('ruang', function (Blueprint $table) {
            $table->dropColumn('kode');
        });
    }
};
