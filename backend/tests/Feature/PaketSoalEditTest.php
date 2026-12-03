<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\JadwalUjian;
use App\Models\Mapel;
use App\Models\PaketSoal;
use App\Models\TahunAjaran;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaketSoalEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_dapat_mengubah_nama_dan_butir_paket_yang_belum_dipakai(): void
    {
        $operator = User::factory()->role('operator')->create();
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $soal = collect(range(1, 3))->map(fn () => BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg', 'konten' => 'x', 'kunci' => 'A']));
        $paket = PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'nama' => 'Lama']);

        $this->actingAs($operator, 'sanctum')->putJson("/api/v1/paket-soal/{$paket->id}", [
            'nama' => 'Baru', 'deskripsi' => 'catatan', 'soal_ids' => [$soal[2]->id, $soal[0]->id],
        ])->assertOk()->assertJsonPath('data.nama', 'Baru');

        $paket->refresh();
        $this->assertSame('Baru', $paket->nama);
        $this->assertSame([$soal[2]->id, $soal[0]->id], $paket->items()->orderBy('urutan')->pluck('bank_soal_id')->all());
        $this->assertSame(1, $this->actingAs($operator, 'sanctum')->getJson('/api/v1/paket-soal')->json('data.0.items.0.urutan'));
    }

    public function test_paket_yang_sudah_dipakai_jadwal_atau_berisi_soal_mapel_lain_ditolak(): void
    {
        $operator = User::factory()->role('operator')->create();
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $lain = Mapel::create(['kode' => 'IPA', 'nama' => 'IPA']);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $soal = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg', 'konten' => 'x', 'kunci' => 'A']);
        $soalLain = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $lain->id, 'tipe' => 'pg', 'konten' => 'y', 'kunci' => 'A']);
        $paket = PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'nama' => 'P']);

        $this->actingAs($operator, 'sanctum')->putJson("/api/v1/paket-soal/{$paket->id}", ['nama' => 'P', 'soal_ids' => [$soalLain->id]])->assertStatus(422);

        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        JadwalUjian::create([
            'mapel_id' => $mapel->id, 'tahun_ajaran_id' => $ta->id, 'paket_soal_id' => $paket->id, 'nama' => 'U',
            'tanggal' => '2026-11-10', 'durasi_menit' => 60, 'bobot_snapshot' => [],
        ]);

        $this->actingAs($operator, 'sanctum')->putJson("/api/v1/paket-soal/{$paket->id}", ['nama' => 'Ubah', 'soal_ids' => [$soal->id]])
            ->assertStatus(422)->assertJsonPath('error.code', 'IN_USE');
        $this->assertSame(1, $this->actingAs($operator, 'sanctum')->getJson('/api/v1/paket-soal')->json('data.0.jadwal_ujian_count'));
    }
}
