<?php

namespace Tests\Feature;

use App\Models\Kelas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ImporExcelTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<int, array<string, string>>
     */
    private function barisKelas(): array
    {
        return [
            ['nama_kelas' => '7A', 'tingkat' => '7', 'nama_tahun_ajaran' => '2026/2027', 'semester' => '1'],
            ['nama_kelas' => '7B', 'tingkat' => '7', 'nama_tahun_ajaran' => '2026/2027', 'semester' => '1'],
        ];
    }

    public function test_commit_saves_rows_immediately_without_a_queue_worker(): void
    {
        Queue::fake();
        $operator = User::factory()->role('operator')->create();

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/import/excel/kelas/commit', ['items' => $this->barisKelas()])
            ->assertOk()
            ->assertJsonPath('data.imported_count', 2);

        $this->assertSame(2, Kelas::count());
        Queue::assertNothingPushed();
    }

    public function test_commit_reports_invalid_rows_as_a_clear_error_and_saves_nothing(): void
    {
        $operator = User::factory()->role('operator')->create();
        $baris = $this->barisKelas();
        $baris[1]['tingkat'] = '';

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/import/excel/kelas/commit', ['items' => $baris])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'IMPORT_ERROR');
        $this->assertSame(0, Kelas::count());
    }

    public function test_commit_accepts_at_most_fifty_rows_per_request(): void
    {
        $operator = User::factory()->role('operator')->create();
        $baris = array_fill(0, 51, ['nama_kelas' => '7A', 'tingkat' => '7', 'nama_tahun_ajaran' => '2026/2027', 'semester' => '1']);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/import/excel/kelas/commit', ['items' => $baris])
            ->assertStatus(422);
    }

    public function test_preview_returns_every_valid_row_for_the_commit_not_only_the_sample(): void
    {
        $operator = User::factory()->role('operator')->create();
        $sheet = new Spreadsheet;
        $ws = $sheet->getActiveSheet();
        $ws->fromArray(['nama_kelas', 'tingkat', 'nama_tahun_ajaran', 'semester'], null, 'A1');
        for ($i = 1; $i <= 12; $i++) {
            $ws->fromArray(["7-{$i}", '7', '2026/2027', '1'], null, 'A'.($i + 1));
        }
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        (new Xlsx($sheet))->save($path);
        $berkas = new UploadedFile($path, 'kelas.xlsx', null, null, true);

        $hasil = $this->actingAs($operator, 'sanctum')
            ->post('/api/v1/import/excel/kelas/preview', ['file' => $berkas], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertCount(10, $hasil->json('data.preview'));
        $this->assertCount(12, $hasil->json('data.rows'));
        $this->assertSame(12, $hasil->json('data.valid_count'));
    }

    public function test_commit_rejects_unknown_type_and_empty_items(): void
    {
        $operator = User::factory()->role('operator')->create();

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/import/excel/soal/commit', ['items' => $this->barisKelas()])
            ->assertStatus(400);
        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/import/excel/kelas/commit', ['items' => []])
            ->assertStatus(422);
    }
}
