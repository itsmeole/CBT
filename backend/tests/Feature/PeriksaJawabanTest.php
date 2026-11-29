<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\GuruMapel;
use App\Models\JadwalUjian;
use App\Models\JawabanSiswa;
use App\Models\Kelas;
use App\Models\Mapel;
use App\Models\Nilai;
use App\Models\OpsiSoal;
use App\Models\PaketSoal;
use App\Models\PaketSoalItem;
use App\Models\PesertaUjian;
use App\Models\Ruang;
use App\Models\SesiRuang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\PenilaianService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PeriksaJawabanTest extends TestCase
{
    use RefreshDatabase;

    public function test_true_false_scoring_accepts_every_spelling_of_the_same_answer(): void
    {
        $service = new PenilaianService;

        $this->assertSame('1.00', $service->hitungSkorSoal('benar_salah', ['1' => 'BENAR', '2' => 'SALAH'], ['1' => 'B', '2' => 'S'], '1.00'));
        $this->assertSame('0.50', $service->hitungSkorSoal('benar_salah', ['1' => 'BENAR', '2' => 'BENAR'], ['1' => 'B', '2' => 'S'], '1.00'));
        $this->assertSame('0.00', $service->hitungSkorSoal('benar_salah', ['1' => 'asal'], ['1' => 'B'], '1.00'));
        $this->assertSame('B', PenilaianService::normalisasiBenarSalah('Benar'));
        $this->assertSame('S', PenilaianService::normalisasiBenarSalah(false));
        $this->assertNull(PenilaianService::normalisasiBenarSalah('mungkin'));
    }

    public function test_bank_soal_accepts_benar_salah_keys_and_stores_them_as_b_and_s(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['guruUser'], 'sanctum')->postJson('/api/v1/bank-soal', [
            'mapel_id' => $f['mapel']->id,
            'tipe' => 'benar_salah',
            'konten' => '<p>Tentukan</p>',
            'kunci' => ['1' => 'Benar', '2' => 'Salah'],
            'opsi' => [['konten' => 'p1'], ['konten' => 'p2']],
        ])->assertCreated();

        $this->assertSame(['1' => 'B', '2' => 'S'], BankSoal::query()->latest('id')->first()->kunci);
    }

    public function test_teacher_sees_answers_with_keys_scores_and_flags_a_mismatching_saved_score(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['guruUser'], 'sanctum')
            ->getJson("/api/v1/periksa-jawaban?jadwal_id={$f['jadwal']->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama_siswa', $f['siswaUser']->name);

        $respons = $this->actingAs($f['guruUser'], 'sanctum')
            ->getJson("/api/v1/periksa-jawaban/{$f['peserta']->id}")
            ->assertOk();

        $respons->assertJsonPath('data.ringkasan.benar', 1)
            ->assertJsonPath('data.ringkasan.sebagian', 1)
            ->assertJsonPath('data.ringkasan.tidak_sinkron', 1);

        $butir = collect($respons->json('data.butir'))->keyBy('tipe');
        $this->assertSame('benar', $butir['pg']['status']);
        $this->assertTrue($butir['pg']['rincian'][1]['dipilih']);
        $this->assertTrue($butir['pg']['rincian'][1]['kunci']);
        $this->assertSame('sebagian', $butir['benar_salah']['status']);
        $this->assertSame('B', $butir['benar_salah']['rincian'][0]['jawaban']);
        $this->assertTrue($butir['benar_salah']['rincian'][0]['benar']);
        $this->assertFalse($butir['benar_salah']['rincian'][1]['benar']);
        $this->assertTrue($butir['benar_salah']['tidak_sinkron']);
        $this->assertSame('0.00', $butir['benar_salah']['skor_tersimpan']);
    }

    public function test_teacher_of_another_class_cannot_open_the_answers(): void
    {
        $f = $this->fixture();
        $lain = User::factory()->role('guru')->create();
        Guru::create(['user_id' => $lain->id]);

        $this->actingAs($lain, 'sanctum')->getJson("/api/v1/periksa-jawaban/{$f['peserta']->id}")->assertForbidden();
        $this->actingAs($lain, 'sanctum')->getJson("/api/v1/periksa-jawaban?jadwal_id={$f['jadwal']->id}")->assertForbidden();
        $this->actingAs($f['siswaUser'], 'sanctum')->getJson("/api/v1/periksa-jawaban/{$f['peserta']->id}")->assertForbidden();
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelas = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $mapel = Mapel::create(['kode' => 'INF', 'nama' => 'Informatika']);
        $guruUser = User::factory()->role('guru')->create();
        $guru = Guru::create(['user_id' => $guruUser->id]);
        GuruMapel::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'kelas_id' => $kelas->id, 'tahun_ajaran_id' => $ta->id]);
        $siswaUser = User::factory()->role('siswa')->create();
        $siswa = Siswa::create(['user_id' => $siswaUser->id, 'nis' => '20269001', 'kelas_id' => $kelas->id]);

        $pg = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg', 'konten' => 'Soal PG', 'kunci' => 'B']);
        foreach ([1, 2, 3] as $urutan) {
            OpsiSoal::create(['bank_soal_id' => $pg->id, 'konten' => "Opsi {$urutan}", 'urutan' => $urutan]);
        }
        $bs = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'benar_salah', 'konten' => 'Soal BS', 'kunci' => ['1' => 'B', '2' => 'S']]);
        foreach ([1, 2] as $urutan) {
            OpsiSoal::create(['bank_soal_id' => $bs->id, 'konten' => "Pernyataan {$urutan}", 'urutan' => $urutan]);
        }

        $paket = PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'nama' => 'Paket']);
        PaketSoalItem::create(['paket_soal_id' => $paket->id, 'bank_soal_id' => $pg->id, 'urutan' => 1]);
        PaketSoalItem::create(['paket_soal_id' => $paket->id, 'bank_soal_id' => $bs->id, 'urutan' => 2]);
        $jadwal = JadwalUjian::create([
            'mapel_id' => $mapel->id,
            'paket_soal_id' => $paket->id,
            'tahun_ajaran_id' => $ta->id,
            'nama' => 'PTS',
            'tanggal' => '2026-11-04',
            'durasi_menit' => 60,
            'bobot_snapshot' => ['pg' => '1.00', 'benar_salah' => '1.00'],
            'soal_snapshot' => [$pg->id, $bs->id],
        ]);
        $ruang = Ruang::create(['nama' => 'R1', 'kapasitas' => 30]);
        $sesi = SesiRuang::create(['jadwal_ujian_id' => $jadwal->id, 'ruang_id' => $ruang->id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '09:00']);
        $peserta = PesertaUjian::create(['siswa_id' => $siswa->id, 'sesi_ruang_id' => $sesi->id, 'status' => 'selesai', 'hadir' => true]);

        JawabanSiswa::create(['peserta_ujian_id' => $peserta->id, 'bank_soal_id' => $pg->id, 'jawaban' => 'B', 'client_seq' => 1, 'skor' => '1.00']);
        // Jawaban lama berformat BENAR/SALAH dengan skor tersimpan 0 (akibat kesalahan pembandingan terdahulu).
        JawabanSiswa::create(['peserta_ujian_id' => $peserta->id, 'bank_soal_id' => $bs->id, 'jawaban' => ['1' => 'BENAR', '2' => 'BENAR'], 'client_seq' => 1, 'skor' => '0.00']);
        Nilai::create(['peserta_ujian_id' => $peserta->id, 'skor_per_tipe' => [], 'total' => '1.00', 'maksimal' => '2.00', 'nilai_akhir' => '50.00', 'status' => 'final']);

        return compact('guruUser', 'siswaUser', 'mapel', 'jadwal', 'peserta');
    }
}
