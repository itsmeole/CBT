<?php

namespace Tests\Feature;

use App\Models\BankSoal;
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
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Nilai harus terhitung walau server tidak menjalankan worker antrean.
 */
class PenilaianLangsungTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        $this->travelTo(Carbon::parse('2026-11-04 08:10:00', 'Asia/Jakarta'));
    }

    public function test_submitting_calculates_the_score_without_a_queue_worker(): void
    {
        $f = $this->fixture('mengerjakan');

        $this->actingAs($f['siswaUser'], 'sanctum')->postJson('/api/v1/ujian/submit')->assertOk();

        $this->assertDatabaseHas('nilai', ['peserta_ujian_id' => $f['peserta']->id, 'nilai_akhir' => 50.00, 'status' => 'final']);
    }

    public function test_time_up_closed_by_the_scheduler_is_scored_without_a_queue_worker(): void
    {
        $f = $this->fixture('mengerjakan');
        $this->travelTo(Carbon::parse('2026-11-04 09:01:00', 'Asia/Jakarta'));

        $this->artisan('app:submit-peserta-kedaluwarsa')->assertExitCode(0);

        $this->assertDatabaseHas('nilai', ['peserta_ujian_id' => $f['peserta']->id, 'nilai_akhir' => 50.00]);
    }

    public function test_score_recap_and_answer_review_recover_finished_participants_left_unscored(): void
    {
        $operator = User::factory()->role('operator')->create();

        foreach (['/api/v1/nilai', '/api/v1/periksa-jawaban'] as $indeks => $url) {
            $f = $this->fixture('selesai', (string) $indeks);

            $this->actingAs($operator, 'sanctum')->getJson("{$url}?jadwal_id={$f['jadwal']->id}")
                ->assertOk()
                ->assertJsonPath('data.0.nilai_akhir', '50.00');
            $this->assertSame(1, DB::table('nilai')->where('peserta_ujian_id', $f['peserta']->id)->count());
        }
    }

    public function test_answer_detail_recovers_an_unscored_finished_participant(): void
    {
        $f = $this->fixture('selesai');

        $this->actingAs(User::factory()->role('operator')->create(), 'sanctum')
            ->getJson("/api/v1/periksa-jawaban/{$f['peserta']->id}")
            ->assertOk()
            ->assertJsonPath('data.peserta.nilai_akhir', '50.00')
            ->assertJsonPath('data.ringkasan.tidak_sinkron', 0);
    }

    public function test_answers_from_a_device_with_a_slower_clock_are_not_silently_dropped(): void
    {
        $f = $this->fixture('mengerjakan');
        $f['peserta']->update(['last_client_seq' => 5000]);

        $this->actingAs($f['siswaUser'], 'sanctum')->getJson('/api/v1/ujian/state')
            ->assertOk()
            ->assertJsonPath('data.last_client_seq', 5000);
        $this->actingAs($f['siswaUser'], 'sanctum')
            ->putJson('/api/v1/ujian/jawaban', ['items' => [['soal_id' => $f['soalKosong']->id, 'jawaban' => 'A', 'client_seq' => 10]]])
            ->assertOk();

        $this->assertDatabaseHas('jawaban_siswa', ['peserta_ujian_id' => $f['peserta']->id, 'bank_soal_id' => $f['soalKosong']->id]);
    }

    public function test_answers_are_saved_to_the_running_exam_when_the_student_is_also_placed_in_later_exams(): void
    {
        $f = $this->fixture('mengerjakan');
        $lain = $this->fixture('selesai', 'b');
        // Siswa yang sama sudah ditempatkan pada ujian berikutnya (baris peserta lebih baru, belum dimulai).
        $berikutnya = PesertaUjian::create([
            'siswa_id' => $f['peserta']->siswa_id,
            'sesi_ruang_id' => $lain['peserta']->sesi_ruang_id,
            'status' => 'belum_login',
        ]);

        $this->actingAs($f['siswaUser'], 'sanctum')
            ->putJson('/api/v1/ujian/jawaban', ['items' => [['soal_id' => $f['soalKosong']->id, 'jawaban' => 'A', 'client_seq' => 10]]])
            ->assertOk()
            ->assertJsonPath('status', 'saved');
        $this->actingAs($f['siswaUser'], 'sanctum')->postJson('/api/v1/ujian/submit')->assertOk();

        $this->assertDatabaseHas('nilai', ['peserta_ujian_id' => $f['peserta']->id, 'nilai_akhir' => 100.00]);
        $this->assertDatabaseMissing('jawaban_siswa', ['peserta_ujian_id' => $berikutnya->id]);
        // Setelah ujian dikumpulkan, kiriman susulan dijawab "sudah selesai", bukan dianggap soal salah.
        $this->actingAs($f['siswaUser'], 'sanctum')
            ->putJson('/api/v1/ujian/jawaban', ['items' => [['soal_id' => $f['soalKosong']->id, 'jawaban' => 'B', 'client_seq' => 11]]])
            ->assertStatus(423)
            ->assertJsonPath('error.code', 'ALREADY_SUBMITTED');
    }

    public function test_a_waiting_room_left_from_another_exam_does_not_hide_the_running_one(): void
    {
        $f = $this->fixture('mengerjakan');
        $lain = $this->fixture('selesai', 'b');
        // Baris lebih baru: siswa pernah memasukkan token ujian lain yang tidak pernah dimulai dan sudah berakhir.
        $lain['peserta']->sesiRuang->update(['jam_mulai' => '06:00', 'jam_akhir' => '07:00']);
        $tertinggal = PesertaUjian::create(['siswa_id' => $f['peserta']->siswa_id, 'sesi_ruang_id' => $lain['peserta']->sesi_ruang_id, 'status' => 'menunggu', 'hadir' => false]);

        $this->actingAs($f['siswaUser'], 'sanctum')->getJson('/api/v1/ujian/state')
            ->assertOk()
            ->assertJsonPath('data.status', 'mengerjakan')
            ->assertJsonPath('data.peserta_id', $f['peserta']->id);

        // Setelah ujian dikumpulkan, ruang tunggu yang sudah berakhir itu tidak menahan siswa.
        $this->actingAs($f['siswaUser'], 'sanctum')->postJson('/api/v1/ujian/submit')->assertOk();
        $this->actingAs($f['siswaUser'], 'sanctum')->getJson('/api/v1/ujian/state')->assertJsonPath('data.status', 'selesai');

        // Ruang tunggu pada sesi yang masih berlangsung tetap ditampilkan.
        $tertinggal->sesiRuang->update(['jam_akhir' => '23:00']);
        $this->actingAs($f['siswaUser'], 'sanctum')->getJson('/api/v1/ujian/state')->assertJsonPath('data.peserta_id', $tertinggal->id);
    }

    public function test_an_automatic_submit_is_refused_while_the_server_still_counts_time_left(): void
    {
        $f = $this->fixture('mengerjakan');
        $kirim = fn () => $this->actingAs($f['siswaUser'], 'sanctum')
            ->postJson('/api/v1/ujian/submit', ['alasan' => 'waktu_habis', 'peserta_id' => $f['peserta']->id]);

        $kirim()->assertStatus(409)->assertJsonPath('error.code', 'WAKTU_BELUM_HABIS');
        $this->assertSame('mengerjakan', $f['peserta']->fresh()->status);

        $this->travelTo(Carbon::parse('2026-11-04 08:59:58', 'Asia/Jakarta'));
        $kirim()->assertOk();

        $this->assertSame('selesai', $f['peserta']->fresh()->status);
        $this->assertDatabaseHas('log_aktivitas', ['aksi' => 'ujian.dikirim_otomatis', 'target_id' => $f['peserta']->id]);
    }

    public function test_submit_never_closes_a_different_exam_than_the_one_on_screen(): void
    {
        $f = $this->fixture('mengerjakan');
        $lain = $this->fixture('selesai', 'b');
        $lain['peserta']->update(['siswa_id' => $f['peserta']->siswa_id]);

        $this->actingAs($f['siswaUser'], 'sanctum')
            ->postJson('/api/v1/ujian/submit', ['peserta_id' => $lain['peserta']->id])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ALREADY_SUBMITTED');

        $this->assertSame('mengerjakan', $f['peserta']->fresh()->status);
    }

    /**
     * Dua soal PG; hanya soal pertama yang sudah dijawab (benar).
     *
     * @return array<string, mixed>
     */
    private function fixture(string $status, string $akhiran = ''): array
    {
        $ta = TahunAjaran::create(['nama' => '2026/2027'.$akhiran, 'semester' => 1, 'aktif' => true]);
        $kelas = Kelas::create(['nama' => '7A'.$akhiran, 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $mapel = Mapel::create(['kode' => 'INF'.$akhiran, 'nama' => 'Informatika'.$akhiran]);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $siswaUser = User::factory()->role('siswa')->create();
        $siswa = Siswa::create(['user_id' => $siswaUser->id, 'nis' => '2026900'.$akhiran, 'kelas_id' => $kelas->id]);
        $paket = PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'nama' => 'Paket']);
        $soal = [];
        foreach ([1, 2] as $nomor) {
            $soal[$nomor] = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg', 'konten' => "Soal {$nomor}", 'kunci' => 'A']);
            OpsiSoal::create(['bank_soal_id' => $soal[$nomor]->id, 'konten' => 'Ya', 'urutan' => 1]);
            OpsiSoal::create(['bank_soal_id' => $soal[$nomor]->id, 'konten' => 'Tidak', 'urutan' => 2]);
            PaketSoalItem::create(['paket_soal_id' => $paket->id, 'bank_soal_id' => $soal[$nomor]->id, 'urutan' => $nomor]);
        }
        $jadwal = JadwalUjian::create([
            'mapel_id' => $mapel->id,
            'paket_soal_id' => $paket->id,
            'tahun_ajaran_id' => $ta->id,
            'nama' => 'PTS',
            'tanggal' => '2026-11-04',
            'durasi_menit' => 60,
            'bobot_snapshot' => ['pg' => '1.00'],
            'soal_snapshot' => [$soal[1]->id, $soal[2]->id],
        ]);
        $ruang = Ruang::create(['nama' => 'R1'.$akhiran, 'kapasitas' => 30]);
        $sesi = SesiRuang::create(['jadwal_ujian_id' => $jadwal->id, 'ruang_id' => $ruang->id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '09:00']);
        $peserta = PesertaUjian::create([
            'siswa_id' => $siswa->id,
            'sesi_ruang_id' => $sesi->id,
            'status' => $status,
            'hadir' => true,
            'waktu_mulai' => Carbon::parse('2026-11-04 08:00:00', 'Asia/Jakarta')->utc(),
            'waktu_selesai' => Carbon::parse('2026-11-04 09:00:00', 'Asia/Jakarta')->utc(),
        ]);
        JawabanSiswa::create(['peserta_ujian_id' => $peserta->id, 'bank_soal_id' => $soal[1]->id, 'jawaban' => 'A', 'client_seq' => 1]);

        return ['siswaUser' => $siswaUser, 'jadwal' => $jadwal, 'peserta' => $peserta, 'soalKosong' => $soal[2]];
    }
}
