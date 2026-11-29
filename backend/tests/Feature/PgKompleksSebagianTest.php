<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\BobotTipe;
use App\Models\Guru;
use App\Models\JadwalUjian;
use App\Models\JawabanSiswa;
use App\Models\Kelas;
use App\Models\Mapel;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PgKompleksSebagianTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: array<int, string>, 1: string}>
     */
    public static function contohSkor(): array
    {
        // Kunci A,C,D dari 5 opsi (pengecoh B,E), bobot 1.
        return [
            'A,C,D' => [['A', 'C', 'D'], '1.00'],
            'A,C' => [['A', 'C'], '0.67'],
            'A' => [['A'], '0.33'],
            'A,C,D,B' => [['A', 'C', 'D', 'B'], '0.50'],
            'A,C,B' => [['A', 'C', 'B'], '0.17'],
            'A,B' => [['A', 'B'], '0.00'],
            'A,B,E' => [['A', 'B', 'E'], '0.00'],
            'semua opsi' => [['A', 'B', 'C', 'D', 'E'], '0.00'],
            'kosong' => [[], '0.00'],
            'huruf kecil dan spasi' => [[' a ', 'c', 'D'], '1.00'],
        ];
    }

    /**
     * @param  array<int, string>  $jawaban
     */
    #[DataProvider('contohSkor')]
    public function test_contoh_skor_dengan_jumlah_opsi_diketahui(array $jawaban, string $diharapkan): void
    {
        $this->assertSame($diharapkan, (new PenilaianService)->hitungSkorSoal('pg_kompleks', $jawaban, ['A', 'C', 'D'], '1.00', 5));
    }

    public function test_jumlah_opsi_diperkirakan_dari_huruf_tertinggi_bila_tidak_diberikan(): void
    {
        $service = new PenilaianService;

        // Huruf tertinggi D -> 4 opsi (pengecoh 1) kecuali ada jawaban E -> 5 opsi.
        $this->assertSame('0.17', $service->hitungSkorSoal('pg_kompleks', ['A', 'C', 'E'], ['A', 'C', 'D'], '1.00'));
        $this->assertSame('0.00', $service->hitungSkorSoal('pg_kompleks', ['A', 'E'], ['A', 'C', 'D'], '1.00'));
        $this->assertSame('1.00', $service->hitungSkorSoal('pg_kompleks', ['A', 'C', 'D'], ['A', 'C', 'D'], '1.00'));
        $this->assertSame('0.33', $service->hitungSkorSoal('pg_kompleks', ['A'], ['A', 'C', 'D'], '1.00'));
    }

    public function test_kunci_semua_opsi_tanpa_pengecoh_tetap_dihitung(): void
    {
        $service = new PenilaianService;

        $this->assertSame('1.00', $service->hitungSkorSoal('pg_kompleks', ['A', 'B', 'C'], ['A', 'B', 'C'], '1.00', 3));
        $this->assertSame('0.33', $service->hitungSkorSoal('pg_kompleks', ['A'], ['A', 'B', 'C'], '1.00', 3));
        $this->assertSame('0.67', $service->hitungSkorSoal('pg_kompleks', ['A', 'B'], ['A', 'B', 'C'], '1.00', 3));
    }

    public function test_bobot_dikalikan_dan_nilai_tidak_pernah_minus(): void
    {
        $service = new PenilaianService;

        $this->assertSame('1.33', $service->hitungSkorSoal('pg_kompleks', ['A'], ['A', 'C', 'D'], '4.00', 5));
        $this->assertSame('0.00', $service->hitungSkorSoal('pg_kompleks', ['B', 'E'], ['A', 'C', 'D'], '4.00', 5));
    }

    public function test_nilai_peserta_memakai_jumlah_opsi_soal(): void
    {
        BobotTipe::create(['tipe' => 'pg_kompleks', 'bobot' => '10.00']);
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelas = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $paket = PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'nama' => 'P']);
        $soal = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg_kompleks', 'konten' => 'x', 'kunci' => ['A', 'C', 'D']]);
        foreach (range(1, 5) as $urutan) {
            OpsiSoal::create(['bank_soal_id' => $soal->id, 'konten' => 'o'.$urutan, 'urutan' => $urutan]);
        }
        PaketSoalItem::create(['paket_soal_id' => $paket->id, 'bank_soal_id' => $soal->id, 'urutan' => 1]);

        $operator = User::factory()->role('operator')->create();
        $id = $this->actingAs($operator, 'sanctum')->postJson('/api/v1/jadwal', [
            'mapel_id' => $mapel->id, 'paket_soal_id' => $paket->id, 'nama' => 'Ujian', 'tanggal' => '2026-11-10', 'durasi_menit' => 60,
        ])->assertCreated()->json('data.id');
        $jadwal = JadwalUjian::findOrFail($id);
        $sesi = SesiRuang::create(['jadwal_ujian_id' => $jadwal->id, 'ruang_id' => Ruang::create(['nama' => 'R', 'kapasitas' => 5])->id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '09:00']);
        $siswa = Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => '1', 'kelas_id' => $kelas->id]);
        $peserta = PesertaUjian::create(['siswa_id' => $siswa->id, 'sesi_ruang_id' => $sesi->id, 'status' => 'selesai', 'hadir' => true]);
        $jawaban = JawabanSiswa::create(['peserta_ujian_id' => $peserta->id, 'bank_soal_id' => $soal->id, 'jawaban' => ['A', 'C', 'B'], 'client_seq' => 1]);

        $nilai = app(PenilaianService::class)->nilaiPeserta($peserta->fresh());

        // A,C,B dari 5 opsi (kunci A,C,D) = 0,17 dari bobot 10.
        $this->assertSame('1.67', $nilai->total);
        $this->assertSame('10.00', $nilai->maksimal);
        $this->assertSame('1.67', $jawaban->fresh()->skor);
    }
}
