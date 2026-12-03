<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\JadwalUjian;
use App\Models\Kelas;
use App\Models\Mapel;
use App\Models\PaketSoal;
use App\Models\PengawasSesi;
use App\Models\PesertaUjian;
use App\Models\Ruang;
use App\Models\SesiRuang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\TokenUjian;
use App\Models\User;
use App\Services\TokenUjianService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenBersamaTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Dua jadwal (dua tingkat/mapel) pada tanggal, ruang, dan jam yang sama; satu siswa tiap jadwal.
     *
     * @return array{operator: User, sesi: array<int, SesiRuang>, siswa: array<int, Siswa>}
     */
    private function fixture(string $jamAkhirKedua = '10:00'): array
    {
        Carbon::setTestNow(Carbon::parse('2026-11-04 08:30', 'Asia/Jakarta'));
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $ruang = Ruang::create(['nama' => 'R1', 'kapasitas' => 30]);
        $operator = User::factory()->role('operator')->create();
        $sesi = [];
        $siswa = [];
        foreach ([1, 2] as $i) {
            $kelas = Kelas::create(['nama' => '7'.$i, 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
            $mapel = Mapel::create(['kode' => 'M'.$i, 'nama' => 'Mapel '.$i]);
            $paket = PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'nama' => 'P'.$i]);
            $soal = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg', 'konten' => 'x', 'kunci' => 'A']);
            $jadwal = JadwalUjian::create([
                'mapel_id' => $mapel->id, 'tahun_ajaran_id' => $ta->id, 'paket_soal_id' => $paket->id, 'nama' => 'UTS '.$i,
                'tanggal' => '2026-11-04', 'durasi_menit' => 60, 'bobot_snapshot' => ['pg' => '1.00'], 'soal_snapshot' => [$soal->id],
            ]);
            $sesi[$i] = SesiRuang::create(['jadwal_ujian_id' => $jadwal->id, 'ruang_id' => $ruang->id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => $i === 2 ? $jamAkhirKedua : '10:00']);
            $siswa[$i] = Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => (string) (100 + $i), 'kelas_id' => $kelas->id]);
            PesertaUjian::create(['siswa_id' => $siswa[$i]->id, 'sesi_ruang_id' => $sesi[$i]->id, 'status' => 'belum_login', 'hadir' => false]);
        }

        return ['operator' => $operator, 'sesi' => $sesi, 'siswa' => $siswa];
    }

    public function test_sesi_serumpun_dalam_satu_ruang_dan_jam_berbagi_satu_token_dan_siswa_masuk_ke_sesinya_sendiri(): void
    {
        $d = $this->fixture();
        $layanan = app(TokenUjianService::class);

        $token1 = $layanan->buat($d['sesi'][1]->load('jadwalUjian'), $d['operator']);
        $token2 = $layanan->buat($d['sesi'][2]->load('jadwalUjian'), $d['operator']);
        $this->assertSame($token1->kode, $token2->kode, 'Satu ruang, satu token.');

        foreach ([1, 2] as $i) {
            $this->actingAs($d['siswa'][$i]->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => $token1->kode])->assertOk();
            $this->assertSame('menunggu', PesertaUjian::where('siswa_id', $d['siswa'][$i]->id)->value('status'));
        }
    }

    public function test_ganti_token_mengganti_kode_di_semua_sesi_serumpun_dan_menonaktifkan_yang_lama(): void
    {
        $d = $this->fixture();
        $layanan = app(TokenUjianService::class);
        $lama = $layanan->buat($d['sesi'][1]->load('jadwalUjian'), $d['operator'])->kode;
        $layanan->buat($d['sesi'][2]->load('jadwalUjian'), $d['operator']);

        $baru = $this->actingAs($d['operator'], 'sanctum')->postJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/token/generate")->assertOk()->json('data.kode');

        $this->assertNotSame($lama, $baru);
        $this->assertSame([$baru], TokenUjian::where('aktif', true)->pluck('kode')->unique()->values()->all());
        $this->assertSame(2, TokenUjian::where('aktif', true)->count());
        $this->actingAs($d['siswa'][2]->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => $lama])->assertStatus(422);
        $this->actingAs($d['siswa'][2]->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => $baru])->assertOk();
    }

    public function test_jam_berbeda_tidak_berbagi_token_dan_siswa_tidak_dapat_memakai_token_ruang_lain(): void
    {
        $d = $this->fixture('11:00');
        $layanan = app(TokenUjianService::class);

        $token1 = $layanan->buat($d['sesi'][1]->load('jadwalUjian'), $d['operator']);
        $token2 = $layanan->buat($d['sesi'][2]->load('jadwalUjian'), $d['operator']);
        $this->assertNotSame($token1->kode, $token2->kode);

        $this->actingAs($d['siswa'][2]->user, 'sanctum')->postJson('/api/v1/ujian/join', ['token' => $token1->kode])
            ->assertStatus(403);
    }

    public function test_monitoring_dan_kontrol_sesi_menggabungkan_mapel_yang_diujikan_bersamaan_di_satu_ruang(): void
    {
        $d = $this->fixture();
        $guruUser = User::factory()->role('guru')->create();
        $guru = Guru::create(['user_id' => $guruUser->id]);
        foreach ([1, 2] as $i) {
            PengawasSesi::create(['sesi_ruang_id' => $d['sesi'][$i]->id, 'guru_id' => $guru->id]);
        }

        $mon = $this->actingAs($guruUser, 'sanctum')->getJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/monitoring")->assertOk();
        $this->assertCount(2, $mon->json('data.peserta'));
        $this->assertEqualsCanonicalizing(['Mapel 1', 'Mapel 2'], array_column($mon->json('data.peserta'), 'mapel'));
        $this->assertEqualsCanonicalizing([$d['sesi'][1]->id, $d['sesi'][2]->id], $mon->json('data.sesi.sesi_ids'));

        $kontrol = $this->actingAs($guruUser, 'sanctum')->getJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/peserta")->assertOk();
        $this->assertCount(2, $kontrol->json('data.peserta_ujian'));
        $this->assertSame('Mapel 1, Mapel 2', $kontrol->json('data.mapel_gabungan'));

        // Satu simpanan presensi untuk siswa dari dua mapel sekaligus.
        $ids = PesertaUjian::pluck('id')->map(fn ($id) => ['peserta_id' => $id, 'hadir' => true])->all();
        $this->actingAs($guruUser, 'sanctum')->postJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/kehadiran", ['kehadiran' => $ids])->assertOk();
        $this->assertSame(2, PesertaUjian::where('hadir', true)->count());
    }

    public function test_guru_hanya_melihat_sesi_serumpun_yang_ditugaskan_kepadanya_di_kontrol_sesi(): void
    {
        $d = $this->fixture();
        $guruUser = User::factory()->role('guru')->create();
        PengawasSesi::create(['sesi_ruang_id' => $d['sesi'][1]->id, 'guru_id' => Guru::create(['user_id' => $guruUser->id])->id]);

        $kontrol = $this->actingAs($guruUser, 'sanctum')->getJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/peserta")->assertOk();

        $this->assertCount(1, $kontrol->json('data.peserta_ujian'));
        $ids = [['peserta_id' => PesertaUjian::where('sesi_ruang_id', $d['sesi'][2]->id)->value('id'), 'hadir' => true]];
        $this->actingAs($guruUser, 'sanctum')->postJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/kehadiran", ['kehadiran' => $ids])->assertStatus(422);
    }

    public function test_mulai_ruang_dengan_semua_serumpun_memulai_siswa_hadir_dari_semua_mapel(): void
    {
        $d = $this->fixture();
        PesertaUjian::query()->update(['status' => 'menunggu', 'hadir' => true]);

        $this->actingAs($d['operator'], 'sanctum')->postJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/mulai", ['semua_serumpun' => true])
            ->assertOk()->assertJsonPath('message', 'Ujian berhasil dimulai untuk 2 peserta.');

        $this->assertSame(2, PesertaUjian::where('status', 'mengerjakan')->count());
    }

    public function test_daftar_sesi_menyatukan_jadwal_serumpun_dalam_satu_kelompok(): void
    {
        $d = $this->fixture();

        $data = $this->actingAs($d['operator'], 'sanctum')->getJson('/api/v1/pengawasan/sesi')->assertOk()->json('data');

        $this->assertCount(1, array_unique(array_column($data, 'kelompok')));
        $this->assertEqualsCanonicalizing(['Mapel 1', 'Mapel 2'], $data[0]['kelompok_mapel']);
        $this->assertEqualsCanonicalizing(['UTS 1', 'UTS 2'], $data[0]['kelompok_jadwal']);
    }

    public function test_daftar_sesi_memisahkan_kelompok_bila_jam_berbeda(): void
    {
        $d = $this->fixture('11:00');

        $data = $this->actingAs($d['operator'], 'sanctum')->getJson('/api/v1/pengawasan/sesi')->assertOk()->json('data');

        $this->assertCount(2, array_unique(array_column($data, 'kelompok')));
        $this->assertCount(1, $data[0]['kelompok_mapel']);
    }

    public function test_monitoring_kelompok_memuat_semua_mapel_dan_ruang_serumpun_dan_membatasi_guru(): void
    {
        $d = $this->fixture();
        $ruang2 = Ruang::create(['nama' => 'R2', 'kapasitas' => 30]);
        $sesiLain = SesiRuang::create(['jadwal_ujian_id' => $d['sesi'][1]->jadwal_ujian_id, 'ruang_id' => $ruang2->id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '10:00']);
        $siswaLain = Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => '300', 'kelas_id' => $d['siswa'][1]->kelas_id]);
        PesertaUjian::create(['siswa_id' => $siswaLain->id, 'sesi_ruang_id' => $sesiLain->id, 'status' => 'menunggu', 'hadir' => true]);

        $respons = $this->actingAs($d['operator'], 'sanctum')->getJson("/api/v1/pengawasan/sesi/{$d['sesi'][1]->id}/monitoring-kelompok")->assertOk();
        $this->assertCount(3, $respons->json('data.peserta'));
        $this->assertCount(2, $respons->json('data.ruang'));
        $this->assertSame(2, $respons->json('data.jadwal.jumlah_mapel'));

        $guruTanpaTugas = User::factory()->role('guru')->create();
        Guru::create(['user_id' => $guruTanpaTugas->id]);
        $this->actingAs($guruTanpaTugas, 'sanctum')->getJson("/api/v1/pengawasan/sesi/{$d['sesi'][1]->id}/monitoring-kelompok")->assertForbidden();

        $guruUser = User::factory()->role('guru')->create();
        PengawasSesi::create(['sesi_ruang_id' => $d['sesi'][1]->id, 'guru_id' => Guru::create(['user_id' => $guruUser->id])->id]);
        $this->actingAs($guruUser, 'sanctum')->getJson("/api/v1/pengawasan/sesi/{$d['sesi'][1]->id}/monitoring-kelompok")->assertOk();
    }

    public function test_monitoring_kelompok_tidak_menyertakan_sesi_dengan_jam_berbeda(): void
    {
        $d = $this->fixture('11:00');

        $respons = $this->actingAs($d['operator'], 'sanctum')->getJson("/api/v1/pengawasan/sesi/{$d['sesi'][1]->id}/monitoring-kelompok")->assertOk();

        $this->assertCount(1, $respons->json('data.peserta'));
    }

    public function test_mulai_serentak_satu_klik_memulai_semua_mapel_serumpun(): void
    {
        $d = $this->fixture();
        PesertaUjian::query()->update(['status' => 'menunggu', 'hadir' => true]);
        $jadwalId = $d['sesi'][1]->jadwal_ujian_id;

        $this->actingAs($d['operator'], 'sanctum')->getJson("/api/v1/jadwal/{$jadwalId}/kesiapan-serentak")
            ->assertOk()->assertJsonPath('data.total_siap', 2)->assertJsonCount(2, 'data.ruang');
        $this->actingAs($d['operator'], 'sanctum')->postJson("/api/v1/jadwal/{$jadwalId}/mulai-serentak")->assertOk();

        $this->assertSame(2, PesertaUjian::where('status', 'mengerjakan')->count());
    }

    public function test_pengawas_diisi_sekali_berlaku_untuk_semua_mapel_serumpun_di_ruang_itu(): void
    {
        $d = $this->fixture();
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);

        $this->actingAs($d['operator'], 'sanctum')->postJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/pengawas", ['guru_ids' => [$guru->id]])
            ->assertOk()->assertJsonPath('data.jumlah_sesi', 2);

        $this->assertSame(2, PengawasSesi::where('guru_id', $guru->id)->count());
        $this->assertTrue(PengawasSesi::where(['sesi_ruang_id' => $d['sesi'][2]->id, 'guru_id' => $guru->id])->exists());

        // Menyimpan ulang dengan guru lain mengganti pengawas di semua sesi serumpun tanpa bentrok dengan dirinya sendiri.
        $lain = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $this->actingAs($d['operator'], 'sanctum')->postJson("/api/v1/sesi-ruang/{$d['sesi'][2]->id}/pengawas", ['guru_ids' => [$lain->id, $guru->id]])->assertOk();
        $this->assertSame(4, PengawasSesi::count());
    }

    public function test_pengawas_tetap_bentrok_bila_ruang_berbeda_pada_jam_bertabrakan(): void
    {
        $d = $this->fixture();
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $ruang2 = Ruang::create(['nama' => 'R2', 'kapasitas' => 30]);
        $sesiLain = SesiRuang::create(['jadwal_ujian_id' => $d['sesi'][1]->jadwal_ujian_id, 'ruang_id' => $ruang2->id, 'sesi_ke' => 1, 'jam_mulai' => '09:00', 'jam_akhir' => '11:00']);
        PengawasSesi::create(['sesi_ruang_id' => $sesiLain->id, 'guru_id' => $guru->id]);

        $this->actingAs($d['operator'], 'sanctum')->postJson("/api/v1/sesi-ruang/{$d['sesi'][1]->id}/pengawas", ['guru_ids' => [$guru->id]])
            ->assertStatus(422)->assertJsonPath('error.code', 'SUPERVISOR_CONFLICT');
        $this->assertSame(1, PengawasSesi::count());
    }

    public function test_sesi_baru_mewarisi_pengawas_dari_sesi_serumpun(): void
    {
        $d = $this->fixture();
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        PengawasSesi::create(['sesi_ruang_id' => $d['sesi'][1]->id, 'guru_id' => $guru->id]);
        $jadwalBaru = JadwalUjian::create([
            'mapel_id' => $d['sesi'][1]->jadwalUjian->mapel_id, 'tahun_ajaran_id' => $d['sesi'][1]->jadwalUjian->tahun_ajaran_id,
            'paket_soal_id' => $d['sesi'][1]->jadwalUjian->paket_soal_id, 'nama' => 'UTS 3', 'tanggal' => '2026-11-04',
            'durasi_menit' => 60, 'bobot_snapshot' => ['pg' => '1.00'], 'soal_snapshot' => $d['sesi'][1]->jadwalUjian->soal_snapshot,
        ]);

        $this->actingAs($d['operator'], 'sanctum')->postJson('/api/v1/sesi-ruang', [
            'jadwal_ujian_id' => $jadwalBaru->id, 'ruang_id' => $d['sesi'][1]->ruang_id, 'sesi_ke' => 1,
            'jam_mulai' => '08:00', 'jam_akhir' => '10:00', 'siswa_ids' => [$d['siswa'][1]->id],
        ])->assertCreated();

        $baru = SesiRuang::where('jadwal_ujian_id', $jadwalBaru->id)->firstOrFail();
        $this->assertTrue(PengawasSesi::where(['sesi_ruang_id' => $baru->id, 'guru_id' => $guru->id])->exists());
    }

    public function test_reset_login_serentak_mencakup_semua_mapel_serumpun(): void
    {
        $d = $this->fixture();
        PesertaUjian::query()->update(['status' => 'menunggu']);

        $this->actingAs($d['operator'], 'sanctum')->postJson("/api/v1/jadwal/{$d['sesi'][1]->jadwal_ujian_id}/reset-login-serentak")
            ->assertOk()->assertJsonPath('data.jumlah', 2);
    }

    public function test_mulai_serentak_tidak_menyentuh_jadwal_dengan_jam_berbeda(): void
    {
        $d = $this->fixture('11:00');
        PesertaUjian::query()->update(['status' => 'menunggu', 'hadir' => true]);

        $this->actingAs($d['operator'], 'sanctum')->postJson("/api/v1/jadwal/{$d['sesi'][1]->jadwal_ujian_id}/mulai-serentak")->assertOk();

        $this->assertSame('mengerjakan', PesertaUjian::where('sesi_ruang_id', $d['sesi'][1]->id)->value('status'));
        $this->assertSame('menunggu', PesertaUjian::where('sesi_ruang_id', $d['sesi'][2]->id)->value('status'));
    }
}
