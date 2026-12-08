<?php

namespace App\Http\Controllers;

use App\Events\ForceLogout;
use App\Events\LockThresholdReached;
use App\Events\PesertaLocked;
use App\Events\PesertaStatusChanged;
use App\Events\PesertaUnlocked;
use App\Events\SesiUnlocked;
use App\Http\Requests\BukaKunciPesertaRequest;
use App\Http\Requests\KunciUjianRequest;
use App\Http\Requests\UpdateAmbangKunciRequest;
use App\Models\JadwalUjian;
use App\Models\LockEvent;
use App\Models\Pengaturan;
use App\Models\PesertaUjian;
use App\Models\SesiRuang;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OtorisasiCbtService;
use App\Services\PengerjaanUjianService;
use App\Services\PenilaianService;
use App\Services\TokenUjianService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PengawasanController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly OtorisasiCbtService $otorisasi,
        private readonly PenilaianService $penilaian,
    ) {}

    public function lock(KunciUjianRequest $request): JsonResponse
    {
        $siswaId = $request->user()->siswa?->id;
        $peserta = $siswaId
            ? PesertaUjian::query()
                ->where('siswa_id', $siswaId)
                ->whereIn('status', ['mengerjakan', 'terkunci'])
                ->latest('id')
                ->first()
            : null;

        if (! $peserta) {
            return $this->error('INVALID_STATE', 'Tidak ada ujian aktif yang dapat dikunci.', 422);
        }

        $hasil = DB::transaction(function () use ($peserta, $request): array {
            $terkunci = PesertaUjian::query()->whereKey($peserta->id)->lockForUpdate()->firstOrFail();
            if ($terkunci->status === 'terkunci') {
                return ['baru' => false, 'peserta' => $terkunci];
            }

            if ($terkunci->status !== 'mengerjakan') {
                abort(response()->json([
                    'error' => ['code' => 'INVALID_STATE', 'message' => 'Ujian tidak sedang berlangsung.'],
                ], 422));
            }

            $waktuKunci = Carbon::now();
            $jumlahKunci = $terkunci->jumlah_kunci + 1;
            $terkunci->update(['status' => 'terkunci', 'jumlah_kunci' => $jumlahKunci]);
            LockEvent::create([
                'peserta_ujian_id' => $terkunci->id,
                'pemicu' => $request->validated('pemicu'),
                'waktu_kunci' => $waktuKunci,
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
            ]);
            $this->auditLog->record(
                $request->user(),
                'ujian.lock',
                'peserta_ujian',
                $terkunci->id,
                ['pemicu' => $request->validated('pemicu'), 'jumlah_kunci' => $jumlahKunci],
                $request,
            );

            return ['baru' => true, 'peserta' => $terkunci->fresh()];
        });

        if ($hasil['baru']) {
            $terkunci = $hasil['peserta'];
            event(new PesertaLocked($terkunci->id, $terkunci->sesi_ruang_id, $terkunci->jumlah_kunci));
            event(new PesertaStatusChanged($terkunci->id, $terkunci->sesi_ruang_id, 'terkunci'));

            $ambang = (int) (Pengaturan::query()->where('key', 'ambang_kunci')->value('value') ?? 3);
            if ($terkunci->jumlah_kunci === $ambang) {
                event(new LockThresholdReached($terkunci->id, $terkunci->sesi_ruang_id, $terkunci->jumlah_kunci));
            }
        }

        return response()->json([
            'data' => [
                'status' => $hasil['peserta']->status,
                'jumlah_kunci' => $hasil['peserta']->jumlah_kunci,
                'waktu_selesai' => $hasil['peserta']->waktu_selesai?->toIso8601String(),
            ],
        ]);
    }

    public function unlock(BukaKunciPesertaRequest $request, int $pesertaId): JsonResponse
    {
        $peserta = PesertaUjian::findOrFail($pesertaId);
        if (! $this->otorisasi->bolehBantuSesi($request->user(), $peserta->sesi_ruang_id)) {
            return $this->error('FORBIDDEN', 'Anda tidak ditugaskan mengawasi ujian pada hari ini.', 403);
        }

        $hasil = DB::transaction(function () use ($pesertaId, $request): array {
            $peserta = PesertaUjian::query()->whereKey($pesertaId)->lockForUpdate()->firstOrFail();
            if ($peserta->status !== 'terkunci') {
                abort(response()->json([
                    'error' => ['code' => 'INVALID_STATE', 'message' => 'Peserta tidak sedang terkunci.'],
                ], 422));
            }

            $lockEvent = LockEvent::query()
                ->where('peserta_ujian_id', $peserta->id)
                ->whereNull('waktu_buka')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $lockEvent) {
                abort(response()->json([
                    'error' => ['code' => 'INVALID_STATE', 'message' => 'Riwayat penguncian aktif tidak ditemukan.'],
                ], 422));
            }

            $lockEvent->update([
                'waktu_buka' => Carbon::now(),
                'dibuka_oleh' => $request->user()->id,
                'alasan' => $request->validated('alasan'),
            ]);
            $peserta->update(['status' => 'mengerjakan']);
            $this->auditLog->record(
                $request->user(),
                'ujian.unlock',
                'peserta_ujian',
                $peserta->id,
                ['alasan' => $request->validated('alasan')],
                $request,
            );

            return ['peserta' => $peserta->fresh(), 'waktu_selesai' => $peserta->waktu_selesai];
        });

        event(new PesertaUnlocked($peserta->id, $peserta->sesi_ruang_id));
        event(new SesiUnlocked($peserta->id));
        event(new PesertaStatusChanged($peserta->id, $peserta->sesi_ruang_id, 'mengerjakan'));

        return response()->json([
            'message' => 'Peserta berhasil dibuka kuncinya.',
            'data' => [
                'peserta_id' => $hasil['peserta']->id,
                'status' => $hasil['peserta']->status,
                'waktu_selesai' => $hasil['waktu_selesai']?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Daftar sesi yang boleh dipantau pengguna: operator/superadmin semua; guru semua ruang pada hari ujian tempat
     * ia ditugaskan (`ditugaskan` menandai ruang tugasnya sendiri).
     */
    public function daftarSesi(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = SesiRuang::query()->with(['jadwalUjian.mapel', 'ruang', 'pengawasSesi'])->latest('id');

        if ($user->role === 'guru') {
            $query->whereHas('jadwalUjian', fn ($q) => $q->whereIn('tanggal', $this->otorisasi->tanggalTugasGuru($user)));
        }

        $guruId = $user->guru?->id;
        $daftar = $query->limit(200)->get();
        $perKelompok = $daftar->groupBy(fn (SesiRuang $sesi): string => $this->kunciKelompok($sesi));
        $data = $daftar->map(function (SesiRuang $sesi) use ($guruId, $perKelompok): array {
            $kelompok = $this->kunciKelompok($sesi);
            $anggota = $perKelompok->get($kelompok, collect());

            return [
                'id' => $sesi->id,
                'jadwal_id' => $sesi->jadwal_ujian_id,
                'jadwal' => $sesi->jadwalUjian?->nama,
                'mapel' => $sesi->jadwalUjian?->mapel?->nama,
                'ruang' => $sesi->ruang?->nama,
                'tanggal' => $sesi->jadwalUjian?->tanggal?->toDateString(),
                'sesi_ke' => $sesi->sesi_ke,
                'jam_mulai' => $sesi->jam_mulai,
                'jam_akhir' => $sesi->jam_akhir,
                'ditugaskan' => $guruId !== null && $sesi->pengawasSesi->contains('guru_id', $guruId),
                // Kunci kelompok serumpun (tanggal + jam sama): semua ruang dan mapel pada jam itu dipilih sekaligus.
                'kelompok' => $kelompok,
                'kelompok_jadwal' => $anggota->map(fn (SesiRuang $s): ?string => $s->jadwalUjian?->nama)->filter()->unique()->values(),
                'kelompok_mapel' => $anggota->map(fn (SesiRuang $s): ?string => $s->jadwalUjian?->mapel?->nama)->filter()->unique()->values(),
            ];
        })->values();

        return response()->json(['data' => $data]);
    }

    public function monitoring(Request $request, int $sesiRuangId): JsonResponse
    {
        if (! $this->otorisasi->bolehBantuSesi($request->user(), $sesiRuangId)) {
            return $this->error('FORBIDDEN', 'Anda tidak ditugaskan mengawasi ujian pada hari ini.', 403);
        }

        $sesi = SesiRuang::with(['jadwalUjian.mapel', 'ruang'])->findOrFail($sesiRuangId);
        // Mapel/tingkat yang diujikan bersamaan di ruang ini (jam sama) dipantau dalam satu tampilan.
        $serumpun = app(TokenUjianService::class)->sesiSerumpun($sesi->loadMissing('jadwalUjian'))
            ->filter(fn (SesiRuang $lain): bool => $lain->id === $sesi->id || $this->otorisasi->bolehBantuSesi($request->user(), $lain->id))
            ->values();
        $sesiIds = $serumpun->pluck('id')->all();
        app(PengerjaanUjianService::class)->submitKedaluwarsa($sesiIds);
        $pesertaList = PesertaUjian::query()
            ->with(['siswa.user', 'siswa.kelas', 'jawaban', 'nilai', 'sesiRuang.jadwalUjian.mapel'])
            ->whereIn('sesi_ruang_id', $sesiIds)
            ->orderBy('id')
            ->get();
        $konteksNilai = $this->penilaian->siapkanKonteksPenilaianJadwal(
            $pesertaList->map(fn (PesertaUjian $p) => $p->sesiRuang?->jadwalUjian)->filter()
        );
        $peserta = $pesertaList
            ->map(fn (PesertaUjian $item): array => $this->barisMonitoring($item, $sesi->ruang?->nama, $item->sesiRuang?->sesi_ke, $konteksNilai));

        return response()->json([
            'data' => [
                'sesi' => [
                    'id' => $sesi->id,
                    'jadwal' => $sesi->jadwalUjian?->nama,
                    'mapel' => $sesi->jadwalUjian?->mapel?->nama,
                    'ruang' => $sesi->ruang?->nama,
                    'sesi_ids' => $sesiIds,
                ],
                'peserta' => $peserta,
            ],
        ]);
    }

    /** Kunci kelompok serumpun: tanggal dan jam mulai/akhir yang sama (selaras dengan TokenUjianService::sesiSerumpun). */
    private function kunciKelompok(SesiRuang $sesi): string
    {
        return ($sesi->jadwalUjian?->tanggal?->toDateString() ?? '').'|'.$sesi->jam_mulai.'|'.$sesi->jam_akhir;
    }

    /**
     * Pantauan semua ruang dan semua mapel pada kelompok serumpun milik sebuah sesi (tanggal dan jam sama).
     */
    public function monitoringKelompok(Request $request, int $sesiRuangId): JsonResponse
    {
        $validated = $request->validate([
            'ruang_id' => ['nullable', 'integer'],
            'kelas_id' => ['nullable', 'integer'],
        ]);
        $acuan = SesiRuang::with('jadwalUjian')->findOrFail($sesiRuangId);
        $tanggal = $acuan->jadwalUjian?->tanggal;
        $sesiList = SesiRuang::with(['ruang', 'jadwalUjian.mapel'])
            ->where('jam_mulai', $acuan->jam_mulai)
            ->where('jam_akhir', $acuan->jam_akhir)
            ->whereHas('jadwalUjian', fn ($q) => $q->whereDate('tanggal', $tanggal))
            ->orderBy('sesi_ke')->orderBy('id')
            ->get();

        $boleh = $sesiList->filter(fn (SesiRuang $sesi): bool => $this->otorisasi->bolehBantuSesi($request->user(), $sesi->id))->values();
        if ($boleh->isEmpty()) {
            return $this->error('FORBIDDEN', 'Anda tidak ditugaskan mengawasi ujian pada hari ini.', 403);
        }

        $peserta = $this->pesertaPantauan($boleh, $validated['ruang_id'] ?? null, $validated['kelas_id'] ?? null);
        $namaJadwal = $boleh->map(fn (SesiRuang $s): ?string => $s->jadwalUjian?->nama)->filter()->unique()->values();
        $namaMapel = $boleh->map(fn (SesiRuang $s): ?string => $s->jadwalUjian?->mapel?->nama)->filter()->unique()->values();

        return response()->json([
            'data' => [
                'jadwal' => [
                    'id' => $acuan->jadwal_ujian_id,
                    'nama' => $namaJadwal->implode(', '),
                    'mapel' => $namaMapel->implode(', '),
                    'jumlah_mapel' => $namaMapel->count(),
                ],
                'ruang' => $boleh->map(fn (SesiRuang $sesi): array => ['id' => $sesi->ruang_id, 'nama' => $sesi->ruang?->nama])->unique('id')->values(),
                'peserta' => $peserta,
            ],
        ]);
    }

    /**
     * @param  Collection<int, SesiRuang>  $boleh
     * @return Collection<int, array<string, mixed>>
     */
    private function pesertaPantauan($boleh, ?int $ruangId, ?int $kelasId)
    {
        $namaRuang = $boleh->mapWithKeys(fn (SesiRuang $sesi): array => [$sesi->id => $sesi->ruang?->nama]);
        $sesiKe = $boleh->mapWithKeys(fn (SesiRuang $sesi): array => [$sesi->id => $sesi->sesi_ke]);
        app(PengerjaanUjianService::class)->submitKedaluwarsa($boleh->pluck('id')->all());

        $pesertaList = PesertaUjian::query()
            ->with(['siswa.user', 'siswa.kelas', 'jawaban', 'nilai', 'sesiRuang.jadwalUjian.mapel'])
            ->whereIn('sesi_ruang_id', $boleh->pluck('id'))
            ->when($ruangId, fn ($q, $id) => $q->whereHas('sesiRuang', fn ($s) => $s->where('ruang_id', $id)))
            ->when($kelasId, fn ($q, $id) => $q->whereHas('siswa', fn ($s) => $s->where('kelas_id', $id)))
            ->orderBy('id')
            ->get();
        $konteksNilai = $this->penilaian->siapkanKonteksPenilaianJadwal(
            $pesertaList->map(fn (PesertaUjian $p) => $p->sesiRuang?->jadwalUjian)->filter()
        );

        return $pesertaList
            ->map(fn (PesertaUjian $item): array => $this->barisMonitoring($item, $namaRuang[$item->sesi_ruang_id] ?? null, $sesiKe[$item->sesi_ruang_id] ?? null, $konteksNilai) + ['kelas_id' => $item->siswa?->kelas_id]);
    }

    /**
     * Pantauan seluruh ruang pada sebuah jadwal sekaligus, dengan filter ruang dan kelas.
     */
    public function monitoringJadwal(Request $request, int $jadwalId): JsonResponse
    {
        $validated = $request->validate([
            'ruang_id' => ['nullable', 'integer'],
            'kelas_id' => ['nullable', 'integer'],
        ]);
        $jadwal = JadwalUjian::with('mapel')->findOrFail($jadwalId);
        $sesiList = SesiRuang::with('ruang')->where('jadwal_ujian_id', $jadwal->id)->orderBy('sesi_ke')->orderBy('id')->get();

        $boleh = $sesiList->filter(fn (SesiRuang $sesi): bool => $this->otorisasi->bolehBantuSesi($request->user(), $sesi->id))->values();
        if ($boleh->isEmpty()) {
            return $this->error('FORBIDDEN', 'Anda tidak ditugaskan mengawasi ujian pada hari ini.', 403);
        }

        $peserta = $this->pesertaPantauan($boleh, $validated['ruang_id'] ?? null, $validated['kelas_id'] ?? null);

        return response()->json([
            'data' => [
                'jadwal' => ['id' => $jadwal->id, 'nama' => $jadwal->nama, 'mapel' => $jadwal->mapel?->nama],
                'ruang' => $boleh->map(fn (SesiRuang $sesi): array => ['id' => $sesi->ruang_id, 'nama' => $sesi->ruang?->nama])->unique('id')->values(),
                'peserta' => $peserta,
            ],
        ]);
    }

    /**
     * @param  array<int, array{soal: Collection<int, \App\Models\BankSoal>, bobot: array<int, string>}>  $konteksNilai
     * @return array<string, mixed>
     */
    private function barisMonitoring(PesertaUjian $item, ?string $ruang, ?int $sesiKe = null, array $konteksNilai = []): array
    {
        $terjawab = $item->jawaban->filter(function ($jawaban): bool {
            $value = $jawaban->jawaban;

            return $value !== null && $value !== '' && $value !== [];
        })->count();

        $status = $this->statusEfektif($item);
        $nilaiSementara = null;
        if ($status === 'selesai' && $item->nilai !== null) {
            $nilaiSementara = (string) $item->nilai->nilai_akhir;
        } elseif (in_array($status, ['mengerjakan', 'terkunci', 'selesai'], true)) {
            $jadwalId = $item->sesiRuang?->jadwal_ujian_id;
            $ctx = $jadwalId ? ($konteksNilai[$jadwalId] ?? null) : null;
            $nilaiSementara = $ctx
                ? $this->penilaian->hitungNilaiSementara($item, $ctx['soal'], $ctx['bobot'])
                : '0.00';
        }

        return [
            'id' => $item->id,
            'user_id' => $item->siswa?->user_id,
            'nama' => $item->siswa?->user?->name,
            'nis' => $item->siswa?->nis,
            'kelas' => $item->siswa?->kelas?->nama,
            'ruang' => $ruang,
            'sesi_ke' => $sesiKe,
            'mapel' => $item->sesiRuang?->jadwalUjian?->mapel?->nama,
            'status' => $status,
            'terjawab' => $terjawab,
            'nilai_sementara' => $nilaiSementara,
            'jumlah_kunci' => $item->jumlah_kunci,
            'sisa_detik' => $item->waktu_selesai
                ? max(0, (int) Carbon::now()->diffInSeconds($item->waktu_selesai, false))
                : 0,
        ];
    }

    /**
     * Peserta yang tidak pernah memulai dan sesinya sudah berakhir ditampilkan sebagai selesai
     * (rekap nilai memberinya label "Tidak mengerjakan").
     */
    private function statusEfektif(PesertaUjian $item): string
    {
        $sesi = $item->sesiRuang;
        $jadwal = $sesi?->jadwalUjian;
        if (in_array($item->status, ['belum_login', 'menunggu'], true) && $sesi && $jadwal
            && app(PengerjaanUjianService::class)->sesiBerakhir($sesi, $jadwal)) {
            return 'selesai';
        }

        return $item->status;
    }

    public function resetLogin(Request $request, int $userId): JsonResponse
    {
        $user = User::with('siswa')->findOrFail($userId);
        if (! $user->siswa || ! $this->otorisasi->bolehResetSiswa($request->user(), $user)) {
            return $this->error('FORBIDDEN', 'Anda tidak berwenang mereset login siswa ini.', 403);
        }

        $pesertaIds = DB::transaction(function () use ($user, $request): array {
            // Reset login hanya memutus sesi perangkat; status kunci, jawaban, dan waktu ujian tidak berubah.
            // Membuka kunci tetap lewat aksi unlock (alasan wajib dan tercatat).
            $pesertaIds = PesertaUjian::query()
                ->where('siswa_id', $user->siswa->id)
                ->whereIn('status', ['belum_login', 'menunggu', 'mengerjakan', 'terkunci'])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $user->tokens()->delete();
            $user->deviceSessions()->where('aktif', true)->update(['aktif' => false]);
            $this->auditLog->record(
                $request->user(),
                'auth.reset_login',
                'user',
                $user->id,
                ['peserta_ids' => $pesertaIds],
                $request,
            );

            return $pesertaIds;
        });
        foreach ($pesertaIds as $pesertaId) {
            event(new ForceLogout($pesertaId));
        }

        return response()->json(['message' => 'Login siswa berhasil direset.']);
    }

    public function showAmbangKunci(): JsonResponse
    {
        $ambang = (int) (Pengaturan::query()->where('key', 'ambang_kunci')->value('value') ?? 3);

        return response()->json(['data' => ['ambang_kunci' => $ambang]]);
    }

    public function updateAmbangKunci(UpdateAmbangKunciRequest $request): JsonResponse
    {
        $ambang = $request->validated('ambang_kunci');
        DB::transaction(function () use ($request, $ambang): void {
            Pengaturan::query()->updateOrCreate(['key' => 'ambang_kunci'], ['value' => (string) $ambang]);
            $this->auditLog->record(
                $request->user(),
                'lock_threshold.updated',
                'pengaturan',
                null,
                ['ambang_kunci' => $ambang],
                $request,
            );
        });

        return response()->json(['data' => ['ambang_kunci' => $ambang]]);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
