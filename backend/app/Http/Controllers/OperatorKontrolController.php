<?php

namespace App\Http\Controllers;

use App\Events\ForceLogout;
use App\Events\PesertaStatusChanged;
use App\Events\UjianDimulai;
use App\Models\BankSoal;
use App\Models\DeviceSession;
use App\Models\JadwalUjian;
use App\Models\PesertaUjian;
use App\Models\SesiRuang;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OtorisasiCbtService;
use App\Services\PengerjaanUjianService;
use App\Services\TokenUjianService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class OperatorKontrolController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly OtorisasiCbtService $otorisasi,
    ) {}

    /**
     * Ambil data sesi ruang beserta daftar peserta dan statusnya.
     */
    public function getPeserta(Request $request, int $sesiRuangId): JsonResponse
    {
        $this->ensureBolehKelolaKehadiran($request, $sesiRuangId);

        $sesi = SesiRuang::with([
            'ruang',
            'jadwalUjian.mapel',
            'tokenUjian',
        ])->findOrFail($sesiRuangId);

        // Mapel/tingkat yang diujikan bersamaan di ruang ini (ruang, tanggal, jam sama) dikelola dalam satu daftar.
        $serumpun = $this->sesiSerumpunBoleh($request, $sesi);
        $peserta = PesertaUjian::query()
            ->with(['siswa.kelas', 'siswa.user', 'sesiRuang.jadwalUjian.mapel'])
            ->whereIn('sesi_ruang_id', $serumpun->pluck('id'))
            ->orderBy('sesi_ruang_id')->orderBy('id')
            ->get()
            ->each(function (PesertaUjian $p): void {
                $p->setAttribute('mapel_nama', $p->sesiRuang?->jadwalUjian?->mapel?->nama);
                $p->setAttribute('jadwal_nama', $p->sesiRuang?->jadwalUjian?->nama);
                $p->unsetRelation('sesiRuang');
            });
        $sesi->setRelation('pesertaUjian', $peserta);
        $sesi->setAttribute('sesi_serumpun_ids', $serumpun->pluck('id')->all());
        $sesi->setAttribute('mapel_gabungan', $serumpun->map(fn (SesiRuang $s): ?string => $s->jadwalUjian?->mapel?->nama)->filter()->unique()->values()->implode(', '));

        return response()->json(['data' => $sesi]);
    }

    /**
     * Sesi serumpun (ruang, tanggal, jam sama) yang boleh dikelola pengguna; sesi yang diminta selalu ikut.
     *
     * @return Collection<int, SesiRuang>
     */
    private function sesiSerumpunBoleh(Request $request, SesiRuang $sesi): Collection
    {
        $sesi->loadMissing('jadwalUjian.mapel');

        return app(TokenUjianService::class)->sesiSerumpun($sesi)
            ->filter(fn (SesiRuang $lain): bool => $lain->id === $sesi->id || $this->otorisasi->bolehAwasiSesi($request->user(), $lain->id))
            ->each(fn (SesiRuang $lain) => $lain->loadMissing('jadwalUjian.mapel'))
            ->values();
    }

    /**
     * Verifikasi kehadiran peserta ujian: Operator, Superadmin, atau Guru yang ditugaskan mengawasi sesi ini.
     */
    public function setKehadiran(Request $request, int $sesiRuangId): JsonResponse
    {
        $this->ensureBolehKelolaKehadiran($request, $sesiRuangId);

        $validated = $request->validate([
            'kehadiran' => 'required|array',
            'kehadiran.*.peserta_id' => 'required|distinct|exists:peserta_ujian,id',
            'kehadiran.*.hadir' => 'required|boolean',
        ]);

        $pesertaIds = collect($validated['kehadiran'])->pluck('peserta_id')->unique();
        $sesiIzin = $this->sesiSerumpunBoleh($request, SesiRuang::with('jadwalUjian')->findOrFail($sesiRuangId))->pluck('id');
        $jumlahPesertaSesi = PesertaUjian::whereIn('sesi_ruang_id', $sesiIzin)
            ->whereIn('id', $pesertaIds)
            ->count();

        if ($jumlahPesertaSesi !== $pesertaIds->count()) {
            return response()->json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Daftar kehadiran memuat peserta dari sesi lain.']], 422);
        }

        DB::transaction(function () use ($validated, $sesiRuangId, $request, $pesertaIds, $sesiIzin): void {
            foreach ($validated['kehadiran'] as $item) {
                PesertaUjian::where('id', $item['peserta_id'])
                    ->whereIn('sesi_ruang_id', $sesiIzin)
                    ->update(['hadir' => $item['hadir']]);
            }
            $this->auditLog->record(
                $request->user(),
                'sesi.kehadiran_diperbarui',
                'sesi_ruang',
                $sesiRuangId,
                ['peserta_diperbarui' => $pesertaIds->count()],
                $request,
            );
        });

        return response()->json(['message' => 'Status kehadiran peserta berhasil diperbarui.']);
    }

    /**
     * Mulai ujian untuk seluruh peserta terverifikasi di sesi ruang ini (Hanya Operator & Superadmin).
     */
    public function mulaiSesi(Request $request, int $sesiRuangId): JsonResponse
    {
        $this->ensureOperatorOrSuperadmin($request);

        $sesiUtama = SesiRuang::with('jadwalUjian')->findOrFail($sesiRuangId);
        $daftarSesi = $request->boolean('semua_serumpun')
            ? app(TokenUjianService::class)->sesiSerumpun($sesiUtama)->sortBy('id')->values()
            : collect([$sesiUtama]);

        $now = Carbon::now();
        $dimulai = [];
        $pesanGalat = null;
        $belumMasuk = 0;
        $menungguVerifikasi = 0;
        $waktuSelesaiTerakhir = null;

        foreach ($daftarSesi as $item) {
            $sesi = SesiRuang::with(['jadwalUjian.paketSoal.items.bankSoal.opsiSoal', 'pesertaUjian'])->findOrFail($item->id);
            $jadwal = $sesi->jadwalUjian;
            $soalIds = $jadwal->soal_snapshot ?? $jadwal->paketSoal->items->pluck('bank_soal_id')->all();
            $soalCollection = BankSoal::with('opsiSoal')->whereIn('id', $soalIds)->get();
            if ($soalCollection->isEmpty()) {
                $pesanGalat ??= ['EMPTY_EXAM', 'Paket soal tidak memiliki butir soal.'];

                continue;
            }

            $waktuSelesai = $this->waktuSelesaiSesi($sesi, $jadwal, $now);
            if ($waktuSelesai->lessThanOrEqualTo($now)) {
                $pesanGalat ??= ['TIME_UP', 'Batas waktu sesi ujian telah lewat.'];

                continue;
            }

            $semua = $sesi->pesertaUjian;
            if ($semua->where('status', 'menunggu')->where('hadir', true)->count() === 0) {
                $menungguVerifikasi += $semua->where('status', 'menunggu')->where('hadir', false)->count();
                $belumMasuk += $semua->where('status', 'belum_login')->count();

                continue;
            }

            $peserta = $this->mulaiPesertaSiapDiSesi($sesi, $soalCollection, $now, $waktuSelesai, $request, 'ujian.mulai_sesi');
            $dimulai[$sesi->id] = $peserta;
            $waktuSelesaiTerakhir = $waktuSelesai;
        }

        $total = array_sum(array_map('count', $dimulai));
        if ($total === 0) {
            if ($pesanGalat !== null) {
                return response()->json(['error' => ['code' => $pesanGalat[0], 'message' => $pesanGalat[1]]], 422);
            }
            $petunjuk = $menungguVerifikasi > 0
                ? "{$menungguVerifikasi} siswa sudah di ruang tunggu tetapi kehadirannya belum diverifikasi: centang Hadir lalu klik Simpan Status Presensi."
                : ($belumMasuk > 0 ? "{$belumMasuk} siswa belum masuk ruang tunggu (belum memasukkan token)." : 'Belum ada siswa yang dapat dimulai.');

            return response()->json(['error' => [
                'code' => 'NO_PARTICIPANT_READY',
                'message' => 'Belum ada siswa yang siap dimulai (harus hadir dan berada di ruang tunggu). '.$petunjuk,
            ]], 422);
        }

        foreach ($dimulai as $id => $peserta) {
            $this->siarkanPesertaDimulai($id, $peserta);
        }

        return response()->json([
            'message' => "Ujian berhasil dimulai untuk {$total} peserta.",
            'waktu_mulai' => $now->toIso8601String(),
            'waktu_selesai' => $waktuSelesaiTerakhir?->toIso8601String(),
        ]);
    }

    /**
     * Kesiapan tiap ruang pada sebuah jadwal untuk dialog "Mulai Serentak" (Hanya Operator & Superadmin).
     */
    public function kesiapanSerentak(Request $request, int $jadwalId): JsonResponse
    {
        $this->ensureOperatorOrSuperadmin($request);
        $jadwal = JadwalUjian::findOrFail($jadwalId);

        $sesiIds = $this->sesiSerentak($jadwal)->pluck('id');
        $ruang = SesiRuang::query()
            ->with(['ruang', 'jadwalUjian.mapel'])
            ->whereIn('id', $sesiIds)
            ->withCount([
                'pesertaUjian as total',
                'pesertaUjian as siap' => fn ($q) => $q->where('status', 'menunggu')->where('hadir', true),
                'pesertaUjian as perlu_verifikasi' => fn ($q) => $q->where('status', 'menunggu')->where('hadir', false),
                'pesertaUjian as belum_masuk' => fn ($q) => $q->where('status', 'belum_login'),
                'pesertaUjian as sedang_mengerjakan' => fn ($q) => $q->whereIn('status', ['mengerjakan', 'terkunci', 'selesai']),
            ])
            ->orderBy('sesi_ke')->orderBy('jam_mulai')->orderBy('id')
            ->get();
        $namaJadwal = $ruang->map(fn (SesiRuang $s): ?string => $s->jadwalUjian?->nama)->filter()->unique()->values();
        $ruang = $ruang->map(fn (SesiRuang $sesi): array => [
            'sesi_id' => $sesi->id,
            'ruang' => $sesi->ruang?->nama,
            'mapel' => $sesi->jadwalUjian?->mapel?->nama,
            'sesi_ke' => $sesi->sesi_ke,
            'total' => (int) $sesi->total,
            'siap' => (int) $sesi->siap,
            'perlu_verifikasi' => (int) $sesi->perlu_verifikasi,
            'belum_masuk' => (int) $sesi->belum_masuk,
            'sedang_mengerjakan' => (int) $sesi->sedang_mengerjakan,
        ])->values();

        return response()->json(['data' => [
            'jadwal' => $namaJadwal->implode(', ') ?: $jadwal->nama,
            'ruang' => $ruang,
            'total_siap' => $ruang->sum('siap'),
        ]]);
    }

    /**
     * Reset sesi login semua siswa yang belum selesai pada sebuah jadwal beserta jadwal serumpunnya (semua ruang dan mapel sekaligus). Seperti reset per siswa,
     * hanya memutus sesi perangkat; status kunci, jawaban, dan waktu ujian tidak berubah (Hanya Operator & Superadmin).
     */
    public function resetLoginSerentak(Request $request, int $jadwalId): JsonResponse
    {
        $this->ensureOperatorOrSuperadmin($request);
        $jadwal = JadwalUjian::findOrFail($jadwalId);

        $peserta = PesertaUjian::query()
            ->with('siswa:id,user_id')
            ->whereIn('sesi_ruang_id', $this->sesiSerentak($jadwal)->pluck('id'))
            ->whereIn('status', ['belum_login', 'menunggu', 'mengerjakan', 'terkunci'])
            ->get(['id', 'siswa_id']);
        $userIds = $peserta->map(fn (PesertaUjian $p) => $p->siswa?->user_id)->filter()->unique()->values();

        if ($userIds->isEmpty()) {
            return response()->json(['error' => [
                'code' => 'NO_PARTICIPANT',
                'message' => 'Tidak ada siswa yang perlu direset pada jadwal ini.',
            ]], 422);
        }

        DB::transaction(function () use ($userIds, $jadwal, $request): void {
            PersonalAccessToken::query()
                ->where('tokenable_type', (new User)->getMorphClass())
                ->whereIn('tokenable_id', $userIds)
                ->delete();
            DeviceSession::query()->whereIn('user_id', $userIds)->where('aktif', true)->update(['aktif' => false]);
            $this->auditLog->record($request->user(), 'auth.reset_login_serentak', 'jadwal_ujian', $jadwal->id, [
                'jumlah_siswa' => $userIds->count(),
            ], $request);
        });
        foreach ($peserta as $item) {
            event(new ForceLogout($item->id));
        }

        return response()->json([
            'message' => "Login {$userIds->count()} siswa berhasil direset.",
            'data' => ['jumlah' => $userIds->count()],
        ]);
    }

    /**
     * Mulai ujian serentak di semua ruang pada sebuah jadwal dengan satu waktu mulai yang sama. Hanya siswa yang
     * hadir dan berada di ruang tunggu yang dimulai; ruang tanpa siswa siap dilewati (Hanya Operator & Superadmin).
     */
    public function mulaiSerentak(Request $request, int $jadwalId): JsonResponse
    {
        $this->ensureOperatorOrSuperadmin($request);

        $jadwal = JadwalUjian::with('paketSoal.items')->findOrFail($jadwalId);
        if ($this->soalJadwal($jadwal)->isEmpty()) {
            return response()->json(['error' => ['code' => 'EMPTY_EXAM', 'message' => 'Paket soal tidak memiliki butir soal.']], 422);
        }

        $now = Carbon::now();
        // Semua ruang dan semua mapel yang serumpun (tanggal dan jam sama) ikut dimulai dengan satu klik.
        $sesiList = $this->sesiSerentak($jadwal)->load(['ruang', 'jadwalUjian.paketSoal.items'])
            ->sortBy([['sesi_ke', 'asc'], ['jam_mulai', 'asc'], ['id', 'asc']])->values();

        $ringkasan = [];
        $dimulai = [];
        $soalPerJadwal = [];
        foreach ($sesiList as $sesi) {
            $jadwalSesi = $sesi->jadwalUjian;
            $soalCollection = $soalPerJadwal[$jadwalSesi->id] ??= $this->soalJadwal($jadwalSesi);
            if ($soalCollection->isEmpty()) {
                $ringkasan[] = ['sesi_id' => $sesi->id, 'ruang' => $sesi->ruang?->nama, 'dimulai' => 0, 'catatan' => 'Paket soal kosong'];

                continue;
            }
            $waktuSelesai = $this->waktuSelesaiSesi($sesi, $jadwalSesi, $now);
            if ($waktuSelesai->lessThanOrEqualTo($now)) {
                $ringkasan[] = ['sesi_id' => $sesi->id, 'ruang' => $sesi->ruang?->nama, 'dimulai' => 0, 'catatan' => 'Batas waktu sesi telah lewat'];

                continue;
            }
            $peserta = $this->mulaiPesertaSiapDiSesi($sesi, $soalCollection, $now, $waktuSelesai, $request, 'ujian.mulai_sesi');
            $dimulai[$sesi->id] = $peserta;
            $ringkasan[] = ['sesi_id' => $sesi->id, 'ruang' => $sesi->ruang?->nama, 'dimulai' => count($peserta), 'catatan' => null];
        }

        $total = array_sum(array_map('count', $dimulai));
        if ($total === 0) {
            return response()->json(['error' => [
                'code' => 'NO_PARTICIPANT_READY',
                'message' => 'Belum ada siswa yang siap dimulai di ruang mana pun (harus hadir dan berada di ruang tunggu).',
            ]], 422);
        }

        $this->auditLog->record($request->user(), 'ujian.mulai_serentak', 'jadwal_ujian', $jadwal->id, [
            'peserta_dimulai' => $total,
            'ruang_dimulai' => count(array_filter($dimulai)),
        ], $request);
        foreach ($dimulai as $sesiId => $peserta) {
            $this->siarkanPesertaDimulai($sesiId, $peserta);
        }

        return response()->json([
            'message' => "Ujian dimulai serentak untuk {$total} peserta di ".count(array_filter($dimulai)).' ruang.',
            'waktu_mulai' => $now->toIso8601String(),
            'data' => $ringkasan,
        ]);
    }

    /**
     * @return Collection<int, BankSoal>
     */
    private function soalJadwal(JadwalUjian $jadwal): Collection
    {
        $jadwal->loadMissing('paketSoal.items');
        $soalIds = $jadwal->soal_snapshot ?? $jadwal->paketSoal->items->pluck('bank_soal_id')->all();

        return BankSoal::with('opsiSoal')->whereIn('id', $soalIds)->get();
    }

    /**
     * Semua sesi yang ikut "Mulai Serentak" sebuah jadwal: sesinya sendiri ditambah sesi jadwal lain yang serumpun
     * (tanggal dan jam mulai/akhir sama), sehingga satu klik mencakup semua ruang dan mapel pada jam itu.
     *
     * @return Collection<int, SesiRuang>
     */
    private function sesiSerentak(JadwalUjian $jadwal): Collection
    {
        $hasil = SesiRuang::query()->where('jadwal_ujian_id', $jadwal->id)->get();
        $tanggal = $jadwal->tanggal;
        if ($tanggal) {
            foreach ($hasil->unique(fn (SesiRuang $s): string => $s->jam_mulai.'|'.$s->jam_akhir) as $acuan) {
                $hasil = $hasil->concat(
                    SesiRuang::query()
                        ->where('jam_mulai', $acuan->jam_mulai)
                        ->where('jam_akhir', $acuan->jam_akhir)
                        ->whereHas('jadwalUjian', fn ($q) => $q->whereDate('tanggal', $tanggal))
                        ->get()
                );
            }
        }

        return $hasil->unique('id')->values();
    }

    /**
     * Mulai semua peserta yang hadir dan berada di ruang tunggu pada satu sesi.
     *
     * @return array<int, array{id: int, waktu_selesai: ?string}>
     */
    private function mulaiPesertaSiapDiSesi(SesiRuang $sesi, $soalCollection, Carbon $now, Carbon $waktuSelesai, Request $request, string $aksiAudit): array
    {
        $dimulai = [];

        DB::transaction(function () use ($sesi, $soalCollection, $now, $waktuSelesai, $request, $aksiAudit, &$dimulai): void {
            $pesertaList = PesertaUjian::query()
                ->where('sesi_ruang_id', $sesi->id)
                ->where('status', 'menunggu')
                ->where('hadir', true)
                ->lockForUpdate()
                ->get();

            foreach ($pesertaList as $peserta) {
                $this->inisialisasiPengerjaanPeserta($peserta, $soalCollection, $now, $waktuSelesai);
                $dimulai[] = ['id' => $peserta->id, 'waktu_selesai' => $peserta->waktu_selesai?->toIso8601String()];
            }
            if ($dimulai !== [] && $aksiAudit === 'ujian.mulai_sesi') {
                $this->auditLog->record($request->user(), $aksiAudit, 'sesi_ruang', $sesi->id, ['peserta_dimulai' => count($dimulai)], $request);
            }
        });

        return $dimulai;
    }

    /**
     * @param  array<int, array{id: int, waktu_selesai: ?string}>  $dimulai
     */
    private function siarkanPesertaDimulai(int $sesiId, array $dimulai): void
    {
        foreach ($dimulai as $item) {
            event(new PesertaStatusChanged($item['id'], $sesiId, 'mengerjakan'));
            if ($item['waktu_selesai']) {
                event(new UjianDimulai($item['id'], $item['waktu_selesai']));
            }
        }
    }

    /**
     * Mulai ujian perorangan (untuk siswa terlambat) (Hanya Operator & Superadmin).
     */
    public function mulaiPeserta(Request $request, int $pesertaId): JsonResponse
    {
        $this->ensureOperatorOrSuperadmin($request);

        $peserta = PesertaUjian::with(['sesiRuang.jadwalUjian.paketSoal.items.bankSoal.opsiSoal'])->findOrFail($pesertaId);
        $sesi = $peserta->sesiRuang;
        $jadwal = $sesi->jadwalUjian;

        $soalIds = $jadwal->soal_snapshot ?? $jadwal->paketSoal->items->pluck('bank_soal_id')->all();
        $soalCollection = BankSoal::with('opsiSoal')->whereIn('id', $soalIds)->get();
        if ($soalCollection->isEmpty()) {
            return response()->json(['error' => ['code' => 'EMPTY_EXAM', 'message' => 'Paket soal tidak memiliki butir soal.']], 422);
        }

        $now = Carbon::now();
        $waktuSelesai = $this->waktuSelesaiSesi($sesi, $jadwal, $now);
        if ($waktuSelesai->lessThanOrEqualTo($now)) {
            return response()->json(['error' => ['code' => 'TIME_UP', 'message' => 'Batas waktu sesi ujian telah lewat.']], 422);
        }

        DB::transaction(function () use ($pesertaId, $soalCollection, $now, $waktuSelesai, $request): void {
            $peserta = PesertaUjian::query()->whereKey($pesertaId)->lockForUpdate()->firstOrFail();
            if ($peserta->status !== 'menunggu' || ! $peserta->hadir) {
                abort(response()->json([
                    'error' => ['code' => 'INVALID_STATE', 'message' => 'Peserta harus diverifikasi hadir sebelum ujian dimulai.'],
                ], 422));
            }

            $this->inisialisasiPengerjaanPeserta($peserta, $soalCollection, $now, $waktuSelesai);
            $this->auditLog->record(
                $request->user(),
                'ujian.mulai_peserta',
                'peserta_ujian',
                $peserta->id,
                [],
                $request,
            );
        });

        $startedPeserta = $peserta->fresh();
        event(new PesertaStatusChanged($peserta->id, $sesi->id, 'mengerjakan'));
        if ($startedPeserta?->waktu_selesai) {
            event(new UjianDimulai($peserta->id, $startedPeserta->waktu_selesai->toIso8601String()));
        }

        return response()->json([
            'message' => 'Ujian berhasil dimulai untuk peserta ini.',
            'data' => $peserta->fresh(),
        ]);
    }

    /**
     * Inisialisasi pengacakan soal & opsi deterministik per siswa.
     */
    private function inisialisasiPengerjaanPeserta(PesertaUjian $peserta, $soalCollection, Carbon $now, Carbon $waktuSelesai): void
    {
        app(PengerjaanUjianService::class)->mulai($peserta, $soalCollection, $now, $waktuSelesai);
    }

    /** Melihat peserta dan memverifikasi kehadiran: operator/superadmin, atau guru yang mengawasi sesi tersebut. */
    private function ensureBolehKelolaKehadiran(Request $request, int $sesiRuangId): void
    {
        if (in_array($request->user()->role, ['operator', 'superadmin'], true)) {
            return;
        }

        if (! $this->otorisasi->bolehAwasiSesi($request->user(), $sesiRuangId)) {
            abort(response()->json([
                'error' => ['code' => 'FORBIDDEN', 'message' => 'Anda tidak ditugaskan mengawasi sesi ini.'],
            ], 403));
        }
    }

    private function ensureOperatorOrSuperadmin(Request $request): void
    {
        $role = $request->user()->role;
        if (! in_array($role, ['operator', 'superadmin'], true)) {
            abort(response()->json([
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => 'Hanya Operator dan Superadmin yang berwenang memverifikasi kehadiran dan memulai ujian.',
                ],
            ], 403));
        }
    }

    private function waktuSelesaiSesi(SesiRuang $sesi, $jadwal, Carbon $waktuMulai): Carbon
    {
        return app(PengerjaanUjianService::class)->waktuSelesaiSesi($sesi, $jadwal, $waktuMulai);
    }
}
