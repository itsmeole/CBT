<?php

namespace App\Http\Controllers;

use App\Http\Requests\KoreksiEssayRequest;
use App\Models\BankSoal;
use App\Models\GuruMapel;
use App\Models\JadwalUjian;
use App\Models\JawabanSiswa;
use App\Models\PesertaUjian;
use App\Services\AuditLogService;
use App\Services\OtorisasiCbtService;
use App\Services\PengerjaanUjianService;
use App\Services\PenilaianService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KoreksiEssayController extends Controller
{
    public function __construct(
        private readonly OtorisasiCbtService $otorisasi,
        private readonly PenilaianService $penilaian,
        private readonly AuditLogService $auditLog,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'jadwal_id' => ['required', 'integer', 'exists:jadwal_ujian,id'],
            'kelas_id' => ['nullable', 'integer', 'exists:kelas,id'],
            'termasuk_dikoreksi' => ['nullable', 'boolean'],
        ]);
        $jadwal = JadwalUjian::findOrFail($validated['jadwal_id']);
        $kelasId = isset($validated['kelas_id']) ? (int) $validated['kelas_id'] : null;
        $termasukDikoreksi = (bool) ($validated['termasuk_dikoreksi'] ?? false);

        // Operator hanya boleh melihat jawaban (tidak menilai); Superadmin boleh melihat dan menilai.
        $bolehLihat = $request->user()->role === 'operator'
            || $this->otorisasi->bolehAksesMapelKelas($request->user(), $jadwal, $kelasId);
        if (! $bolehLihat) {
            return $this->error('FORBIDDEN', 'Anda tidak mengampu mapel atau kelas pada jadwal ini.', 403);
        }

        $essayIds = $this->soalJadwal($jadwal)
            ->where('tipe', 'essay')
            ->pluck('id');
        if ($essayIds->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $sesiIds = $jadwal->sesiRuang()->pluck('id');
        app(PengerjaanUjianService::class)->submitKedaluwarsa($sesiIds->all());
        $this->penilaian->nilaiYangBelumDihitung($sesiIds->all());
        $pesertaQuery = PesertaUjian::query()
            ->with(['siswa.user', 'siswa.kelas', 'jawaban' => fn ($query) => $query->whereIn('bank_soal_id', $essayIds)])
            ->whereIn('sesi_ruang_id', $sesiIds)
            ->where('status', 'selesai');

        if ($request->user()->role === 'guru') {
            $kelasDiampu = GuruMapel::query()
                ->where('guru_id', $request->user()->guru->id)
                ->where('mapel_id', $jadwal->mapel_id)
                ->where('tahun_ajaran_id', $jadwal->tahun_ajaran_id)
                ->when($kelasId !== null, fn ($query) => $query->where('kelas_id', $kelasId))
                ->pluck('kelas_id');
            $pesertaQuery->whereHas('siswa', fn ($query) => $query->whereIn('kelas_id', $kelasDiampu));
        } elseif ($kelasId !== null) {
            $pesertaQuery->whereHas('siswa', fn ($query) => $query->where('kelas_id', $kelasId));
        }

        $bobotPerSoal = $this->penilaian->bobotPerSoal($jadwal, $this->soalJadwal($jadwal)->get());
        $soalMap = $this->soalJadwal($jadwal)->where('tipe', 'essay')->get()->keyBy('id');
        $antrian = [];
        foreach ($pesertaQuery->orderBy('id')->get() as $peserta) {
            $jawabanMap = $peserta->jawaban->keyBy('bank_soal_id');
            foreach ($soalMap as $soalId => $soal) {
                $jawaban = $jawabanMap->get($soalId);
                $sudahDikoreksi = $jawaban !== null && $jawaban->dikoreksi_oleh !== null;
                if ($sudahDikoreksi && ! $termasukDikoreksi) {
                    continue;
                }

                $antrian[] = [
                    'jawaban_id' => $jawaban?->id,
                    'peserta_id' => $peserta->id,
                    'soal_id' => $soal->id,
                    'nama_siswa' => $peserta->siswa?->user?->name,
                    'nis' => $peserta->siswa?->nis,
                    'kelas' => $peserta->siswa?->kelas?->nama,
                    'konten_soal' => $soal->konten,
                    'kunci' => $soal->kunci,
                    'rubrik' => $soal->rubrik,
                    'jawaban' => $jawaban?->jawaban,
                    'skor' => $jawaban?->skor ?? '0.00',
                    'catatan' => $jawaban?->catatan_koreksi,
                    'skor_maksimal' => $bobotPerSoal[$soal->id] ?? '1.00',
                    'sudah_dikoreksi' => $sudahDikoreksi,
                ];
            }
        }

        return response()->json(['data' => $antrian]);
    }

    public function update(KoreksiEssayRequest $request, int $jawabanId): JsonResponse
    {
        $jawaban = JawabanSiswa::with(['pesertaUjian.siswa', 'pesertaUjian.sesiRuang.jadwalUjian', 'bankSoal'])->findOrFail($jawabanId);
        $peserta = $jawaban->pesertaUjian;
        $jadwal = $peserta->sesiRuang->jadwalUjian;
        $soal = $jawaban->bankSoal;

        if ($peserta->status !== 'selesai' || $soal->tipe !== 'essay' || ! $this->soalJadwal($jadwal)->whereKey($soal->id)->exists()) {
            return $this->error('INVALID_STATE', 'Jawaban ini bukan essay dari ujian yang sudah selesai.', 422);
        }

        if (! $this->otorisasi->bolehAksesMapelKelas($request->user(), $jadwal, $peserta->siswa->kelas_id)) {
            return $this->error('FORBIDDEN', 'Anda tidak mengampu mapel atau kelas jawaban ini.', 403);
        }

        $skor = $request->validated('skor');
        $maksimal = $this->penilaian->bobotPerSoal($jadwal, $this->soalJadwal($jadwal)->get())[$soal->id] ?? '1.00';
        if ($this->penilaian->nilaiKeSatuanDesimal($skor) > $this->penilaian->nilaiKeSatuanDesimal($maksimal)) {
            return $this->error('VALIDATION_ERROR', 'Skor essay tidak boleh melebihi bobot maksimal soal.', 422);
        }

        $hasil = DB::transaction(function () use ($jawabanId, $request, $skor): array {
            $jawaban = JawabanSiswa::query()->whereKey($jawabanId)->lockForUpdate()->firstOrFail();
            $adalahEdit = $jawaban->dikoreksi_oleh !== null;
            $skorLama = $jawaban->skor;

            $peserta = PesertaUjian::query()
                ->whereKey($jawaban->peserta_ujian_id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($peserta->status !== 'selesai') {
                abort(response()->json([
                    'error' => ['code' => 'INVALID_STATE', 'message' => 'Ujian belum selesai.'],
                ], 422));
            }

            $jawaban->update([
                'skor' => $skor,
                'dikoreksi_oleh' => $request->user()->id,
                'catatan_koreksi' => $request->validated('catatan'),
            ]);

            $peserta->load('sesiRuang.jadwalUjian');

            $nilai = $this->penilaian->nilaiPeserta($peserta);
            $meta = ['skor' => $skor, 'nilai_status' => $nilai->status];
            if ($adalahEdit) {
                $meta['skor_lama'] = $skorLama;
            }
            $this->auditLog->record(
                $request->user(),
                $adalahEdit ? 'essay.diubah' : 'essay.dikoreksi',
                'jawaban_siswa',
                $jawabanId,
                $meta,
                $request,
            );

            return ['nilai' => $nilai, 'edit' => $adalahEdit];
        });

        return response()->json([
            'message' => $hasil['edit'] ? 'Skor essay berhasil diperbarui.' : 'Skor essay berhasil disimpan.',
            'data' => [
                'jawaban_id' => $jawabanId,
                'skor' => $skor,
                'nilai_status' => $hasil['nilai']->status,
            ],
        ]);
    }

    private function soalJadwal(JadwalUjian $jadwal)
    {
        $soalIds = $jadwal->soal_snapshot
            ?? $jadwal->paketSoal->items()->pluck('bank_soal_id')->all();

        return BankSoal::query()->whereIn('id', $soalIds);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
