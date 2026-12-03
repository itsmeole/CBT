<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\JadwalUjian;
use App\Models\Kelas;
use App\Models\Mapel;
use App\Models\PaketSoal;
use App\Models\PesertaUjian;
use App\Models\Ruang;
use App\Models\SesiRuang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HapusMasterDataTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = User::factory()->role('operator')->create();
    }

    private function hapus(string $url)
    {
        return $this->actingAs($this->operator, 'sanctum')->deleteJson('/api/v1/'.$url);
    }

    public function test_mapel_tidak_terpakai_terhapus_permanen_dan_kodenya_bisa_dipakai_lagi(): void
    {
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);

        $this->hapus("mapel/{$mapel->id}")->assertOk();

        $this->assertDatabaseMissing('mapel', ['id' => $mapel->id]);
        $this->actingAs($this->operator, 'sanctum')->postJson('/api/v1/mapel', ['kode' => 'MTK', 'nama' => 'Matematika'])->assertCreated();
    }

    public function test_mapel_yang_masih_punya_soal_ditolak_dan_tetap_ada(): void
    {
        $mapel = Mapel::create(['kode' => 'IPA', 'nama' => 'IPA']);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg', 'konten' => 'x', 'kunci' => 'A']);

        $this->hapus("mapel/{$mapel->id}")->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->assertDatabaseHas('mapel', ['id' => $mapel->id, 'deleted_at' => null]);
        $this->assertDatabaseCount('bank_soal', 1);
    }

    public function test_kelas_dan_ruang_dan_tahun_ajaran_dihapus_permanen_bila_kosong_dan_ditolak_bila_dipakai(): void
    {
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelas = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => '1', 'kelas_id' => $kelas->id]);
        $ruang = Ruang::create(['nama' => 'R1', 'kapasitas' => 5]);
        $ruangPakai = Ruang::create(['nama' => 'R2', 'kapasitas' => 5]);

        $this->hapus("kelas/{$kelas->id}")->assertStatus(422);
        $this->actingAs(User::factory()->role('superadmin')->create(), 'sanctum')->deleteJson("/api/v1/tahun-ajaran/{$ta->id}")->assertStatus(422);
        $this->assertDatabaseHas('kelas', ['id' => $kelas->id]);

        $this->hapus("ruang/{$ruang->id}")->assertOk();
        $this->assertDatabaseMissing('ruang', ['id' => $ruang->id]);
        $this->assertDatabaseHas('ruang', ['id' => $ruangPakai->id]);

        $kosong = Kelas::create(['nama' => '7B', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $this->hapus("kelas/{$kosong->id}")->assertOk();
        $this->assertDatabaseMissing('kelas', ['id' => $kosong->id]);
    }

    public function test_siswa_tanpa_riwayat_dihapus_permanen_beserta_akunnya(): void
    {
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelas = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $user = User::factory()->role('siswa')->create();
        $siswa = Siswa::create(['user_id' => $user->id, 'nis' => '777', 'kelas_id' => $kelas->id]);

        $this->hapus("siswa/{$siswa->id}")->assertOk();

        $this->assertDatabaseMissing('siswa', ['id' => $siswa->id]);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_siswa_dengan_riwayat_diarsipkan_dan_nis_serta_username_dilepas(): void
    {
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelas = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $user = User::factory()->role('siswa')->create(['username' => 'budi']);
        $siswa = Siswa::create(['user_id' => $user->id, 'nis' => '888', 'kelas_id' => $kelas->id]);
        $jadwal = JadwalUjian::create([
            'mapel_id' => $mapel->id, 'tahun_ajaran_id' => $ta->id, 'nama' => 'U', 'tanggal' => '2026-11-10', 'durasi_menit' => 60, 'bobot_snapshot' => [],
            'paket_soal_id' => PaketSoal::create(['mapel_id' => $mapel->id, 'guru_id' => Guru::create(['user_id' => User::factory()->role('guru')->create()->id])->id, 'nama' => 'P'])->id,
        ]);
        $sesi = SesiRuang::create(['jadwal_ujian_id' => $jadwal->id, 'ruang_id' => Ruang::create(['nama' => 'R', 'kapasitas' => 5])->id, 'sesi_ke' => 1, 'jam_mulai' => '08:00', 'jam_akhir' => '09:00']);
        PesertaUjian::create(['siswa_id' => $siswa->id, 'sesi_ruang_id' => $sesi->id, 'status' => 'selesai', 'hadir' => true]);

        $this->hapus("siswa/{$siswa->id}")->assertOk();

        $this->assertSoftDeleted('siswa', ['id' => $siswa->id]);
        $this->assertDatabaseHas('peserta_ujian', ['siswa_id' => $siswa->id]);
        $this->assertDatabaseMissing('siswa', ['nis' => '888']);
        $this->assertDatabaseMissing('users', ['username' => 'budi']);
        $this->assertFalse((bool) $user->fresh()->aktif);
    }

    public function test_pesan_validasi_berbahasa_indonesia_bukan_kunci_terjemahan(): void
    {
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelas = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $siswa = Siswa::create(['user_id' => User::factory()->role('siswa')->create()->id, 'nis' => '5', 'kelas_id' => $kelas->id]);

        $respons = $this->actingAs($this->operator, 'sanctum')->putJson("/api/v1/siswa/{$siswa->id}", ['password' => '123'])->assertStatus(422);

        $this->assertStringNotContainsString('validation.', $respons->getContent());
        $this->assertStringContainsString('Password minimal 6 karakter', $respons->getContent());
    }
}
