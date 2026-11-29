<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\JadwalUjian;
use App\Models\Kelas;
use App\Models\Mapel;
use App\Models\PaketSoal;
use App\Models\PaketSoalItem;
use App\Models\PesertaUjian;
use App\Models\Ruang;
use App\Models\SesiRuang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NilaiTidakMengerjakanTest extends TestCase
{
    use RefreshDatabase;

    public function test_students_who_never_started_get_zero_once_their_session_has_ended(): void
    {
        $sesi = $this->sesi('2026-11-04', '08:00', '09:00');

        $belumLogin = $this->peserta($sesi, '001', 'belum_login');
        $menunggu = $this->peserta($sesi, '002', 'menunggu');
        $mengerjakan = $this->peserta($sesi, '003', 'mengerjakan');

        $this->travelTo(Carbon::parse('2026-11-04 09:30:00', 'Asia/Jakarta'));
        $respons = $this->actingAs(User::factory()->role('operator')->create(), 'sanctum')
            ->getJson('/api/v1/nilai?jadwal_id='.$sesi->jadwal_ujian_id)->assertOk();

        $baris = collect($respons->json('data'))->keyBy('peserta_id');
        foreach ([$belumLogin, $menunggu] as $peserta) {
            $this->assertTrue($baris[$peserta->id]['tidak_mengerjakan']);
            $this->assertSame('0.00', $baris[$peserta->id]['nilai_akhir']);
            $this->assertSame('0.00', $baris[$peserta->id]['total']);
            $this->assertSame('5.00', $baris[$peserta->id]['maksimal']);
            $this->assertSame('final', $baris[$peserta->id]['nilai_status']);
        }
        // Yang sedang mengerjakan bukan "tidak mengerjakan": nilainya menunggu proses pengiriman/penilaian.
        $this->assertFalse($baris[$mengerjakan->id]['tidak_mengerjakan']);
        $this->assertNull($baris[$mengerjakan->id]['nilai_akhir']);
        $this->assertDatabaseCount('nilai', 0);
    }

    public function test_students_are_not_zeroed_while_their_session_is_still_open(): void
    {
        $sesi = $this->sesi('2026-11-04', '08:00', '09:00');
        $peserta = $this->peserta($sesi, '001', 'menunggu');

        $this->travelTo(Carbon::parse('2026-11-04 08:30:00', 'Asia/Jakarta'));
        $respons = $this->actingAs(User::factory()->role('operator')->create(), 'sanctum')
            ->getJson('/api/v1/nilai?jadwal_id='.$sesi->jadwal_ujian_id)->assertOk();

        $this->assertFalse($respons->json('data.0.tidak_mengerjakan'));
        $this->assertNull($respons->json('data.0.nilai_akhir'));
    }

    private function peserta(SesiRuang $sesi, string $nis, string $status): PesertaUjian
    {
        $kelas = Kelas::firstOrFail();
        $siswa = Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => $nis, 'kelas_id' => $kelas->id]);

        return PesertaUjian::create(['siswa_id' => $siswa->id, 'sesi_ruang_id' => $sesi->id, 'status' => $status, 'hadir' => false]);
    }

    private function sesi(string $tanggal, string $mulai, string $akhir): SesiRuang
    {
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $mapel = Mapel::create(['kode' => 'IPA', 'nama' => 'IPA']);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $soal = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'essay', 'konten' => 'Jelaskan.', 'kunci' => 'k', 'rubrik' => 'r']);
        $paket = PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'nama' => 'Paket']);
        PaketSoalItem::create(['paket_soal_id' => $paket->id, 'bank_soal_id' => $soal->id, 'urutan' => 1]);
        $jadwal = JadwalUjian::create([
            'mapel_id' => $mapel->id, 'paket_soal_id' => $paket->id, 'tahun_ajaran_id' => $ta->id, 'nama' => 'Ujian IPA',
            'tanggal' => $tanggal, 'durasi_menit' => 60, 'bobot_snapshot' => ['essay' => '5.00'], 'soal_snapshot' => [$soal->id],
        ]);

        return SesiRuang::create([
            'jadwal_ujian_id' => $jadwal->id, 'ruang_id' => Ruang::create(['nama' => 'R1', 'kapasitas' => 30])->id,
            'sesi_ke' => 1, 'jam_mulai' => $mulai, 'jam_akhir' => $akhir,
        ]);
    }
}
