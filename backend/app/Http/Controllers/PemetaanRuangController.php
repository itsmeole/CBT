<?php

namespace App\Http\Controllers;

use App\Models\PemetaanRuang;
use App\Models\Ruang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Services\AuditLogService;
use App\Services\DaftarHadirRuangExcelService;
use App\Services\DokumenExcelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pemetaan tetap siswa ke ruang ujian (dilakukan sekali per tahun ajaran). Penempatan peserta pada jadwal
 * ujian kemudian mengikuti pemetaan ini, sehingga tidak perlu menata ruang berulang untuk setiap mapel.
 */
class PemetaanRuangController extends Controller
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['tahun_ajaran_id' => ['required', 'integer', 'exists:tahun_ajaran,id']]);

        // Siswa yang sudah dihapus tidak dihitung (pemetaannya yatim).
        $data = PemetaanRuang::query()
            ->where('tahun_ajaran_id', $validated['tahun_ajaran_id'])
            ->whereHas('siswa')
            ->get(['siswa_id', 'ruang_id'])
            ->map(fn (PemetaanRuang $p): array => ['siswa_id' => (int) $p->siswa_id, 'ruang_id' => (int) $p->ruang_id])
            ->values();

        return response()->json(['data' => $data]);
    }

    /**
     * Simpan pemetaan: siswa pada `pemetaan[].siswa_ids` dipindahkan/ditetapkan ke ruangnya, siswa pada
     * `lepas_siswa_ids` dilepas dari ruang. Kapasitas tiap ruang divalidasi terhadap hasil akhirnya.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun_ajaran_id' => ['required', 'integer', 'exists:tahun_ajaran,id'],
            'pemetaan' => ['present', 'array'],
            'pemetaan.*.ruang_id' => ['required', 'integer', 'distinct', 'exists:ruang,id'],
            'pemetaan.*.siswa_ids' => ['present', 'array'],
            'pemetaan.*.siswa_ids.*' => ['integer', 'exists:siswa,id'],
            'lepas_siswa_ids' => ['nullable', 'array'],
            'lepas_siswa_ids.*' => ['integer', 'exists:siswa,id'],
        ]);
        $tahunId = (int) $validated['tahun_ajaran_id'];

        $baru = [];
        foreach ($validated['pemetaan'] as $baris) {
            foreach ($baris['siswa_ids'] as $siswaId) {
                if (isset($baru[$siswaId])) {
                    return $this->error('VALIDATION_ERROR', 'Seorang siswa tidak boleh dimasukkan ke dua ruang sekaligus.', 422);
                }
                $baru[(int) $siswaId] = (int) $baris['ruang_id'];
            }
        }
        $lepas = array_map('intval', $validated['lepas_siswa_ids'] ?? []);

        $siswaTerkait = array_unique([...array_keys($baru), ...$lepas]);
        $siswaValid = Siswa::whereIn('id', $siswaTerkait)
            ->whereHas('kelas', fn ($kelas) => $kelas->where('tahun_ajaran_id', $tahunId))
            ->count();
        if ($siswaValid !== count($siswaTerkait)) {
            return $this->error('VALIDATION_ERROR', 'Semua siswa harus berasal dari tahun ajaran yang dipilih.', 422);
        }

        // Hitung isi akhir tiap ruang: pemetaan saat ini, dikurangi yang dipindah/dilepas, ditambah yang baru.
        $sekarang = PemetaanRuang::where('tahun_ajaran_id', $tahunId)->whereHas('siswa')->pluck('ruang_id', 'siswa_id');
        $akhir = $sekarang->all();
        foreach ($lepas as $siswaId) {
            unset($akhir[$siswaId]);
        }
        foreach ($baru as $siswaId => $ruangId) {
            $akhir[$siswaId] = $ruangId;
        }
        $jumlahPerRuang = array_count_values($akhir);
        $ruangMap = Ruang::whereIn('id', array_keys($jumlahPerRuang))->get()->keyBy('id');
        foreach ($jumlahPerRuang as $ruangId => $jumlah) {
            $ruang = $ruangMap[$ruangId] ?? null;
            if ($ruang && $jumlah > $ruang->kapasitas) {
                return $this->error('CAPACITY_EXCEEDED', "Ruang {$ruang->nama} berkapasitas {$ruang->kapasitas} tetapi akan berisi {$jumlah} siswa.", 422);
            }
        }

        DB::transaction(function () use ($baru, $lepas, $tahunId, $request): void {
            PemetaanRuang::where('tahun_ajaran_id', $tahunId)->whereDoesntHave('siswa')->delete();
            if ($lepas !== []) {
                PemetaanRuang::where('tahun_ajaran_id', $tahunId)->whereIn('siswa_id', $lepas)->delete();
            }
            foreach ($baru as $siswaId => $ruangId) {
                PemetaanRuang::updateOrCreate(
                    ['tahun_ajaran_id' => $tahunId, 'siswa_id' => $siswaId],
                    ['ruang_id' => $ruangId],
                );
            }
            $this->auditLog->record($request->user(), 'pemetaan_ruang.disimpan', 'tahun_ajaran', $tahunId, [
                'ditetapkan' => count($baru),
                'dilepas' => count($lepas),
            ], $request);
        });

        return response()->json(['message' => 'Pemetaan ruangan disimpan.']);
    }

    /** Hapus pemetaan: seluruh tahun ajaran, atau hanya siswa dari kelas tertentu. */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun_ajaran_id' => ['required', 'integer', 'exists:tahun_ajaran,id'],
            'kelas_ids' => ['nullable', 'array'],
            'kelas_ids.*' => ['integer', 'exists:kelas,id'],
        ]);

        $jumlah = PemetaanRuang::where('tahun_ajaran_id', $validated['tahun_ajaran_id'])
            ->when(! empty($validated['kelas_ids']), fn ($query) => $query->whereHas('siswa', fn ($siswa) => $siswa->whereIn('kelas_id', $validated['kelas_ids'])))
            ->delete();

        $this->auditLog->record($request->user(), 'pemetaan_ruang.direset', 'tahun_ajaran', (int) $validated['tahun_ajaran_id'], ['dihapus' => $jumlah], $request);

        return response()->json(['message' => 'Pemetaan ruangan direset.', 'data' => ['dihapus' => $jumlah]]);
    }

    /**
     * Daftar hadir per ruang dari pemetaan (tanpa jadwal/sesi). `ruang_id` kosong = semua ruang, satu halaman per ruang.
     */
    public function daftarHadir(Request $request, DaftarHadirRuangExcelService $excel): Response
    {
        $validated = $request->validate([
            'tahun_ajaran_id' => ['required', 'integer', 'exists:tahun_ajaran,id'],
            'ruang_id' => ['nullable', 'integer', 'exists:ruang,id'],
            'judul' => ['nullable', 'string', 'max:150'],
            'tanggal' => ['nullable', 'date'],
        ]);

        $isi = $excel->render(
            TahunAjaran::findOrFail($validated['tahun_ajaran_id']),
            isset($validated['ruang_id']) ? (int) $validated['ruang_id'] : null,
            $validated['judul'] ?? null,
            isset($validated['tanggal']) ? Carbon::parse($validated['tanggal']) : null,
        );

        $this->auditLog->record($request->user(), 'pemetaan_ruang.daftar_hadir_dicetak', 'tahun_ajaran', (int) $validated['tahun_ajaran_id'], [
            'ruang_id' => $validated['ruang_id'] ?? null,
        ], $request);

        return response($isi, 200, [
            'Content-Type' => DokumenExcelService::MIME,
            'Content-Disposition' => 'attachment; filename="daftar-hadir-ruang.xlsx"',
        ]);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
