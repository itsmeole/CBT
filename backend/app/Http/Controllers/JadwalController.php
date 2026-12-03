<?php

namespace App\Http\Controllers;

use App\Models\BankSoal;
use App\Models\BobotTipe;
use App\Models\GuruMapel;
use App\Models\JadwalUjian;
use App\Models\PaketSoal;
use App\Models\PaketSoalItem;
use App\Models\PengawasSesi;
use App\Models\PesertaUjian;
use App\Models\SesiRuang;
use App\Models\Siswa;
use App\Models\TahunAjaran;
use App\Services\OtorisasiCbtService;
use App\Services\TokenUjianService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JadwalController extends Controller
{
    public function __construct(private readonly OtorisasiCbtService $otorisasi) {}

    // ==========================================
    // BOBOT TIPE SOAL (Operator & Superadmin)
    // ==========================================
    public function getBobotTipe(): JsonResponse
    {
        return response()->json(['data' => BobotTipe::all()]);
    }

    public function updateBobotTipe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bobot' => 'required|array',
            'bobot.*' => 'required|numeric|min:0.1',
        ]);

        foreach ($validated['bobot'] as $tipe => $nilai) {
            BobotTipe::updateOrCreate(['tipe' => $tipe], ['bobot' => $nilai]);
        }

        return response()->json(['message' => 'Bobot tipe soal berhasil diperbarui.', 'data' => BobotTipe::all()]);
    }

    // ==========================================
    // PAKET SOAL (Guru mapel & Superadmin)
    // ==========================================
    public function getPaketSoal(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = PaketSoal::with(['mapel', 'guru.user', 'items.bankSoal'])->withCount('jadwalUjian');

        if ($user->role === 'guru') {
            $mapelIds = GuruMapel::where('guru_id', $user->guru?->id)->pluck('mapel_id')->unique();
            $query->where('guru_id', $user->guru?->id ?? 0)
                ->whereIn('mapel_id', $mapelIds)
                ->whereDoesntHave('items', fn ($items) => $items->whereHas(
                    'bankSoal',
                    fn ($soal) => $soal->where('guru_id', '!=', $user->guru?->id ?? 0)
                        ->orWhereColumn('bank_soal.mapel_id', '!=', 'paket_soal.mapel_id'),
                ));
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function storePaketSoal(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'mapel_id' => 'required|exists:mapel,id',
            'nama' => 'required|string|max:100',
            'deskripsi' => 'nullable|string',
            'soal_ids' => 'required|array|min:1',
            'soal_ids.*' => 'required|distinct|exists:bank_soal,id',
        ]);

        $soalQuery = BankSoal::query()->whereIn('id', $validated['soal_ids']);
        if ($user->role === 'guru') {
            $soalQuery->where('guru_id', $user->guru?->id ?? 0);
        }
        $accessibleSoalCount = (clone $soalQuery)->count();
        $soalMapelIds = $soalQuery->pluck('mapel_id')->unique();

        if ($user->role === 'guru' && $accessibleSoalCount !== count($validated['soal_ids'])) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Paket hanya dapat menggunakan soal milik Anda.']], 403);
        }

        if ($soalMapelIds->count() !== 1 || (int) $soalMapelIds->first() !== (int) $validated['mapel_id']) {
            return response()->json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Semua soal dalam paket harus berasal dari mapel yang dipilih.']], 422);
        }

        if ($user->role === 'guru') {
            if (! $this->otorisasi->bolehKelolaMapel($user, (int) $validated['mapel_id'])) {
                return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Anda tidak memiliki akses ke mapel ini.']], 403);
            }
            $guruId = $user->guru->id;
        } else {
            // Operator/Superadmin tidak punya data guru. Pemilik paket diambil dari guru pemilik soal
            // (atau dari `guru_id` bila dikirim eksplisit), sehingga form tidak perlu memintanya.
            $request->validate(['guru_id' => 'nullable|exists:guru,id']);
            $guruId = $request->filled('guru_id')
                ? (int) $request->input('guru_id')
                : (int) BankSoal::query()->whereIn('id', $validated['soal_ids'])->orderBy('id')->value('guru_id');
        }

        return DB::transaction(function () use ($validated, $guruId) {
            $paket = PaketSoal::create([
                'mapel_id' => $validated['mapel_id'],
                'guru_id' => $guruId,
                'nama' => $validated['nama'],
                'deskripsi' => $validated['deskripsi'] ?? null,
            ]);

            foreach ($validated['soal_ids'] as $idx => $soalId) {
                PaketSoalItem::create([
                    'paket_soal_id' => $paket->id,
                    'bank_soal_id' => $soalId,
                    'urutan' => $idx + 1,
                ]);
            }

            return response()->json([
                'data' => $paket->load(['items.bankSoal', 'mapel']),
                'message' => 'Paket soal berhasil dibuat.',
            ], 201);
        });
    }

    /**
     * Ubah nama, deskripsi, dan butir soal sebuah paket (mapel tetap). Hanya selama paket belum dipakai di jadwal.
     */
    public function updatePaketSoal(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $paket = PaketSoal::findOrFail($id);

        if ($user->role === 'guru'
            && ((int) $paket->guru_id !== (int) $user->guru?->id
                || ! $this->otorisasi->bolehKelolaMapel($user, (int) $paket->mapel_id))) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Anda tidak memiliki akses ke paket soal ini.']], 403);
        }

        if ($paket->jadwalUjian()->exists()) {
            return response()->json(['error' => ['code' => 'IN_USE', 'message' => 'Paket soal sudah digunakan di jadwal ujian dan tidak dapat diubah.']], 422);
        }

        $validated = $request->validate([
            'nama' => 'required|string|max:100',
            'deskripsi' => 'nullable|string',
            'soal_ids' => 'required|array|min:1',
            'soal_ids.*' => 'required|distinct|exists:bank_soal,id',
        ]);

        $soalQuery = BankSoal::query()->whereIn('id', $validated['soal_ids']);
        if ($user->role === 'guru') {
            $soalQuery->where('guru_id', $user->guru?->id ?? 0);
        }
        if ((clone $soalQuery)->count() !== count($validated['soal_ids'])) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Paket hanya dapat menggunakan soal milik Anda.']], 403);
        }
        $soalMapelIds = $soalQuery->pluck('mapel_id')->unique();
        if ($soalMapelIds->count() !== 1 || (int) $soalMapelIds->first() !== (int) $paket->mapel_id) {
            return response()->json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Semua soal dalam paket harus berasal dari mapel paket ini.']], 422);
        }

        DB::transaction(function () use ($paket, $validated): void {
            $paket->update(['nama' => $validated['nama'], 'deskripsi' => $validated['deskripsi'] ?? null]);
            PaketSoalItem::where('paket_soal_id', $paket->id)->delete();
            foreach ($validated['soal_ids'] as $idx => $soalId) {
                PaketSoalItem::create(['paket_soal_id' => $paket->id, 'bank_soal_id' => $soalId, 'urutan' => $idx + 1]);
            }
        });

        return response()->json([
            'data' => $paket->fresh()->load(['items.bankSoal', 'mapel']),
            'message' => 'Paket soal berhasil diperbarui.',
        ]);
    }

    public function destroyPaketSoal(Request $request, int $id): JsonResponse
    {
        $paket = PaketSoal::findOrFail($id);

        if ($request->user()->role === 'guru'
            && ((int) $paket->guru_id !== (int) $request->user()->guru?->id
                || ! $this->otorisasi->bolehKelolaMapel($request->user(), (int) $paket->mapel_id))) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Anda tidak memiliki akses ke paket soal ini.']], 403);
        }

        if ($paket->jadwalUjian()->exists()) {
            return response()->json(['error' => ['code' => 'IN_USE', 'message' => 'Paket soal sudah digunakan di jadwal ujian dan tidak dapat dihapus.']], 422);
        }

        $paket->delete();

        return response()->json(['message' => 'Paket soal berhasil dihapus.']);
    }

    // ==========================================
    // JADWAL UJIAN (Operator & Superadmin)
    // ==========================================
    public function getJadwal(Request $request): JsonResponse
    {
        $query = JadwalUjian::with([
            'mapel',
            'paketSoal.items',
            'tahunAjaran',
            'sesiRuang' => fn ($sesi) => $sesi->withCount('pesertaUjian')->orderBy('sesi_ke')->orderBy('id'),
            'sesiRuang.ruang',
            'sesiRuang.tokenUjian',
            'sesiRuang.pengawasSesi.guru.user:id,name',
        ])->latest();

        $user = $request->user();
        if ($user->role === 'guru') {
            // Guru melihat jadwal mapel yang diampunya serta jadwal pada hari ia bertugas mengawasi (hanya lihat).
            $query->where(fn ($q) => $q
                ->whereIn('mapel_id', GuruMapel::where('guru_id', $user->guru?->id ?? 0)->select('mapel_id'))
                ->orWhereIn('tanggal', $this->otorisasi->tanggalTugasGuru($user)));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function storeJadwal(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mapel_id' => 'required|exists:mapel,id',
            'paket_soal_id' => 'required|exists:paket_soal,id',
            'tahun_ajaran_id' => 'nullable|exists:tahun_ajaran,id',
            'nama' => 'required|string|max:100',
            'tanggal' => 'required|date',
            'durasi_menit' => 'required|integer|min:1',
        ]);

        $mapelId = (int) $validated['mapel_id'];
        $paket = PaketSoal::with('items.bankSoal')->findOrFail((int) $validated['paket_soal_id']);
        if ($pesan = $this->pesanPaketTidakValid($mapelId, $paket)) {
            return response()->json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => $pesan]], 422);
        }

        $taId = $validated['tahun_ajaran_id'] ?? TahunAjaran::where('aktif', true)->value('id');
        if (! $taId) {
            return response()->json(['error' => ['code' => 'NO_ACTIVE_ACADEMIC_YEAR', 'message' => 'Tidak ada tahun ajaran yang aktif.']], 422);
        }

        $jadwal = $this->simpanJadwal($validated, (int) $taId, $paket);

        return response()->json([
            'data' => $jadwal->load(['mapel', 'paketSoal', 'tahunAjaran']),
            'message' => 'Jadwal ujian berhasil dibuat.',
        ], 201);
    }

    /**
     * Ujian gabungan: beberapa jadwal (mapel/tingkat berbeda) dibuat sekaligus dengan nama, tanggal, dan durasi yang sama,
     * sehingga dapat ditempatkan di ruang yang sama pada jam yang sama.
     */
    public function storeJadwalGabungan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun_ajaran_id' => 'nullable|exists:tahun_ajaran,id',
            'nama' => 'required|string|max:100',
            'tanggal' => 'required|date',
            'durasi_menit' => 'required|integer|min:1',
            'butir' => 'required|array|min:2|max:40',
            'butir.*.mapel_id' => 'required|exists:mapel,id',
            'butir.*.paket_soal_id' => 'required|exists:paket_soal,id',
        ]);

        $mapelIds = collect($validated['butir'])->pluck('mapel_id');
        if ($mapelIds->count() !== $mapelIds->unique()->count()) {
            return response()->json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Satu mapel tidak boleh dipilih dua kali dalam ujian gabungan.']], 422);
        }

        $taId = $validated['tahun_ajaran_id'] ?? TahunAjaran::where('aktif', true)->value('id');
        if (! $taId) {
            return response()->json(['error' => ['code' => 'NO_ACTIVE_ACADEMIC_YEAR', 'message' => 'Tidak ada tahun ajaran yang aktif.']], 422);
        }

        $pakets = [];
        foreach ($validated['butir'] as $butir) {
            $paket = PaketSoal::with(['items.bankSoal', 'mapel'])->findOrFail((int) $butir['paket_soal_id']);
            if ($pesan = $this->pesanPaketTidakValid((int) $butir['mapel_id'], $paket)) {
                return response()->json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => ($paket->mapel?->nama ?? 'Mapel').': '.$pesan]], 422);
            }
            $pakets[] = [$butir, $paket];
        }

        $jadwalList = DB::transaction(fn () => collect($pakets)->map(fn (array $p) => $this->simpanJadwal(
            ['mapel_id' => $p[0]['mapel_id'], 'paket_soal_id' => $p[0]['paket_soal_id'], 'nama' => $validated['nama'], 'tanggal' => $validated['tanggal'], 'durasi_menit' => $validated['durasi_menit']],
            (int) $taId,
            $p[1],
        )->load(['mapel', 'paketSoal', 'tahunAjaran']))->values());

        return response()->json(['data' => $jadwalList, 'message' => $jadwalList->count().' jadwal ujian berhasil dibuat.'], 201);
    }

    private function pesanPaketTidakValid(int $mapelId, PaketSoal $paket): ?string
    {
        $items = $paket->items;

        if ((int) $paket->mapel_id !== $mapelId || $items->isEmpty()) {
            return 'Paket soal harus berisi soal dan berasal dari mapel yang dipilih.';
        }
        if ($items->contains(fn (PaketSoalItem $item): bool => $item->bankSoal === null)) {
            return 'Paket soal memuat soal yang sudah tidak tersedia.';
        }
        if ($items->contains(fn (PaketSoalItem $item): bool => (int) ($item->bankSoal?->mapel_id ?? 0) !== $mapelId)) {
            return 'Paket soal memuat soal dari mapel lain.';
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function simpanJadwal(array $data, int $taId, PaketSoal $paket): JadwalUjian
    {
        // FR-BE-42: Snapshot bobot saat jadwal dibuat!
        return JadwalUjian::create([
            'mapel_id' => $data['mapel_id'],
            'paket_soal_id' => $data['paket_soal_id'],
            'tahun_ajaran_id' => $taId,
            'nama' => $data['nama'],
            'tanggal' => $data['tanggal'],
            'durasi_menit' => $data['durasi_menit'],
            'bobot_snapshot' => BobotTipe::all()->pluck('bobot', 'tipe')->toArray(),
            'bobot_mode' => 'total_tipe',
            'soal_snapshot' => $paket->items->map(fn (PaketSoalItem $item): int => (int) $item->bank_soal_id)->all(),
            'status' => 'aktif',
        ]);
    }

    // ==========================================
    // SESI RUANG & PLOTTING (Operator & Superadmin)
    // ==========================================
    public function storeSesiRuang(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'jadwal_ujian_id' => 'required|exists:jadwal_ujian,id',
            'ruang_id' => 'required|exists:ruang,id',
            'sesi_ke' => 'required|integer|min:1',
            'jam_mulai' => 'required',
            'jam_akhir' => 'required',
            'jenis' => 'nullable|in:reguler,susulan',
            'siswa_ids' => 'required|array|min:1',
            'siswa_ids.*' => 'required|distinct|exists:siswa,id',
        ]);

        $jadwal = JadwalUjian::findOrFail($validated['jadwal_ujian_id']);
        $jumlahSiswaValid = Siswa::whereIn('id', $validated['siswa_ids'])
            ->whereHas('kelas', fn ($query) => $query->where('tahun_ajaran_id', $jadwal->tahun_ajaran_id))
            ->count();

        if ($jumlahSiswaValid !== count($validated['siswa_ids'])) {
            return response()->json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Semua peserta harus berasal dari tahun ajaran jadwal ujian.']], 422);
        }

        return DB::transaction(function () use ($validated, $request) {
            $sesi = SesiRuang::create([
                'jadwal_ujian_id' => $validated['jadwal_ujian_id'],
                'ruang_id' => $validated['ruang_id'],
                'sesi_ke' => $validated['sesi_ke'],
                'jam_mulai' => $validated['jam_mulai'],
                'jam_akhir' => $validated['jam_akhir'],
                'jenis' => $validated['jenis'] ?? 'reguler',
            ]);

            // Buat token otomatis
            app(TokenUjianService::class)->buat($sesi->load('jadwalUjian'), $request->user());

            // Pengawas ruang ini mengikuti sesi serumpun yang sudah ada, sehingga tidak perlu diisi ulang per mapel.
            $guruIds = PengawasSesi::query()
                ->whereIn('sesi_ruang_id', app(TokenUjianService::class)->sesiSerumpun($sesi)->pluck('id')->reject(fn ($id) => $id === $sesi->id))
                ->pluck('guru_id')
                ->unique();
            foreach ($guruIds as $guruId) {
                PengawasSesi::create(['sesi_ruang_id' => $sesi->id, 'guru_id' => $guruId]);
            }

            // Petakan siswa ke peserta_ujian jika diberikan
            if (! empty($validated['siswa_ids'])) {
                foreach ($validated['siswa_ids'] as $siswaId) {
                    PesertaUjian::updateOrCreate(
                        ['siswa_id' => $siswaId, 'sesi_ruang_id' => $sesi->id],
                        ['status' => 'belum_login', 'hadir' => false]
                    );
                }
            }

            return response()->json([
                'data' => $sesi->load(['ruang', 'tokenUjian', 'jadwalUjian']),
                'message' => 'Sesi ruang ujian berhasil dibuat.',
            ], 201);
        });
    }

    public function plotPengawas(Request $request, int $sesiRuangId): JsonResponse
    {
        $validated = $request->validate([
            'guru_ids' => 'required|array',
            'guru_ids.*' => 'exists:guru,id',
        ]);

        $sesi = SesiRuang::with('jadwalUjian')->findOrFail($sesiRuangId);
        // Mapel/tingkat yang diujikan bersamaan di ruang yang sama (tanggal dan jam sama) memakai pengawas yang sama,
        // sehingga pengawas cukup diisi sekali untuk semuanya.
        $serumpunIds = app(TokenUjianService::class)->sesiSerumpun($sesi)->pluck('id')->push($sesi->id)->unique()->values();

        // Seorang guru tidak boleh mengawas dua ruang pada tanggal dan jam yang bertabrakan.
        $bentrok = PengawasSesi::query()
            ->with(['guru.user:id,name', 'sesiRuang.ruang', 'sesiRuang.jadwalUjian.mapel'])
            ->whereIn('guru_id', $validated['guru_ids'])
            ->whereNotIn('sesi_ruang_id', $serumpunIds)
            ->whereHas('sesiRuang', fn ($lain) => $lain
                ->whereHas('jadwalUjian', fn ($j) => $j->whereDate('tanggal', $sesi->jadwalUjian->tanggal))
                ->where('jam_mulai', '<', $sesi->jam_akhir)
                ->where('jam_akhir', '>', $sesi->jam_mulai))
            ->first();
        if ($bentrok) {
            $lain = $bentrok->sesiRuang;

            return response()->json(['error' => [
                'code' => 'SUPERVISOR_CONFLICT',
                'message' => 'Pengawas '.($bentrok->guru?->user?->name ?? '-').' sudah bertugas di '.($lain->ruang?->nama ?? 'ruang lain')
                    .' ('.($lain->jadwalUjian?->mapel?->nama ?? '-').', '.substr((string) $lain->jam_mulai, 0, 5).'-'.substr((string) $lain->jam_akhir, 0, 5).') pada waktu yang bertabrakan.',
            ]], 422);
        }

        DB::transaction(function () use ($serumpunIds, $validated): void {
            PengawasSesi::whereIn('sesi_ruang_id', $serumpunIds)->delete();
            foreach ($serumpunIds as $id) {
                foreach (array_unique($validated['guru_ids']) as $guruId) {
                    PengawasSesi::create(['sesi_ruang_id' => $id, 'guru_id' => $guruId]);
                }
            }
        });

        $jumlah = $serumpunIds->count();

        return response()->json([
            'message' => $jumlah > 1
                ? "Pengawas berhasil diplot ke {$jumlah} sesi mapel di ruang ini."
                : 'Pengawas berhasil diplot ke sesi ini.',
            'data' => ['jumlah_sesi' => $jumlah],
        ]);
    }

    public function generateToken(Request $request, int $sesiRuangId): JsonResponse
    {
        $sesi = SesiRuang::findOrFail($sesiRuangId);

        // Token lama dinonaktifkan di semua sesi serumpun (ruang, tanggal, dan jam sama); kode barunya dipakai bersama.
        $token = app(TokenUjianService::class)->buatBaru($sesi->load('jadwalUjian'), $request->user());

        return response()->json([
            'data' => $token,
            'message' => 'Token ujian baru berhasil digenerate.',
        ]);
    }
}
