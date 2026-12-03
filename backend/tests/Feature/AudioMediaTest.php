<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\Mapel;
use App\Models\User;
use App\Services\HtmlSanitizerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AudioMediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_audio_dengan_url_absolut_server_ini_disimpan_sebagai_path_relatif_dan_tetap_bisa_diputar(): void
    {
        config(['app.url' => 'https://ujian.example.sch.id']);

        $hasil = HtmlSanitizerService::sanitize('<p>Dengar</p><audio controls src="https://ujian.example.sch.id/storage/media_soal/a_1.mp3"></audio>');

        $this->assertStringContainsString('src="/storage/media_soal/a_1.mp3"', $hasil);
        $this->assertStringContainsString('controls', $hasil);
    }

    public function test_audio_dari_server_lain_tetap_dibuang_srcnya(): void
    {
        config(['app.url' => 'https://ujian.example.sch.id']);

        $hasil = HtmlSanitizerService::sanitize('<audio controls src="https://evil.example/storage/media_soal/a.mp3"></audio>');

        $this->assertStringNotContainsString('src=', $hasil);
    }

    public function test_audio_di_opsi_jawaban_ikut_tersimpan_saat_soal_dibuat(): void
    {
        config(['app.url' => 'https://ujian.example.sch.id']);
        $operator = User::factory()->role('operator')->create();
        $mapel = Mapel::create(['kode' => 'BIG', 'nama' => 'B. Inggris']);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);

        $id = $this->actingAs($operator, 'sanctum')->postJson('/api/v1/bank-soal', [
            'mapel_id' => $mapel->id,
            'guru_id' => $guru->id,
            'tipe' => 'pg',
            'konten' => '<audio controls src="https://ujian.example.sch.id/storage/media_soal/s.mp3"></audio><p>Apa?</p>',
            'kunci' => 'A',
            'opsi' => [
                ['konten' => '<audio controls src="https://ujian.example.sch.id/storage/media_soal/o.mp3"></audio>'],
                ['konten' => 'b'],
            ],
        ])->assertCreated()->json('data.id');

        $soal = BankSoal::with('opsiSoal')->findOrFail($id);
        $this->assertStringContainsString('src="/storage/media_soal/s.mp3"', $soal->konten);
        $this->assertStringContainsString('src="/storage/media_soal/o.mp3"', $soal->opsiSoal->sortBy('urutan')->first()->konten);
    }
}
