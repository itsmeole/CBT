<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\JadwalUjian;
use App\Models\Kelas;
use App\Models\Mapel;
use App\Models\OpsiSoal;
use App\Models\PaketSoal;
use App\Models\PesertaUjian;
use App\Models\Ruang;
use App\Models\SesiRuang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MulaiSerentakTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_operator_starts_every_room_of_a_schedule_at_once_with_one_shared_start_time(): void
    {
        [$jadwal, $peserta] = $this->fixture();

        Sanctum::actingAs(User::factory()->role('operator')->create());
        $this->postJson("/api/v1/jadwal/{$jadwal->id}/mulai-serentak")
            ->assertOk()
            ->assertJsonPath('message', 'Ujian dimulai serentak untuk 2 peserta di 2 ruang.')
            ->assertJsonCount(2, 'data');

        $siapA = $peserta['siapA']->fresh();
        $siapB = $peserta['siapB']->fresh();
        $this->assertSame('mengerjakan', $siapA->status);
        $this->assertSame('mengerjakan', $siapB->status);
        $this->assertTrue($siapA->waktu_mulai->equalTo($siapB->waktu_mulai));
        // Yang belum diverifikasi hadir atau belum masuk ruang tunggu tidak ikut dimulai.
        $this->assertSame('menunggu', $peserta['belumHadir']->fresh()->status);
        $this->assertSame('belum_login', $peserta['belumMasuk']->fresh()->status);
    }

    public function test_readiness_summary_counts_each_room_and_nothing_starts_without_ready_students(): void
    {
        [$jadwal, $peserta] = $this->fixture();
        $operator = User::factory()->role('operator')->create();

        $this->actingAs($operator, 'sanctum')->getJson("/api/v1/jadwal/{$jadwal->id}/kesiapan-serentak")
            ->assertOk()
            ->assertJsonPath('data.total_siap', 2)
            ->assertJsonPath('data.ruang.0.siap', 1)
            ->assertJsonPath('data.ruang.0.perlu_verifikasi', 1)
            ->assertJsonPath('data.ruang.1.belum_masuk', 1);

        PesertaUjian::query()->whereIn('id', [$peserta['siapA']->id, $peserta['siapB']->id])->update(['hadir' => false]);
        $this->actingAs($operator, 'sanctum')->postJson("/api/v1/jadwal/{$jadwal->id}/mulai-serentak")
            ->assertStatus(422)->assertJsonPath('error.code', 'NO_PARTICIPANT_READY');
        $this->assertSame(0, PesertaUjian::where('status', 'mengerjakan')->count());
    }

    public function test_guru_cannot_start_all_rooms(): void
    {
        [$jadwal] = $this->fixture();

        Sanctum::actingAs(User::factory()->role('guru')->create());
        $this->postJson("/api/v1/jadwal/{$jadwal->id}/mulai-serentak")->assertForbidden();
        $this->getJson("/api/v1/jadwal/{$jadwal->id}/kesiapan-serentak")->assertForbidden();
    }

    public function test_operator_resets_the_login_of_every_unfinished_student_in_all_rooms_at_once(): void
    {
        [$jadwal, $peserta] = $this->fixture();
        $peserta['belumMasuk']->update(['status' => 'selesai']);
        $userId = fn (string $kunci): int => $peserta[$kunci]->siswa->user_id;
        foreach (['siapA', 'belumHadir', 'siapB', 'belumMasuk'] as $kunci) {
            User::find($userId($kunci))->createToken('perangkat');
        }

        $this->actingAs(User::factory()->role('operator')->create(), 'sanctum')
            ->postJson("/api/v1/jadwal/{$jadwal->id}/reset-login-serentak")
            ->assertOk()
            ->assertJsonPath('data.jumlah', 3);

        foreach (['siapA', 'belumHadir', 'siapB'] as $kunci) {
            $this->assertSame(0, User::find($userId($kunci))->tokens()->count(), 'Sesi login siswa yang belum selesai diputus.');
        }
        $this->assertSame(1, User::find($userId('belumMasuk'))->tokens()->count(), 'Siswa yang sudah selesai tidak disentuh.');
        $this->assertSame('menunggu', $peserta['siapA']->fresh()->status, 'Status ujian tidak berubah.');
    }

    public function test_reset_login_for_all_rooms_is_operator_only_and_rejects_a_schedule_without_participants(): void
    {
        [$jadwal] = $this->fixture();

        $this->actingAs(User::factory()->role('guru')->create(), 'sanctum')
            ->postJson("/api/v1/jadwal/{$jadwal->id}/reset-login-serentak")->assertForbidden();

        PesertaUjian::query()->update(['status' => 'selesai']);
        $this->actingAs(User::factory()->role('operator')->create(), 'sanctum')
            ->postJson("/api/v1/jadwal/{$jadwal->id}/reset-login-serentak")
            ->assertStatus(422)->assertJsonPath('error.code', 'NO_PARTICIPANT');
    }

    /**
     * Dua ruang: ruang 1 berisi satu siswa siap dan satu belum diverifikasi hadir; ruang 2 satu siap dan satu belum masuk.
     *
     * @return array{0: JadwalUjian, 1: array<string, PesertaUjian>}
     */
    private function fixture(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-11-04 08:00', 'Asia/Jakarta'));
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelas = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $soal = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg', 'konten' => 'Soal', 'kunci' => 'A', 'rubrik' => null]);
        OpsiSoal::create(['bank_soal_id' => $soal->id, 'konten' => 'satu', 'urutan' => 1]);
        OpsiSoal::create(['bank_soal_id' => $soal->id, 'konten' => 'dua', 'urutan' => 2]);
        $paket = PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'nama' => 'Paket']);
        $jadwal = JadwalUjian::create([
            'mapel_id' => $mapel->id, 'paket_soal_id' => $paket->id, 'tahun_ajaran_id' => $ta->id, 'nama' => 'Ujian',
            'tanggal' => '2026-11-04', 'durasi_menit' => 60, 'bobot_snapshot' => ['pg' => '1.00'], 'soal_snapshot' => [$soal->id],
        ]);
        $sesi1 = SesiRuang::create(['jadwal_ujian_id' => $jadwal->id, 'ruang_id' => Ruang::create(['nama' => 'R1', 'kapasitas' => 30])->id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '12:00']);
        $sesi2 = SesiRuang::create(['jadwal_ujian_id' => $jadwal->id, 'ruang_id' => Ruang::create(['nama' => 'R2', 'kapasitas' => 30])->id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '12:00']);

        $buat = function (int $nis, SesiRuang $sesi, string $status, bool $hadir) use ($kelas): PesertaUjian {
            $siswa = Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => (string) $nis, 'kelas_id' => $kelas->id]);

            return PesertaUjian::create(['siswa_id' => $siswa->id, 'sesi_ruang_id' => $sesi->id, 'status' => $status, 'hadir' => $hadir]);
        };

        return [$jadwal, [
            'siapA' => $buat(1, $sesi1, 'menunggu', true),
            'belumHadir' => $buat(2, $sesi1, 'menunggu', false),
            'siapB' => $buat(3, $sesi2, 'menunggu', true),
            'belumMasuk' => $buat(4, $sesi2, 'belum_login', false),
        ]];
    }
}
