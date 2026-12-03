<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\GuruMapel;
use App\Models\Mapel;
use App\Models\OpsiSoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PratinjauSoalTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_sees_every_question_of_a_subject_in_student_shape_without_answer_key(): void
    {
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);
        Mapel::create(['kode' => 'KSG', 'nama' => 'Kosong']);
        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $pg = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'pg', 'konten' => 'Soal PG', 'kunci' => 'B', 'rubrik' => null]);
        OpsiSoal::create(['bank_soal_id' => $pg->id, 'konten' => 'satu', 'urutan' => 1]);
        OpsiSoal::create(['bank_soal_id' => $pg->id, 'konten' => 'dua', 'urutan' => 2]);
        $jodoh = BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'menjodohkan', 'konten' => 'Jodohkan', 'kunci' => ['1' => 'a'], 'rubrik' => null]);
        $kiri = OpsiSoal::create(['bank_soal_id' => $jodoh->id, 'konten' => 'kiri 1', 'sisi' => 'kiri', 'urutan' => 1]);
        $kanan = OpsiSoal::create(['bank_soal_id' => $jodoh->id, 'konten' => 'kanan a', 'sisi' => 'kanan', 'urutan' => 1]);
        BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $mapel->id, 'tipe' => 'essay', 'konten' => 'Uraikan', 'kunci' => 'RAHASIA', 'rubrik' => 'RUBRIK RAHASIA']);

        $operator = User::factory()->role('operator')->create();

        $this->actingAs($operator, 'sanctum')->getJson('/api/v1/pratinjau/mapel')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.jumlah_soal', 3);

        $respons = $this->actingAs($operator, 'sanctum')->getJson('/api/v1/pratinjau/soal?mapel_id='.$mapel->id)->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.tipe', 'pg')
            ->assertJsonPath('data.0.opsi.1.konten', 'dua')
            ->assertJsonPath('data.1.opsi.kiri.0.konten', 'kiri 1')
            ->assertJsonPath('data.1.opsi.kanan.0.konten', 'kanan a');

        $respons->assertJsonPath('data.0.jawaban_benar', $pg->opsiSoal()->where('urutan', 2)->value('id'))
            ->assertJsonPath('data.1.jawaban_benar.'.$kiri->id, $kanan->id)
            ->assertJsonPath('data.2.jawaban_benar', 'RAHASIA');
        // Rubrik penilaian tetap tidak ikut terkirim.
        $this->assertStringNotContainsString('RUBRIK RAHASIA', $respons->getContent());
    }

    public function test_student_is_forbidden_and_superadmin_may_open_the_preview(): void
    {
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);

        $siswa = User::factory()->role('siswa')->create();
        $this->actingAs($siswa, 'sanctum')->getJson('/api/v1/pratinjau/mapel')->assertForbidden();
        $this->actingAs($siswa, 'sanctum')->getJson('/api/v1/pratinjau/soal?mapel_id='.$mapel->id)->assertForbidden();

        $this->actingAs(User::factory()->role('superadmin')->create(), 'sanctum')
            ->getJson('/api/v1/pratinjau/soal?mapel_id='.$mapel->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_teacher_previews_only_the_subjects_they_teach(): void
    {
        $diampu = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);
        $lain = Mapel::create(['kode' => 'IPA', 'nama' => 'IPA']);
        $userGuru = User::factory()->role('guru')->create();
        $guru = Guru::create(['user_id' => $userGuru->id]);
        GuruMapel::create(['guru_id' => $guru->id, 'mapel_id' => $diampu->id]);
        foreach ([$diampu, $lain] as $m) {
            BankSoal::create(['guru_id' => $guru->id, 'mapel_id' => $m->id, 'tipe' => 'essay', 'konten' => 'Soal '.$m->kode, 'kunci' => null, 'rubrik' => null]);
        }

        $this->actingAs($userGuru, 'sanctum')->getJson('/api/v1/pratinjau/mapel')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $diampu->id);
        $this->actingAs($userGuru, 'sanctum')->getJson('/api/v1/pratinjau/soal?mapel_id='.$diampu->id)->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($userGuru, 'sanctum')->getJson('/api/v1/pratinjau/soal?mapel_id='.$lain->id)->assertForbidden();
    }
}
