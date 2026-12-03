<?php

namespace App\Http\Controllers;

use App\Models\JadwalUjian;
use App\Models\PemetaanRuang;
use App\Models\PesertaUjian;
use App\Models\Ruang;
use App\Models\SesiRuang;
use App\Models\Siswa;
use App\Services\AuditLogService;
use App\Services\TokenUjianService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Penempatan peserta ke ruang ujian (plotting). Penempatan acak dihitung di frontend lalu dapat
 * disesuaikan manual; server selalu memvalidasi kapasitas, tahun ajaran, dan bentrok jadwal.
 */
class PenempatanController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly TokenUjianService $token,
    ) {}

    public function show(int $jadwalId): JsonResponse
    {
        $jadwal = JadwalUjian::with([
            'mapel',
            'sesiRuang' => fn ($sesi) => $sesi->orderBy('sesi_ke')->orderBy('id'),
            'sesiRuang.ruang',
            'sesiRuang.tokenUjian',
            'sesiRuang.pengawasSesi.guru.user:id,name',
            'sesiRuang.pesertaUjian.siswa.user:id,name',
            'sesiRuang.pesertaUjian.siswa.kelas:id,nama',
        ])->findOrFail($jadwalId);

        return response()->json(['data' => [
            'jadwal' => ['id' => $jadwal->id, 'nama' => $jadwal->nama, 'mapel' => $jadwal->mapel?->nama, 'tanggal' => $jadwal->tanggal?->toDateString()],
            'sesi' => $jadwal->sesiRuang->map(fn (SesiRuang $sesi): array => [
                'id' => $sesi->id,
                'ruang_id' => $sesi->ruang_id,
                'ruang' => $sesi->ruang?->nama,
                'kapasitas' => $sesi->ruang?->kapasitas,
                'terisi_lain' => $this->terisiJadwalLain($jadwal, (int) $sesi->ruang_id, substr((string) $sesi->jam_mulai, 0, 5), substr((string) $sesi->jam_akhir, 0, 5)),
                'sesi_ke' => $sesi->sesi_ke,
                'jam_mulai' => substr((string) $sesi->jam_mulai, 0, 5),
                'jam_akhir' => substr((string) $sesi->jam_akhir, 0, 5),
                'token' => $sesi->tokenUjian?->kode,
                'pengawas' => $sesi->pengawasSesi->map(fn ($p): array => ['guru_id' => $p->guru_id, 'nama' => $p->guru?->user?->name])->values(),
                'peserta' => $sesi->pesertaUjian->map(fn (PesertaUjian $p): array => [
                    'id' => $p->id,
                    'siswa_id' => $p->siswa_id,
                    'nama' => $p->siswa?->user?->name,
                    'nis' => $p->siswa?->nis,
                    'kelas' => $p->siswa?->kelas?->nama,
                    'status' => $p->status,
                ])->values(),
            ])->values(),
        ]]);
    }

    public function store(Request $request, int $jadwalId): JsonResponse
    {
        $jadwal = JadwalUjian::findOrFail($jadwalId);
        $validated = $request->validate([
            'sesi_ke' => ['required', 'integer', 'min:1', 'max:20'],
            'jam_mulai' => ['required', 'date_format:H:i'],
            'jam_akhir' => ['required', 'date_format:H:i', 'after:jam_mulai'],
            'jenis' => ['nullable', 'in:reguler,susulan'],
            'penempatan' => ['required', 'array', 'min:1'],
            'penempatan.*.ruang_id' => ['required', 'integer', 'distinct', 'exists:ruang,id'],
            'penempatan.*.siswa_ids' => ['required', 'array', 'min:1'],
            'penempatan.*.siswa_ids.*' => ['required', 'integer', 'exists:siswa,id'],
        ], [
            'jam_akhir.after' => 'Jam akhir harus setelah jam mulai.',
            'penempatan.*.ruang_id.distinct' => 'Satu ruang tidak boleh dipilih dua kali.',
        ]);

        $semuaSiswa = collect($validated['penempatan'])->flatMap(fn (array $baris): array => $baris['siswa_ids']);
        if ($semuaSiswa->count() !== $semuaSiswa->unique()->count()) {
            return $this->error('VALIDATION_ERROR', 'Seorang siswa tidak boleh ditempatkan di dua ruang.', 422);
        }

        $ruangMap = Ruang::whereIn('id', collect($validated['penempatan'])->pluck('ruang_id'))->get()->keyBy('id');
        foreach ($validated['penempatan'] as $baris) {
            $ruang = $ruangMap[$baris['ruang_id']];
            $terisiLain = $this->terisiJadwalLain($jadwal, $ruang->id, $validated['jam_mulai'], $validated['jam_akhir']);
            if (count($baris['siswa_ids']) + $terisiLain > $ruang->kapasitas) {
                $info = $terisiLain > 0 ? " (sudah terisi {$terisiLain} siswa dari ujian lain pada jam yang sama)" : '';

                return $this->error('CAPACITY_EXCEEDED', "Ruang {$ruang->nama} berkapasitas {$ruang->kapasitas} tetapi diisi ".(count($baris['siswa_ids']) + $terisiLain)." siswa{$info}.", 422);
            }
        }

        $siswaValid = Siswa::whereIn('id', $semuaSiswa)
            ->whereHas('kelas', fn ($kelas) => $kelas->where('tahun_ajaran_id', $jadwal->tahun_ajaran_id))
            ->count();
        if ($siswaValid !== $semuaSiswa->count()) {
            return $this->error('VALIDATION_ERROR', 'Semua peserta harus berasal dari tahun ajaran jadwal ujian.', 422);
        }

        $tingkatMapel = $jadwal->mapel?->tingkat;
        if ($tingkatMapel) {
            $salahTingkat = Siswa::whereIn('id', $semuaSiswa)
                ->whereHas('kelas', fn ($kelas) => $kelas->where('tingkat', '!=', $tingkatMapel))
                ->count();
            if ($salahTingkat > 0) {
                return $this->error('VALIDATION_ERROR', "{$salahTingkat} siswa bukan dari kelas {$tingkatMapel}, sedangkan {$jadwal->mapel->nama} khusus kelas {$tingkatMapel}.", 422);
            }
        }

        $sudahDitempatkan = PesertaUjian::whereIn('siswa_id', $semuaSiswa)
            ->whereHas('sesiRuang', fn ($sesi) => $sesi->where('jadwal_ujian_id', $jadwal->id))
            ->count();
        if ($sudahDitempatkan > 0) {
            return $this->error('ALREADY_PLACED', "{$sudahDitempatkan} siswa sudah ditempatkan pada jadwal ini. Reset penempatan terlebih dahulu bila ingin mengatur ulang.", 422);
        }

        $bentrokSiswa = $this->siswaBentrok($jadwal, $semuaSiswa->all(), $validated['jam_mulai'], $validated['jam_akhir']);
        if ($bentrokSiswa > 0) {
            return $this->error('SCHEDULE_CONFLICT', "{$bentrokSiswa} siswa sudah punya ujian lain yang waktunya bertabrakan pada tanggal yang sama.", 422);
        }

        foreach ($validated['penempatan'] as $baris) {
            $ruang = $ruangMap[$baris['ruang_id']];
            $sesiAda = SesiRuang::where('jadwal_ujian_id', $jadwal->id)
                ->where('ruang_id', $ruang->id)
                ->where('sesi_ke', $validated['sesi_ke'])
                ->exists();
            if (! $sesiAda && $this->ruangBentrok($jadwal, $ruang->id, $validated['jam_mulai'], $validated['jam_akhir'])) {
                return $this->error('ROOM_CONFLICT', "Ruang {$ruang->nama} sudah dipakai ujian lain pada jam yang bertabrakan.", 422);
            }
        }

        $hasil = DB::transaction(function () use ($validated, $jadwal, $request): array {
            $ringkasan = [];
            foreach ($validated['penempatan'] as $baris) {
                $sesi = SesiRuang::firstOrCreate(
                    ['jadwal_ujian_id' => $jadwal->id, 'ruang_id' => $baris['ruang_id'], 'sesi_ke' => $validated['sesi_ke']],
                    ['jam_mulai' => $validated['jam_mulai'], 'jam_akhir' => $validated['jam_akhir'], 'jenis' => $validated['jenis'] ?? 'reguler'],
                );
                if ($sesi->wasRecentlyCreated) {
                    $this->token->buat($sesi, $request->user());
                }
                foreach ($baris['siswa_ids'] as $siswaId) {
                    PesertaUjian::create(['siswa_id' => $siswaId, 'sesi_ruang_id' => $sesi->id, 'status' => 'belum_login', 'hadir' => false]);
                }
                $ringkasan[] = ['sesi_ruang_id' => $sesi->id, 'ruang_id' => (int) $baris['ruang_id'], 'jumlah_peserta' => count($baris['siswa_ids'])];
            }

            $this->auditLog->record($request->user(), 'jadwal.penempatan_dibuat', 'jadwal_ujian', $jadwal->id, [
                'sesi_ke' => $validated['sesi_ke'],
                'ruang' => count($ringkasan),
                'peserta' => collect($ringkasan)->sum('jumlah_peserta'),
            ], $request);

            return $ringkasan;
        });

        return response()->json(['message' => 'Penempatan peserta berhasil disimpan.', 'data' => $hasil], 201);
    }

    /**
     * Tambahkan siswa yang baru dibuat/dipetakan setelah penempatan jadwal ini disimpan ke sesi ruangnya yang sudah ada.
     * Hanya siswa dari kelas yang sudah ikut jadwal ini; ruang mengikuti pemetaan ruangan. Penempatan yang sudah ada
     * tidak diubah. Siswa yang tidak bisa ditambahkan dilaporkan beserta alasannya.
     */
    public function sinkron(Request $request, int $jadwalId): JsonResponse
    {
        $jadwal = JadwalUjian::findOrFail($jadwalId);
        $sesiList = SesiRuang::where('jadwal_ujian_id', $jadwal->id)->withCount('pesertaUjian')->orderBy('sesi_ke')->orderBy('id')->get();
        if ($sesiList->isEmpty()) {
            return $this->error('NO_PLACEMENT', 'Jadwal ini belum memiliki penempatan. Buat penempatan terlebih dahulu.', 422);
        }

        $pesertaJadwal = PesertaUjian::whereIn('sesi_ruang_id', $sesiList->pluck('id'));
        $kelasIds = Siswa::whereIn('id', (clone $pesertaJadwal)->select('siswa_id'))->pluck('kelas_id')->unique();
        $kandidat = Siswa::with('user:id,name')
            ->whereIn('kelas_id', $kelasIds)
            ->whereNotIn('id', (clone $pesertaJadwal)->select('siswa_id'))
            ->orderBy('kelas_id')->orderBy('id')
            ->get();
        $pemetaan = PemetaanRuang::where('tahun_ajaran_id', $jadwal->tahun_ajaran_id)
            ->whereIn('siswa_id', $kandidat->pluck('id'))
            ->pluck('ruang_id', 'siswa_id');
        $ruangMap = Ruang::whereIn('id', $pemetaan->values()->unique())->get()->keyBy('id');

        $ditambahkan = 0;
        $dilewati = [];
        DB::transaction(function () use ($kandidat, $pemetaan, $ruangMap, $sesiList, $jadwal, $request, &$ditambahkan, &$dilewati): void {
            $terisi = $sesiList->pluck('peserta_ujian_count', 'id')->map(fn ($n): int => (int) $n)->all();
            foreach ($kandidat as $siswa) {
                $nama = $siswa->user?->name ?? $siswa->nis;
                $ruangId = $pemetaan[$siswa->id] ?? null;
                if ($ruangId === null) {
                    $dilewati[] = ['nama' => $nama, 'alasan' => 'Belum dipetakan ke ruang (atur di Master Data > Pemetaan Ruangan)'];

                    continue;
                }
                $ruang = $ruangMap[$ruangId];
                $sesiRuang = $sesiList->where('ruang_id', $ruangId);
                if ($sesiRuang->isEmpty()) {
                    $dilewati[] = ['nama' => $nama, 'alasan' => "{$ruang->nama} tidak memiliki sesi pada jadwal ini"];

                    continue;
                }

                $sesi = $sesiRuang->first(function (SesiRuang $s) use ($terisi, $jadwal, $ruang): bool {
                    $lain = $this->terisiJadwalLain($jadwal, (int) $s->ruang_id, substr((string) $s->jam_mulai, 0, 5), substr((string) $s->jam_akhir, 0, 5));

                    return $ruang->kapasitas >= $terisi[$s->id] + $lain + 1;
                });
                if (! $sesi) {
                    $dilewati[] = ['nama' => $nama, 'alasan' => "{$ruang->nama} sudah penuh"];

                    continue;
                }
                if ($this->siswaBentrok($jadwal, [$siswa->id], substr((string) $sesi->jam_mulai, 0, 5), substr((string) $sesi->jam_akhir, 0, 5)) > 0) {
                    $dilewati[] = ['nama' => $nama, 'alasan' => 'Sudah punya ujian lain yang waktunya bertabrakan'];

                    continue;
                }

                PesertaUjian::create(['siswa_id' => $siswa->id, 'sesi_ruang_id' => $sesi->id, 'status' => 'belum_login', 'hadir' => false]);
                $terisi[$sesi->id]++;
                $ditambahkan++;
            }

            if ($ditambahkan > 0) {
                $this->auditLog->record($request->user(), 'jadwal.penempatan_disinkronkan', 'jadwal_ujian', $jadwal->id, ['ditambahkan' => $ditambahkan], $request);
            }
        });

        return response()->json([
            'message' => $ditambahkan > 0 ? "{$ditambahkan} siswa ditambahkan ke sesi yang sudah ada." : 'Tidak ada siswa baru yang dapat ditambahkan.',
            'data' => ['ditambahkan' => $ditambahkan, 'dilewati' => $dilewati],
        ]);
    }

    public function destroy(Request $request, int $jadwalId): JsonResponse
    {
        $jadwal = JadwalUjian::findOrFail($jadwalId);
        $sesiIds = SesiRuang::where('jadwal_ujian_id', $jadwal->id)->pluck('id');

        $sudahMulai = PesertaUjian::whereIn('sesi_ruang_id', $sesiIds)
            ->where(fn ($q) => $q->where('status', '!=', 'belum_login')->orWhere('hadir', true))
            ->exists();
        if ($sudahMulai) {
            return $this->error('IN_USE', 'Penempatan tidak dapat direset karena ujian sudah berjalan atau kehadiran sudah dicatat.', 422);
        }

        DB::transaction(function () use ($jadwal, $sesiIds, $request): void {
            PesertaUjian::whereIn('sesi_ruang_id', $sesiIds)->delete();
            SesiRuang::whereIn('id', $sesiIds)->delete();
            $this->auditLog->record($request->user(), 'jadwal.penempatan_direset', 'jadwal_ujian', $jadwal->id, ['sesi' => $sesiIds->count()], $request);
        });

        return response()->json(['message' => 'Penempatan peserta dan sesi ruang direset.']);
    }

    /**
     * Ringkasan data yang ikut terhapus bila jadwal dihapus, untuk ditampilkan sebelum konfirmasi.
     */
    public function dampakHapusJadwal(int $jadwalId): JsonResponse
    {
        $jadwal = JadwalUjian::findOrFail($jadwalId);
        $sesiIds = SesiRuang::where('jadwal_ujian_id', $jadwal->id)->pluck('id');
        $pesertaIds = PesertaUjian::whereIn('sesi_ruang_id', $sesiIds)->pluck('id');

        return response()->json(['data' => [
            'sesi' => $sesiIds->count(),
            'peserta' => $pesertaIds->count(),
            'sudah_berjalan' => PesertaUjian::whereIn('sesi_ruang_id', $sesiIds)
                ->where(fn ($q) => $q->where('status', '!=', 'belum_login')->orWhere('hadir', true))
                ->exists(),
            'jawaban' => DB::table('jawaban_siswa')->whereIn('peserta_ujian_id', $pesertaIds)->count(),
            'nilai' => DB::table('nilai')->whereIn('peserta_ujian_id', $pesertaIds)->count(),
            'berita_acara' => DB::table('berita_acara')->whereIn('sesi_ruang_id', $sesiIds)->count(),
        ]]);
    }

    /**
     * Hapus jadwal beserta sesi ruang dan penempatannya. Bila ujian sudah berjalan (ada peserta hadir/mulai),
     * penghapusan hanya dilakukan dengan `paksa=1`: jawaban, nilai, token, dan berita acara ikut terhapus permanen.
     */
    public function destroyJadwal(Request $request, int $jadwalId): JsonResponse
    {
        $jadwal = JadwalUjian::findOrFail($jadwalId);
        $sesiIds = SesiRuang::where('jadwal_ujian_id', $jadwal->id)->pluck('id');
        $paksa = $request->boolean('paksa');

        $sudahBerjalan = PesertaUjian::whereIn('sesi_ruang_id', $sesiIds)
            ->where(fn ($q) => $q->where('status', '!=', 'belum_login')->orWhere('hadir', true))
            ->exists();
        if ($sudahBerjalan && ! $paksa) {
            return $this->error('IN_USE', 'Ujian sudah berjalan atau kehadiran sudah dicatat. Gunakan hapus paksa bila data tersebut memang ingin dibuang.', 422);
        }

        DB::transaction(function () use ($jadwal, $sesiIds, $request, $paksa, $sudahBerjalan): void {
            $this->auditLog->record($request->user(), 'jadwal.dihapus', 'jadwal_ujian', $jadwal->id, ['nama' => $jadwal->nama, 'sesi' => $sesiIds->count(), 'paksa' => $paksa && $sudahBerjalan], $request);
            // Berita acara menahan penghapusan sesi (restrict): dibuang lebih dulu. Sisanya ikut terhapus lewat cascade basis data.
            DB::table('berita_acara')->whereIn('sesi_ruang_id', $sesiIds)->delete();
            $jadwal->forceDelete();
        });

        return response()->json(['message' => 'Jadwal ujian berhasil dihapus.']);
    }

    /**
     * Jumlah siswa yang sudah punya ujian lain bertabrakan waktu pada tanggal yang sama.
     *
     * @param  array<int, int>  $siswaIds
     */
    private function siswaBentrok(JadwalUjian $jadwal, array $siswaIds, string $mulai, string $akhir): int
    {
        return PesertaUjian::whereIn('siswa_id', $siswaIds)
            ->whereHas('sesiRuang', fn ($sesi) => $this->overlap($sesi, $jadwal, $mulai, $akhir))
            ->distinct()
            ->count('siswa_id');
    }

    /**
     * Ruang boleh dipakai bersama beberapa ujian (kelas/mapel berbeda) bila jamnya persis sama.
     * Bentrok hanya bila jamnya tumpang tindih tetapi tidak sama persis.
     */
    private function ruangBentrok(JadwalUjian $jadwal, int $ruangId, string $mulai, string $akhir): bool
    {
        return SesiRuang::where('ruang_id', $ruangId)
            ->where(fn ($sesi) => $this->overlap($sesi, $jadwal, $mulai, $akhir))
            ->where(fn ($sesi) => $sesi->where('jam_mulai', '!=', $mulai.':00')->orWhere('jam_akhir', '!=', $akhir.':00'))
            ->exists();
    }

    /** Jumlah siswa dari ujian lain yang berbagi ruang dan jam yang sama persis. */
    private function terisiJadwalLain(JadwalUjian $jadwal, int $ruangId, string $mulai, string $akhir): int
    {
        return PesertaUjian::whereHas('sesiRuang', fn ($sesi) => $sesi
            ->where('ruang_id', $ruangId)
            ->where('jadwal_ujian_id', '!=', $jadwal->id)
            ->whereHas('jadwalUjian', fn ($j) => $j->whereDate('tanggal', $jadwal->tanggal))
            ->where('jam_mulai', $mulai.':00')
            ->where('jam_akhir', $akhir.':00'))
            ->count();
    }

    private function overlap($query, JadwalUjian $jadwal, string $mulai, string $akhir)
    {
        return $query->where('jadwal_ujian_id', '!=', $jadwal->id)
            ->whereHas('jadwalUjian', fn ($j) => $j->whereDate('tanggal', $jadwal->tanggal))
            ->where('jam_mulai', '<', $akhir.':00')
            ->where('jam_akhir', '>', $mulai.':00');
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
