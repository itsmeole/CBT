<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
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
        OpsiSoal::create(['bank_soal_id' => $jodoh->id, 'konten' => 'kiri 1', 'sisi' => 'kiri', 'urutan' => 1]);
        OpsiSoal::create(['bank_soal_id' => $jodoh->id, 'konten' => 'kanan a', 'sisi' => 'kanan', 'urutan' => 1]);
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

        $this->assertStringNotContainsString('RAHASIA', $respons->getContent());
        $this->assertStringNotContainsString('kunci', $respons->getContent());
    }

    public function test_only_operator_or_superadmin_may_open_the_preview(): void
    {
        $mapel = Mapel::create(['kode' => 'MTK', 'nama' => 'Matematika']);

        foreach (['guru', 'siswa'] as $role) {
            $user = User::factory()->role($role)->create();
            $this->actingAs($user, 'sanctum')->getJson('/api/v1/pratinjau/mapel')->assertForbidden();
            $this->actingAs($user, 'sanctum')->getJson('/api/v1/pratinjau/soal?mapel_id='.$mapel->id)->assertForbidden();
        }

        $this->actingAs(User::factory()->role('superadmin')->create(), 'sanctum')
            ->getJson('/api/v1/pratinjau/soal?mapel_id='.$mapel->id)->assertOk()->assertJsonCount(0, 'data');
    }
}
