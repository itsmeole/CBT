<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\JadwalUjian;
use App\Models\Kelas;
use App\Models\LockEvent;
use App\Models\Mapel;
use App\Models\OpsiSoal;
use App\Models\PaketSoal;
use App\Models\PengawasSesi;
use App\Models\PesertaUjian;
use App\Models\Ruang;
use App\Models\SesiRuang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\TokenUjian;
use App\Models\User;
use App\Services\AuditLogService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PesertaTerlambatDanPengawasTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_student_joining_after_the_session_has_started_goes_straight_to_the_exam(): void
    {
        $d = $this->fixture();
        $this->mulaiRuang1($d);
        $telat = $d['telat'];
        $this->buatToken($d);

        $this->actingAs($telat->siswa->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => 'ABC123'])
            ->assertOk()
            ->assertJsonPath('data.status', 'mengerjakan');

        $telat->refresh();
        $this->assertSame('mengerjakan', $telat->status);
        $this->assertTrue($telat->hadir);
        $this->assertNotEmpty($telat->urutan_soal);
        $this->assertTrue($telat->waktu_selesai->isFuture());
        $this->actingAs($telat->siswa->user, 'sanctum')->getJson('/api/v1/ujian/soal')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_late_student_in_a_room_nobody_started_is_still_started_after_mulai_serentak(): void
    {
        $d = $this->fixture();
        $this->buatToken($d);
        // Mulai Serentak sudah ditekan operator, tetapi tidak ada siswa siap di ruang ini saat itu.
        app(AuditLogService::class)->record(null, 'ujian.mulai_serentak', 'jadwal_ujian', $d['sesi1']->jadwal_ujian_id);

        $this->actingAs($d['telat']->siswa->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => 'ABC123'])
            ->assertOk()
            ->assertJsonPath('data.status', 'mengerjakan');
    }

    public function test_a_student_joining_before_anyone_has_started_still_waits_for_the_operator(): void
    {
        $d = $this->fixture();
        $this->buatToken($d);

        $this->actingAs($d['telat']->siswa->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => 'ABC123'])
            ->assertOk()
            ->assertJsonPath('data.status', 'menunggu');
    }

    public function test_a_waiting_student_who_missed_the_start_is_started_when_the_state_is_polled(): void
    {
        $d = $this->fixture();
        $menunggu = $d['telat'];
        $menunggu->update(['status' => 'menunggu', 'hadir' => false]);
        $this->mulaiRuang1($d);

        $this->actingAs($menunggu->siswa->user, 'sanctum')->getJson('/api/v1/ujian/state')
            ->assertOk()
            ->assertJsonPath('data.status', 'mengerjakan');
    }

    public function test_opening_monitoring_after_the_session_ended_finalizes_stale_statuses(): void
    {
        $d = $this->fixture();
        $d['ruang2']->update(['status' => 'terkunci', 'waktu_mulai' => now(), 'waktu_selesai' => now()->addHour()]);
        $d['telat']->update(['status' => 'menunggu']);
        Carbon::setTestNow(Carbon::parse('2026-11-04 13:00', 'Asia/Jakarta'));

        $baris = $this->actingAs($d['pengawasRuang1'], 'sanctum')
            ->getJson('/api/v1/pengawasan/jadwal/'.$d['sesi1']->jadwal_ujian_id.'/monitoring')
            ->assertOk()
            ->json('data.peserta');

        $this->assertSame(['selesai'], array_values(array_unique(array_column($baris, 'status'))));
        $this->assertSame('selesai', $d['ruang2']->fresh()->status);
        $this->assertSame('menunggu', $d['telat']->fresh()->status, 'Hanya tampilan; data peserta yang tidak mulai tidak diubah.');
    }

    public function test_a_student_polling_the_state_closes_expired_exams_without_cron_and_scores_them(): void
    {
        $d = $this->fixture();
        $lama = $d['ruang2'];
        $lama->update(['waktu_mulai' => now(), 'waktu_selesai' => now()->addMinutes(30)]);
        Carbon::setTestNow(Carbon::parse('2026-11-04 10:00', 'Asia/Jakarta'));

        $this->actingAs($d['telat']->siswa->user, 'sanctum')->getJson('/api/v1/ujian/state')->assertOk();

        $this->assertSame('selesai', $lama->fresh()->status);
        $this->assertNotNull($lama->fresh()->nilai, 'Nilai dihitung langsung tanpa worker antrean.');
    }

    public function test_a_supervising_teacher_sees_the_schedule_of_the_day_read_only_even_without_teaching_the_subject(): void
    {
        $d = $this->fixture();
        $jadwalId = $d['sesi1']->jadwal_ujian_id;

        $ids = $this->actingAs($d['pengawasRuang1'], 'sanctum')->getJson('/api/v1/jadwal')->assertOk()->json('data.*.id');
        $this->assertContains($jadwalId, $ids);

        $asing = User::factory()->role('guru')->create();
        Guru::create(['user_id' => $asing->id]);
        $this->actingAs($asing, 'sanctum')->getJson('/api/v1/jadwal')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($d['pengawasRuang1'], 'sanctum')->deleteJson("/api/v1/jadwal/{$jadwalId}")->assertForbidden();
    }

    public function test_stale_waiting_or_expired_participations_in_old_sessions_do_not_block_joining_a_new_exam(): void
    {
        $d = $this->fixture();
        $telat = $d['telat'];
        $this->buatToken($d);

        // Pendaftaran lama di jadwal hari lalu: satu masih "menunggu", satu "mengerjakan" dengan waktu habis.
        $jadwalLama = $d['sesi1']->jadwalUjian->replicate();
        $jadwalLama->tanggal = '2026-11-01';
        $jadwalLama->save();
        $sesiLama = SesiRuang::create(['jadwal_ujian_id' => $jadwalLama->id, 'ruang_id' => $d['sesi1']->ruang_id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '12:00']);
        $sesiLama2 = SesiRuang::create(['jadwal_ujian_id' => $jadwalLama->id, 'ruang_id' => $d['sesi2']->ruang_id, 'sesi_ke' => 2, 'jam_mulai' => '08:00', 'jam_akhir' => '12:00']);
        PesertaUjian::create(['siswa_id' => $telat->siswa_id, 'sesi_ruang_id' => $sesiLama->id, 'status' => 'menunggu', 'hadir' => false]);
        PesertaUjian::create(['siswa_id' => $telat->siswa_id, 'sesi_ruang_id' => $sesiLama2->id, 'status' => 'mengerjakan', 'hadir' => true, 'waktu_mulai' => now()->subDays(3), 'waktu_selesai' => now()->subDays(3)->addHour()]);

        $this->actingAs($telat->siswa->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => 'ABC123'])->assertOk();
    }

    public function test_an_unfinished_exam_in_a_session_that_is_still_open_still_blocks_joining(): void
    {
        $d = $this->fixture();
        $telat = $d['telat'];
        $this->buatToken($d);
        PesertaUjian::create(['siswa_id' => $telat->siswa_id, 'sesi_ruang_id' => $d['sesi2']->id, 'status' => 'menunggu', 'hadir' => false]);

        $this->actingAs($telat->siswa->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => 'ABC123'])
            ->assertStatus(409)->assertJsonPath('error.code', 'ACCOUNT_IN_USE');
    }

    public function test_a_supervisor_can_unlock_and_reset_login_in_other_rooms_on_the_same_day_but_not_manage_attendance(): void
    {
        $d = $this->fixture();
        $terkunci = $d['ruang2'];
        $terkunci->update(['status' => 'terkunci']);
        LockEvent::create(['peserta_ujian_id' => $terkunci->id, 'pemicu' => 'blur', 'waktu_kunci' => now(), 'user_agent' => 'x']);
        $terkunci->siswa->user->createToken('perangkat');

        $pengawas = $d['pengawasRuang1'];
        $this->actingAs($pengawas, 'sanctum')->getJson('/api/v1/sesi-ruang/'.$d['sesi2']->id.'/monitoring')->assertOk();
        $this->actingAs($pengawas, 'sanctum')->postJson('/api/v1/peserta/'.$terkunci->id.'/unlock', ['alasan' => 'Salah sentuh layar'])->assertOk();
        $this->assertSame('mengerjakan', $terkunci->fresh()->status);

        $this->actingAs($pengawas, 'sanctum')->postJson('/api/v1/auth/reset-login/'.$terkunci->siswa->user_id)->assertOk();
        $this->assertSame(0, $terkunci->siswa->user->tokens()->count());

        $this->actingAs($pengawas, 'sanctum')->postJson('/api/v1/sesi-ruang/'.$d['sesi2']->id.'/kehadiran', [
            'kehadiran' => [['peserta_id' => $terkunci->id, 'hadir' => false]],
        ])->assertForbidden();
    }

    public function test_a_supervisor_from_another_day_or_an_unrelated_teacher_gets_no_access(): void
    {
        $d = $this->fixture();
        $terkunci = $d['ruang2'];
        $terkunci->update(['status' => 'terkunci']);
        LockEvent::create(['peserta_ujian_id' => $terkunci->id, 'pemicu' => 'blur', 'waktu_kunci' => now(), 'user_agent' => 'x']);

        // Ujian di hari lain: ruang di jadwal itu tidak boleh disentuh pengawas hari ini.
        $jadwalLain = $d['sesi1']->jadwalUjian->replicate();
        $jadwalLain->tanggal = '2026-11-10';
        $jadwalLain->save();
        $sesiLain = SesiRuang::create(['jadwal_ujian_id' => $jadwalLain->id, 'ruang_id' => $d['sesi1']->ruang_id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '12:00']);
        $siswaLain = Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => '99', 'kelas_id' => $d['kelasB']->id]);
        PesertaUjian::create(['siswa_id' => $siswaLain->id, 'sesi_ruang_id' => $sesiLain->id, 'status' => 'mengerjakan', 'hadir' => true]);

        $this->actingAs($d['pengawasRuang1'], 'sanctum')->getJson('/api/v1/sesi-ruang/'.$sesiLain->id.'/monitoring')->assertForbidden();
        $this->actingAs($d['pengawasRuang1'], 'sanctum')->postJson('/api/v1/auth/reset-login/'.$siswaLain->user_id)->assertForbidden();

        $asing = User::factory()->role('guru')->create();
        Guru::create(['user_id' => $asing->id]);
        $this->actingAs($asing, 'sanctum')->postJson('/api/v1/peserta/'.$terkunci->id.'/unlock', ['alasan' => 'Salah sentuh layar'])->assertForbidden();
        $this->actingAs($asing, 'sanctum')->getJson('/api/v1/pengawasan/sesi')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_session_list_covers_every_room_of_the_day_and_marks_the_teachers_own_room(): void
    {
        $d = $this->fixture();

        $respons = $this->actingAs($d['pengawasRuang1'], 'sanctum')->getJson('/api/v1/pengawasan/sesi')->assertOk()->assertJsonCount(2, 'data');

        $ditugaskan = collect($respons->json('data'))->pluck('ditugaskan', 'id');
        $this->assertTrue($ditugaskan[$d['sesi1']->id]);
        $this->assertFalse($ditugaskan[$d['sesi2']->id]);
    }

    public function test_schedule_monitoring_shows_all_rooms_and_filters_by_room_and_class(): void
    {
        $d = $this->fixture();
        $jadwalId = $d['sesi1']->jadwal_ujian_id;
        $pengawas = $d['pengawasRuang1'];

        $semua = $this->actingAs($pengawas, 'sanctum')->getJson("/api/v1/pengawasan/jadwal/{$jadwalId}/monitoring")->assertOk();
        $this->assertCount(3, $semua->json('data.peserta'));
        $this->assertCount(2, $semua->json('data.ruang'));

        $perKelas = $this->actingAs($pengawas, 'sanctum')->getJson("/api/v1/pengawasan/jadwal/{$jadwalId}/monitoring?kelas_id={$d['kelasB']->id}")->assertOk();
        $this->assertSame([$d['ruang2']->id], array_column($perKelas->json('data.peserta'), 'id'));
        $this->assertSame('R2', $perKelas->json('data.peserta.0.ruang'));
        $this->assertSame(1, $perKelas->json('data.peserta.0.sesi_ke'));

        $perRuang = $this->actingAs($pengawas, 'sanctum')->getJson("/api/v1/pengawasan/jadwal/{$jadwalId}/monitoring?ruang_id={$d['sesi1']->ruang_id}")->assertOk();
        $this->assertCount(2, $perRuang->json('data.peserta'));

        $this->actingAs(User::factory()->role('siswa')->create(), 'sanctum')->getJson("/api/v1/pengawasan/jadwal/{$jadwalId}/monitoring")->assertForbidden();
    }

    /** @param array<string, mixed> $d */
    private function buatToken(array $d): void
    {
        TokenUjian::create(['sesi_ruang_id' => $d['sesi1']->id, 'kode' => 'ABC123', 'aktif' => true, 'dibuat_oleh' => User::factory()->role('operator')->create()->id]);
    }

    /** @param array<string, mixed> $d */
    private function mulaiRuang1(array $d): void
    {
        $this->actingAs(User::factory()->role('operator')->create(), 'sanctum')
            ->postJson('/api/v1/sesi-ruang/'.$d['sesi1']->id.'/mulai')->assertOk();
    }

    /**
     * Ruang 1 (kelas 7A): satu siswa siap dan satu yang terlambat. Ruang 2 (kelas 7B): satu siswa sedang mengerjakan.
     * Seorang guru mengawasi ruang 1 saja.
     *
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-11-04 08:30', 'Asia/Jakarta'));
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelasA = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $kelasB = Kelas::create(['nama' => '7B', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $pengawasUser = User::factory()->role('guru')->create();
        $guru = Guru::create(['user_id' => $pengawasUser->id]);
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
        PengawasSesi::create(['sesi_ruang_id' => $sesi1->id, 'guru_id' => $guru->id]);

        $buat = function (int $nis, SesiRuang $sesi, Kelas $kelas, string $status, bool $hadir): PesertaUjian {
            $siswa = Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => (string) $nis, 'kelas_id' => $kelas->id]);

            return PesertaUjian::create(['siswa_id' => $siswa->id, 'sesi_ruang_id' => $sesi->id, 'status' => $status, 'hadir' => $hadir]);
        };

        $buat(1, $sesi1, $kelasA, 'menunggu', true);

        return [
            'sesi1' => $sesi1,
            'sesi2' => $sesi2,
            'kelasB' => $kelasB,
            'telat' => $buat(2, $sesi1, $kelasA, 'belum_login', false),
            'ruang2' => $buat(3, $sesi2, $kelasB, 'mengerjakan', true),
            'pengawasRuang1' => $pengawasUser,
        ];
    }
}
