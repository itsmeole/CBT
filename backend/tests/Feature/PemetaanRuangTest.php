<?php

namespace Tests\Feature;

use App\Models\Kelas;
use App\Models\PemetaanRuang;
use App\Models\Ruang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class PemetaanRuangTest extends TestCase
{
    use RefreshDatabase;

    public function test_room_code_is_saved_and_returned(): void
    {
        $operator = User::factory()->role('operator')->create();

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/ruang', ['kode' => 'R-01', 'nama' => 'Ruang 01', 'kapasitas' => 30])
            ->assertCreated()
            ->assertJsonPath('data.kode', 'R-01');

        $id = Ruang::query()->firstOrFail()->id;
        $this->actingAs($operator, 'sanctum')->putJson("/api/v1/ruang/{$id}", ['kode' => 'LAB-1'])->assertOk();
        $this->actingAs($operator, 'sanctum')->getJson('/api/v1/ruang')->assertJsonPath('data.0.kode', 'LAB-1');
    }

    public function test_operator_maps_students_to_rooms_and_can_move_and_release_them(): void
    {
        [$operator, $ta, $siswa, $ruangA, $ruangB] = $this->fixture();

        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'pemetaan' => [['ruang_id' => $ruangA->id, 'siswa_ids' => [$siswa[0]->id, $siswa[1]->id]]],
        ])->assertOk();

        $this->actingAs($operator, 'sanctum')->getJson("/api/v1/pemetaan-ruang?tahun_ajaran_id={$ta->id}")
            ->assertOk()->assertJsonCount(2, 'data');

        // Pindahkan siswa pertama ke ruang B dan lepaskan siswa kedua.
        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'pemetaan' => [['ruang_id' => $ruangB->id, 'siswa_ids' => [$siswa[0]->id]]],
            'lepas_siswa_ids' => [$siswa[1]->id],
        ])->assertOk();

        $this->assertSame($ruangB->id, PemetaanRuang::where('siswa_id', $siswa[0]->id)->value('ruang_id'));
        $this->assertDatabaseMissing('pemetaan_ruang', ['siswa_id' => $siswa[1]->id]);
    }

    public function test_room_capacity_is_enforced_on_the_final_result(): void
    {
        [$operator, $ta, $siswa, , $ruangB] = $this->fixture(); // ruang B berkapasitas 1

        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'pemetaan' => [['ruang_id' => $ruangB->id, 'siswa_ids' => [$siswa[0]->id, $siswa[1]->id]]],
        ])->assertStatus(422)->assertJsonPath('error.code', 'CAPACITY_EXCEEDED');

        $this->assertSame(0, PemetaanRuang::count());
    }

    public function test_reset_can_be_limited_to_certain_classes_and_roles_are_enforced(): void
    {
        [$operator, $ta, $siswa, $ruangA] = $this->fixture();
        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'pemetaan' => [['ruang_id' => $ruangA->id, 'siswa_ids' => [$siswa[0]->id, $siswa[2]->id]]],
        ])->assertOk();

        $this->actingAs($operator, 'sanctum')->deleteJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'kelas_ids' => [$siswa[2]->kelas_id],
        ])->assertOk()->assertJsonPath('data.dihapus', 1);
        $this->assertSame(1, PemetaanRuang::count());

        $guru = User::factory()->role('guru')->create();
        $this->actingAs($guru, 'sanctum')->getJson("/api/v1/pemetaan-ruang?tahun_ajaran_id={$ta->id}")->assertForbidden();
    }

    public function test_deleting_a_student_frees_the_room_seat_and_hides_the_orphan_mapping(): void
    {
        [$operator, $ta, $siswa, , $ruangB] = $this->fixture(); // ruang B berkapasitas 1

        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'pemetaan' => [['ruang_id' => $ruangB->id, 'siswa_ids' => [$siswa[0]->id]]],
        ])->assertOk();

        $this->actingAs($operator, 'sanctum')->deleteJson("/api/v1/siswa/{$siswa[0]->id}")->assertOk();
        $this->assertDatabaseMissing('pemetaan_ruang', ['siswa_id' => $siswa[0]->id]);

        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'pemetaan' => [['ruang_id' => $ruangB->id, 'siswa_ids' => [$siswa[1]->id]]],
        ])->assertOk();
        $this->actingAs($operator, 'sanctum')->getJson("/api/v1/pemetaan-ruang?tahun_ajaran_id={$ta->id}")->assertJsonCount(1, 'data');
    }

    public function test_mapping_left_behind_by_a_removed_student_is_ignored_and_pruned(): void
    {
        [$operator, $ta, $siswa, , $ruangB] = $this->fixture();
        PemetaanRuang::create(['tahun_ajaran_id' => $ta->id, 'siswa_id' => $siswa[0]->id, 'ruang_id' => $ruangB->id]);
        $siswa[0]->delete(); // dihapus tanpa melalui API: pemetaan tertinggal

        $this->actingAs($operator, 'sanctum')->getJson("/api/v1/pemetaan-ruang?tahun_ajaran_id={$ta->id}")->assertJsonCount(0, 'data');

        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'pemetaan' => [['ruang_id' => $ruangB->id, 'siswa_ids' => [$siswa[1]->id]]],
        ])->assertOk();
        $this->assertSame(1, PemetaanRuang::count());
    }

    public function test_attendance_excel_is_printed_from_the_mapping_without_any_schedule(): void
    {
        [$operator, $ta, $siswa, $ruangA] = $this->fixture();
        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $ta->id,
            'pemetaan' => [['ruang_id' => $ruangA->id, 'siswa_ids' => [$siswa[0]->id, $siswa[2]->id]]],
        ])->assertOk();

        $semua = $this->actingAs($operator, 'sanctum')->get("/api/v1/pemetaan-ruang/daftar-hadir?tahun_ajaran_id={$ta->id}&judul=PAS&tanggal=2026-12-01");
        $semua->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $sheet = $this->bacaXlsx($semua->getContent())->getSheet(0);
        $this->assertSame('PAS', $sheet->getCell('C3')->getValue());
        $this->assertSame('Daftar Hadir Peserta Ujian', $sheet->getCell('A1')->getValue());
        $nama = collect($sheet->toArray())->pluck(2)->filter()->values()->all();
        $this->assertContains($siswa[0]->user->name, $nama);
        $this->assertContains($siswa[2]->user->name, $nama);

        $satuRuang = $this->actingAs($operator, 'sanctum')->get("/api/v1/pemetaan-ruang/daftar-hadir?tahun_ajaran_id={$ta->id}&ruang_id={$ruangA->id}");
        $satuRuang->assertOk();
        $this->assertSame(1, $this->bacaXlsx($satuRuang->getContent())->getSheetCount());
    }

    public function test_attendance_excel_is_still_generated_when_nobody_is_mapped_and_is_restricted_by_role(): void
    {
        [$operator, $ta] = $this->fixture();

        $kosong = $this->actingAs($operator, 'sanctum')->get("/api/v1/pemetaan-ruang/daftar-hadir?tahun_ajaran_id={$ta->id}");
        $kosong->assertOk();
        $this->assertStringContainsString('Belum ada siswa', (string) $this->bacaXlsx($kosong->getContent())->getSheet(0)->getCell('A5')->getValue());

        $guru = User::factory()->role('guru')->create();
        $this->actingAs($guru, 'sanctum')->get("/api/v1/pemetaan-ruang/daftar-hadir?tahun_ajaran_id={$ta->id}")->assertForbidden();
    }

    public function test_students_from_another_academic_year_are_rejected(): void
    {
        [$operator, , $siswa, $ruangA] = $this->fixture();
        $taLain = TahunAjaran::create(['nama' => '2027/2028', 'semester' => 1, 'aktif' => false]);

        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/pemetaan-ruang', [
            'tahun_ajaran_id' => $taLain->id,
            'pemetaan' => [['ruang_id' => $ruangA->id, 'siswa_ids' => [$siswa[0]->id]]],
        ])->assertStatus(422);
    }

    /**
     * @return array{0: User, 1: TahunAjaran, 2: array<int, Siswa>, 3: Ruang, 4: Ruang}
     */
    private function bacaXlsx(string $isi): Spreadsheet
    {
        $temp = tempnam(sys_get_temp_dir(), 'xls');
        file_put_contents($temp, $isi);
        try {
            return IOFactory::load($temp);
        } finally {
            @unlink($temp);
        }
    }

    private function fixture(): array
    {
        $operator = User::factory()->role('operator')->create();
        $ta = TahunAjaran::create(['nama' => '2026/2027', 'semester' => 1, 'aktif' => true]);
        $kelas7 = Kelas::create(['nama' => '7A', 'tingkat' => '7', 'tahun_ajaran_id' => $ta->id]);
        $kelas8 = Kelas::create(['nama' => '8A', 'tingkat' => '8', 'tahun_ajaran_id' => $ta->id]);
        $siswa = [];
        foreach ([[$kelas7, '1'], [$kelas7, '2'], [$kelas8, '3']] as [$kelas, $nis]) {
            $user = User::factory()->role('siswa')->create();
            $siswa[] = Siswa::create(['user_id' => $user->id, 'nis' => '2026000'.$nis, 'kelas_id' => $kelas->id]);
        }
        $ruangA = Ruang::create(['kode' => 'A', 'nama' => 'Ruang A', 'kapasitas' => 10]);
        $ruangB = Ruang::create(['kode' => 'B', 'nama' => 'Ruang B', 'kapasitas' => 1]);

        return [$operator, $ta, $siswa, $ruangA, $ruangB];
    }
}
