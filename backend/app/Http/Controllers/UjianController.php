<?php

namespace App\Http\Controllers;

use App\Events\PesertaProgress;
use App\Events\PesertaStatusChanged;
use App\Events\PesertaSubmitted;
use App\Events\WaktuHabis;
use App\Http\Requests\AutosaveJawabanRequest;
use App\Models\BankSoal;
use App\Models\JawabanSiswa;
use App\Models\PesertaUjian;
use App\Models\TokenUjian;
use App\Services\AuditLogService;
use App\Services\PengerjaanUjianService;
use App\Services\PenilaianService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UjianController extends Controller
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    /**
     * Mengambil daftar jadwal mata pelajaran ujian yang tersedia untuk siswa.
     */
    public function getSesiTersedia(Request $request): JsonResponse
    {
        $siswa = $request->user()->siswa;
        if (! $siswa) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Hanya akun siswa yang dapat mengakses jadwal ujian.']], 403);
        }

        // Hanya sesi tempat siswa ditempatkan operator, dan hanya selama jendela waktunya (tanggal dan jam sesi).
        $sekarang = Carbon::now('Asia/Jakarta');
        $pesertaList = PesertaUjian::with([
            'sesiRuang.jadwalUjian.mapel',
            'sesiRuang.ruang',
        ])
            ->where('siswa_id', $siswa->id)
            ->get()
            ->filter(fn (PesertaUjian $p): bool => $this->dalamJendelaSesi($p, $sekarang))
            ->values();

        $items = $pesertaList->map(function ($p) {
            $sesi = $p->sesiRuang;
            $jadwal = $sesi?->jadwalUjian;

            return [
                'peserta_id' => $p->id,
                'sesi_ruang_id' => $sesi?->id,
                'status' => $p->status,
                'mapel_id' => $jadwal?->mapel_id,
                'nama_mapel' => $jadwal?->mapel?->nama ?? 'Ujian CBT',
                'kode_mapel' => $jadwal?->mapel?->kode ?? '',
                'nama_ujian' => $jadwal?->nama ?? 'Ujian Sekolah',
                'tanggal' => $jadwal?->tanggal?->format('Y-m-d'),
                'jam_mulai' => $sesi?->jam_mulai,
                'jam_akhir' => $sesi?->jam_akhir,
                'durasi_menit' => $jadwal?->durasi_menit ?? 90,
                'ruang' => $sesi?->ruang?->nama ?? 'Ruang Ujian',
                'sesi_ke' => $sesi?->sesi_ke ?? 1,
            ];
        });

        return response()->json(['data' => $items]);
    }

    /**
     * Sesi dianggap tampil bila hari ini adalah tanggal jadwalnya dan waktu sekarang berada di antara jam mulai
     * dan jam akhir sesi. Peserta yang sedang mengerjakan (atau terkunci) tetap tampil selama waktunya belum habis.
     */
    private function dalamJendelaSesi(PesertaUjian $peserta, Carbon $sekarang): bool
    {
        $sesi = $peserta->sesiRuang;
        $jadwal = $sesi?->jadwalUjian;
        if (! $sesi || ! $jadwal) {
            return false;
        }

        if (in_array($peserta->status, ['mengerjakan', 'terkunci'], true) && $peserta->waktu_selesai?->isFuture()) {
            return true;
        }

        $tanggal = $jadwal->tanggal->format('Y-m-d');
        $mulai = Carbon::parse($tanggal.' '.$sesi->jam_mulai, 'Asia/Jakarta');
        $akhir = Carbon::parse($tanggal.' '.$sesi->jam_akhir, 'Asia/Jakarta');

        return $sekarang->greaterThanOrEqualTo($mulai) && $sekarang->lessThan($akhir);
    }

    /**
     * Siswa memasukkan token untuk bergabung ke sesi ujian (FR-BE-60).
     * Status beralih ke 'menunggu' (menunggu Operator menekan Mulai).
     */
    public function join(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string|size:6',
            'sesi_ruang_id' => 'nullable|integer',
        ]);

        $tokenInput = strtoupper(trim($validated['token']));
        // Satu kode dapat dipakai bersama oleh beberapa sesi serumpun (satu ruang, jam sama, beda mapel/tingkat).
        $daftarToken = TokenUjian::with('sesiRuang.jadwalUjian')->where('kode', $tokenInput)->where('aktif', true)->get();

        if ($daftarToken->isEmpty()) {
            return response()->json(['error' => ['code' => 'TOKEN_INVALID', 'message' => 'Token ujian tidak valid atau sudah kadaluarsa.']], 422);
        }

        if (! empty($validated['sesi_ruang_id'])) {
            $token = $daftarToken->firstWhere('sesi_ruang_id', (int) $validated['sesi_ruang_id']);
            if (! $token) {
                return response()->json(['error' => ['code' => 'TOKEN_MISMATCH', 'message' => 'Token tidak sesuai dengan mata pelajaran yang dipilih.']], 422);
            }
        } else {
            $sesiSiswa = PesertaUjian::where('siswa_id', $request->user()->siswa?->id ?? 0)
                ->whereIn('sesi_ruang_id', $daftarToken->pluck('sesi_ruang_id'))
                ->pluck('sesi_ruang_id');
            $token = $daftarToken->first(fn (TokenUjian $t): bool => $sesiSiswa->contains($t->sesi_ruang_id)) ?? $daftarToken->first();
        }

        $sesi = $token->sesiRuang;
        $siswa = $request->user()->siswa;

        if (! $siswa) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Hanya akun siswa yang dapat mengikuti ujian.']], 403);
        }

        $jadwal = $sesi->jadwalUjian;
        if ($jadwal->tanggal->format('Y-m-d') !== Carbon::now('Asia/Jakarta')->format('Y-m-d')) {
            return response()->json(['error' => ['code' => 'TOKEN_INVALID', 'message' => 'Jadwal ujian tidak berlaku hari ini.']], 422);
        }

        $bukaSesi = Carbon::parse($jadwal->tanggal->format('Y-m-d').' '.$sesi->jam_mulai, 'Asia/Jakarta');
        if (Carbon::now()->lessThan($bukaSesi)) {
            return response()->json(['error' => ['code' => 'TOKEN_INVALID', 'message' => 'Sesi ujian belum dibuka.']], 422);
        }

        $batasSesi = Carbon::parse($jadwal->tanggal->format('Y-m-d').' '.$sesi->jam_akhir, 'Asia/Jakarta');
        if (Carbon::now()->greaterThanOrEqualTo($batasSesi)) {
            return response()->json(['error' => ['code' => 'TOKEN_INVALID', 'message' => 'Sesi ujian sudah ditutup.']], 422);
        }

        $peserta = PesertaUjian::where('siswa_id', $siswa->id)
            ->where('sesi_ruang_id', $sesi->id)
            ->first();

        if (! $peserta) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Anda tidak terdaftar sebagai peserta pada sesi ini.']], 403);
        }

        // Ujian lama yang waktunya habis ditutup dulu; peserta yang masih "menunggu" pada sesi yang sudah berakhir
        // (tidak pernah dimulai) tidak boleh menghalangi ujian berikutnya.
        $layanan = app(PengerjaanUjianService::class);
        $layanan->submitKedaluwarsa(
            PesertaUjian::where('siswa_id', $siswa->id)->where('id', '!=', $peserta->id)->pluck('sesi_ruang_id')->all()
        );
        $pesertaAktifLain = PesertaUjian::with('sesiRuang.jadwalUjian')
            ->where('siswa_id', $siswa->id)
            ->where('id', '!=', $peserta->id)
            ->whereIn('status', ['menunggu', 'mengerjakan', 'terkunci'])
            ->get()
            ->contains(fn (PesertaUjian $lain): bool => ! $lain->sesiRuang || ! $lain->sesiRuang->jadwalUjian
                || ! $layanan->sesiBerakhir($lain->sesiRuang, $lain->sesiRuang->jadwalUjian));
        if ($pesertaAktifLain) {
            return response()->json(['error' => ['code' => 'ACCOUNT_IN_USE', 'message' => 'Akun sedang mengikuti ujian lain. Selesaikan ujian aktif terlebih dahulu.']], 409);
        }

        if ($peserta->status === 'selesai') {
            return response()->json(['error' => ['code' => 'ALREADY_SUBMITTED', 'message' => 'Anda sudah menyelesaikan ujian ini.']], 422);
        }

        $statusBerubah = $peserta->status === 'belum_login';
        if ($statusBerubah) {
            $peserta->update(['status' => 'menunggu']);
            event(new PesertaStatusChanged($peserta->id, $peserta->sesi_ruang_id, 'menunggu'));
        }

        // Terlambat masuk saat ujian di sesinya sudah berjalan: langsung mengerjakan, tanpa menunggu Mulai lagi.
        $langsungMengerjakan = app(PengerjaanUjianService::class)->mulaiBilaSesiSudahBerjalan($peserta);
        $peserta->refresh();

        return response()->json([
            'message' => $langsungMengerjakan
                ? 'Berhasil bergabung. Ujian sudah berjalan, Anda langsung dapat mengerjakan.'
                : 'Berhasil bergabung. Menunggu operator memulai ujian.',
            'data' => [
                'peserta_id' => $peserta->id,
                'status' => $peserta->status,
                'nama_ujian' => $sesi->jadwalUjian->nama,
                'durasi_menit' => $sesi->jadwalUjian->durasi_menit,
                'ruang' => $sesi->ruang->nama,
                'sesi_ke' => $sesi->sesi_ke,
            ],
        ]);
    }

    /**
     * Mengambil status peserta saat ini (recovery reload / koneksi putus).
     */
    public function state(Request $request): JsonResponse
    {
        $siswa = $request->user()->siswa;
        if (! $siswa) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Bukan akun siswa.']], 403);
        }

        app(PengerjaanUjianService::class)->submitKedaluwarsaBerkala();

        $peserta = $this->pesertaSaatIni($siswa->id);

        if (! $peserta) {
            // Cek apakah ada yang baru saja selesai
            $selesai = PesertaUjian::where('siswa_id', $siswa->id)->where('status', 'selesai')->latest('id')->first();
            if ($selesai) {
                return response()->json(['data' => ['status' => 'selesai']]);
            }

            return response()->json(['data' => ['status' => 'belum_login']]);
        }

        // Sudah di ruang tunggu ketika ujian sesinya dimulai tanpa dirinya (mis. belum diverifikasi hadir): langsung mulai.
        if ($peserta->status === 'menunggu' && app(PengerjaanUjianService::class)->mulaiBilaSesiSudahBerjalan($peserta)) {
            $peserta->refresh();
        }

        // Auto-submit jika waktu habis
        if ($peserta->status === 'mengerjakan' || $peserta->status === 'terkunci') {
            if ($peserta->waktu_selesai && Carbon::now()->greaterThanOrEqualTo($peserta->waktu_selesai)) {
                $this->prosesSubmit($peserta, true, $request);

                return response()->json(['data' => ['status' => 'selesai']]);
            }
        }

        $sisaDetik = 0;
        if ($peserta->waktu_selesai) {
            $sisaDetik = max(0, Carbon::now()->diffInSeconds($peserta->waktu_selesai, false));
        }

        $jawabanMap = [];
        $jawabanTersimpan = $peserta->jawaban()->get()->keyBy('bank_soal_id');
        $soalJawaban = BankSoal::whereIn('id', $jawabanTersimpan->keys())->pluck('tipe', 'id');
        foreach ($jawabanTersimpan as $soalId => $record) {
            $jawabanMap[$soalId] = $this->jawabanUntukSiswa(
                $peserta,
                (int) $soalId,
                $soalJawaban->get($soalId),
                $record->jawaban
            );
        }

        return response()->json([
            'data' => [
                'peserta_id' => $peserta->id,
                'status' => $peserta->status,
                'mapel' => $peserta->sesiRuang->jadwalUjian->mapel->nama,
                'nama_ujian' => $peserta->sesiRuang->jadwalUjian->nama,
                'waktu_mulai' => $peserta->waktu_mulai?->toIso8601String(),
                'waktu_selesai' => $peserta->waktu_selesai?->toIso8601String(),
                'waktu_selesai_ms' => $peserta->waktu_selesai ? $peserta->waktu_selesai->timestamp * 1000 : null,
                'waktu_server_ms' => Carbon::now()->getTimestampMs(),
                'sisa_detik' => $sisaDetik,
                'jumlah_soal' => is_array($peserta->urutan_soal) ? count($peserta->urutan_soal) : 0,
                'jawaban_tersimpan' => $jawabanMap,
                'last_client_seq' => (int) $peserta->last_client_seq,
            ],
        ]);
    }

    /**
     * Ujian yang sedang dihadapi siswa. Urutan pilih: yang sedang berjalan, lalu ruang tunggu pada sesi yang belum
     * berakhir, lalu ujian yang waktunya habis tetapi belum ditutup. Ruang tunggu dari sesi yang sudah berakhir
     * (tidak pernah dimulai) diabaikan agar tidak menutupi ujian lain, kapan pun baris pesertanya dibuat.
     */
    private function pesertaSaatIni(int $siswaId, array $statuses = ['menunggu', 'mengerjakan', 'terkunci']): ?PesertaUjian
    {
        $layanan = app(PengerjaanUjianService::class);
        $peringkat = function (PesertaUjian $p) use ($layanan): ?int {
            if ($p->status !== 'menunggu') {
                return $p->waktu_selesai && $p->waktu_selesai->isPast() ? 2 : 0;
            }
            $sesi = $p->sesiRuang;

            return $sesi?->jadwalUjian && ! $layanan->sesiBerakhir($sesi, $sesi->jadwalUjian) ? 1 : null;
        };

        return PesertaUjian::with(['sesiRuang.jadwalUjian.mapel', 'sesiRuang.ruang'])
            ->where('siswa_id', $siswaId)
            ->whereIn('status', $statuses)
            ->latest('updated_at')
            ->latest('id')
            ->get()
            ->filter(fn (PesertaUjian $p): bool => $peringkat($p) !== null)
            ->sortBy(fn (PesertaUjian $p): int => $peringkat($p))
            ->first();
    }

    /**
     * Mengambil daftar butir soal untuk siswa saat status 'mengerjakan'.
     * PENTING: KUNCI JAWABAN, SKOR, BOBOT, DAN RUBRIK DIHAPUS TOTAL (FR-BE-63)!
     */
    public function getSoal(Request $request): JsonResponse
    {
        $siswa = $request->user()->siswa;
        $peserta = $this->pesertaSaatIni((int) $siswa?->id, ['mengerjakan']);

        if (! $peserta) {
            return response()->json(['error' => ['code' => 'NOT_STARTED', 'message' => 'Ujian belum dimulai atau Anda sedang tidak dalam status mengerjakan.']], 403);
        }

        // Cek batas waktu
        if ($peserta->waktu_selesai && Carbon::now()->greaterThanOrEqualTo($peserta->waktu_selesai)) {
            $this->prosesSubmit($peserta, true, $request);

            return response()->json(['error' => ['code' => 'TIME_UP', 'message' => 'Waktu ujian telah habis.']], 423);
        }

        $urutanSoalIds = $peserta->urutan_soal ?? [];
        $urutanOpsiMap = $peserta->urutan_opsi ?? [];

        $soalModels = BankSoal::with('opsiSoal')->whereIn('id', $urutanSoalIds)->get()->keyBy('id');

        $result = [];
        $nomor = 1;

        foreach ($urutanSoalIds as $soalId) {
            $soal = $soalModels->get($soalId);
            if (! $soal) {
                continue;
            }

            $opsiFormatted = [];
            $opsiOrderedIds = $urutanOpsiMap[$soalId] ?? [];
            $opsiMap = $opsiOrderedIds['options'] ?? [];

            if ($soal->tipe === 'menjodohkan' && is_array($opsiOrderedIds)) {
                $kiriIds = $opsiOrderedIds['kiri'] ?? [];
                $kananIds = $opsiOrderedIds['kanan'] ?? [];

                $opsiKeyed = $soal->opsiSoal->keyBy('id');

                $opsiFormatted = [
                    'kiri' => $this->formatOpsiOpaque($kiriIds, $opsiMap, $opsiKeyed),
                    'kanan' => $this->formatOpsiOpaque($kananIds, $opsiMap, $opsiKeyed),
                ];
            } else {
                $opsiKeyed = $soal->opsiSoal->keyBy('id');
                if (isset($opsiOrderedIds['order'], $opsiOrderedIds['options'])) {
                    $opsiFormatted = $this->formatOpsiOpaque($opsiOrderedIds['order'], $opsiMap, $opsiKeyed);
                } elseif (is_array($opsiOrderedIds) && ! empty($opsiOrderedIds)) {
                    foreach ($opsiOrderedIds as $opId) {
                        $op = $opsiKeyed->get($opId);
                        if ($op) {
                            $opsiFormatted[] = ['id' => $op->id, 'konten' => $op->konten];
                        }
                    }
                } else {
                    foreach ($soal->opsiSoal as $op) {
                        $opsiFormatted[] = ['id' => $op->id, 'konten' => $op->konten];
                    }
                }
            }

            // STRIP TOTAL kunci, rubrik, skor
            $result[] = [
                'nomor' => $nomor++,
                'soal_id' => $soal->id,
                'tipe' => $soal->tipe,
                'konten' => $soal->konten,
                'opsi' => $opsiFormatted,
            ];
        }

        return response()->json(['data' => $result]);
    }

    private function formatOpsiOpaque(array $urut, array $mapping, $opsiKeyed): array
    {
        $formatted = [];
        foreach ($urut as $opaqueId) {
            $mappingEntry = $mapping[$opaqueId] ?? null;
            $optionId = $mappingEntry['id'] ?? $opaqueId;
            $opsi = $opsiKeyed->get($optionId);
            if ($opsi) {
                $formatted[] = ['id' => $mappingEntry ? $opaqueId : $opsi->id, 'konten' => $opsi->konten];
            }
        }

        return $formatted;
    }

    /**
     * Autosave jawaban delta per nomor / batch dengan nomor sequence client_seq (FR-BE-64).
     */
    public function autosave(AutosaveJawabanRequest $request): JsonResponse
    {
        $siswa = $request->user()->siswa;
        $peserta = $this->pesertaUjianBerjalan((int) $siswa?->id);

        if (! $peserta) {
            return response()->json(['error' => ['code' => 'NOT_FOUND', 'message' => 'Peserta tidak ditemukan.']], 404);
        }

        $validated = $request->validated();
        $jadwal = $peserta->sesiRuang->jadwalUjian;
        $allowedSoalIds = $jadwal->soal_snapshot
            ?? $jadwal->paketSoal->items()->pluck('bank_soal_id')->all();
        $submittedSoalIds = collect($validated['items'])->pluck('soal_id')->map(fn ($id) => (int) $id);

        if ($submittedSoalIds->diff(array_map('intval', $allowedSoalIds))->isNotEmpty()) {
            return response()->json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Jawaban memuat soal yang tidak termasuk dalam ujian Anda.']], 422);
        }

        $soalMap = BankSoal::whereIn('id', $submittedSoalIds)->get()->keyBy('id');
        $timeUp = false;
        DB::transaction(function () use ($peserta, $validated, $soalMap, &$timeUp, $request) {
            $peserta = PesertaUjian::query()->whereKey($peserta->id)->lockForUpdate()->firstOrFail();

            if ($peserta->status === 'terkunci') {
                abort(response()->json(['error' => ['code' => 'SESSION_LOCKED', 'message' => 'Ujian terkunci, hubungi pengawas.']], 423));
            }

            if ($peserta->status === 'selesai') {
                abort(response()->json(['error' => ['code' => 'ALREADY_SUBMITTED', 'message' => 'Ujian sudah diselesaikan.']], 423));
            }

            if ($peserta->status !== 'mengerjakan') {
                abort(response()->json(['error' => ['code' => 'NOT_STARTED', 'message' => 'Ujian belum dimulai.']], 403));
            }

            if ($peserta->waktu_selesai && Carbon::now()->greaterThanOrEqualTo($peserta->waktu_selesai)) {
                $peserta->update(['status' => 'selesai']);
                $timeUp = true;
                $this->auditLog->record(
                    $request->user(),
                    'ujian.dikirim_otomatis',
                    'peserta_ujian',
                    $peserta->id,
                    ['alasan' => 'waktu_habis'],
                    $request,
                );

                return;
            }

            foreach ($validated['items'] as $item) {
                $clientSeq = (int) $item['client_seq'];

                // Abaikan jika client_seq lebih kecil dari yang sudah tersimpan (data basi)
                $existing = JawabanSiswa::where('peserta_ujian_id', $peserta->id)
                    ->where('bank_soal_id', $item['soal_id'])
                    ->first();

                if ($existing && $existing->client_seq >= $clientSeq) {
                    continue;
                }

                JawabanSiswa::updateOrCreate(
                    ['peserta_ujian_id' => $peserta->id, 'bank_soal_id' => $item['soal_id']],
                    [
                        'jawaban' => $this->normalisasiJawaban(
                            $peserta,
                            (int) $item['soal_id'],
                            $soalMap->get($item['soal_id'])?->tipe,
                            $item['jawaban']
                        ),
                        'client_seq' => $clientSeq,
                    ]
                );

                $peserta->last_client_seq = max($peserta->last_client_seq, $clientSeq);
            }
            $peserta->save();
        });

        if ($timeUp) {
            app(PenilaianService::class)->nilaiSekarang($peserta->id);
            event(new PesertaStatusChanged($peserta->id, $peserta->sesi_ruang_id, 'selesai'));
            event(new PesertaSubmitted($peserta->id, $peserta->sesi_ruang_id));
            event(new WaktuHabis($peserta->id));

            return response()->json(['error' => ['code' => 'TIME_UP', 'message' => 'Waktu ujian telah habis.']], 423);
        }

        $peserta->refresh();
        $batasProgress = now()->addSeconds(10);
        if (Cache::add('cbt:progress:'.$peserta->id, true, $batasProgress)) {
            $peserta->loadMissing(['jawaban', 'sesiRuang.jadwalUjian']);
            $terjawab = $peserta->jawaban->filter(function (JawabanSiswa $jawaban): bool {
                return $jawaban->jawaban !== null && $jawaban->jawaban !== '' && $jawaban->jawaban !== [];
            })->count();
            $sisaDetik = $peserta->waktu_selesai
                ? max(0, (int) Carbon::now()->diffInSeconds($peserta->waktu_selesai, false))
                : 0;
            $nilaiSementara = null;
            $jadwal = $peserta->sesiRuang?->jadwalUjian;
            if ($jadwal) {
                $penilaian = app(PenilaianService::class);
                $konteks = $penilaian->siapkanKonteksPenilaianJadwal([$jadwal]);
                $ctx = $konteks[$jadwal->id] ?? null;
                $nilaiSementara = $ctx ? $penilaian->hitungNilaiSementara($peserta, $ctx['soal'], $ctx['bobot']) : null;
            }
            event(new PesertaProgress($peserta->id, $peserta->sesi_ruang_id, $terjawab, $sisaDetik, $nilaiSementara));
        }

        return response()->json([
            'status' => 'saved',
            'last_client_seq' => $peserta->last_client_seq,
            'waktu_selesai' => $peserta->waktu_selesai?->toIso8601String(),
        ]);
    }

    /**
     * Peserta yang menjadi tujuan autosave. Seorang siswa punya satu baris peserta untuk tiap jadwal yang ia ikuti,
     * jadi baris terbaru belum tentu ujian yang sedang dikerjakan: yang berjalan didahulukan, lalu yang baru selesai.
     */
    private function pesertaUjianBerjalan(int $siswaId): ?PesertaUjian
    {
        return PesertaUjian::query()
            ->where('siswa_id', $siswaId)
            ->orderByRaw("case status when 'mengerjakan' then 0 when 'terkunci' then 1 when 'selesai' then 2 else 3 end")
            ->latest('updated_at')
            ->latest('id')
            ->first();
    }

    private function normalisasiJawaban(PesertaUjian $peserta, int $soalId, ?string $tipe, mixed $jawaban): mixed
    {
        $opsiMap = $peserta->urutan_opsi[$soalId]['options'] ?? [];

        // Benar/salah disimpan baku sebagai 'B'/'S' (sama dengan kunci), apa pun yang dikirim klien.
        if ($tipe === 'benar_salah' && is_array($jawaban)) {
            $normalized = [];
            foreach ($jawaban as $statementId => $value) {
                $statementNumber = $opsiMap[$statementId]['answer'] ?? $statementId;
                $normalized[(string) $statementNumber] = PenilaianService::normalisasiBenarSalah($value) ?? strtoupper((string) $value);
            }

            return $normalized;
        }

        if ($opsiMap === []) {
            return $jawaban;
        }

        if ($tipe === 'pg') {
            return $opsiMap[$jawaban]['answer'] ?? $jawaban;
        }

        if ($tipe === 'pg_kompleks' && is_array($jawaban)) {
            return array_map(fn ($opsiId) => $opsiMap[$opsiId]['answer'] ?? $opsiId, $jawaban);
        }

        if ($tipe === 'menjodohkan' && is_array($jawaban)) {
            $normalized = [];
            foreach ($jawaban as $kiriId => $kananId) {
                $kiri = $opsiMap[$kiriId]['answer'] ?? $kiriId;
                $kanan = $opsiMap[$kananId]['answer'] ?? $kananId;
                $normalized[$kiri] = $kanan;
            }

            return $normalized;
        }

        return $jawaban;
    }

    private function jawabanUntukSiswa(PesertaUjian $peserta, int $soalId, ?string $tipe, mixed $jawaban): mixed
    {
        $opsiMap = $peserta->urutan_opsi[$soalId]['options'] ?? [];

        // Layar siswa memakai 'BENAR'/'SALAH'; penyimpanan baku memakai 'B'/'S'.
        $keTampilan = function (mixed $nilai): mixed {
            return match (PenilaianService::normalisasiBenarSalah($nilai)) {
                'B' => 'BENAR',
                'S' => 'SALAH',
                default => $nilai,
            };
        };

        if ($opsiMap === []) {
            if ($tipe === 'benar_salah' && is_array($jawaban)) {
                return array_map($keTampilan, $jawaban);
            }

            return $jawaban;
        }

        $jawabanKeId = [];
        foreach ($opsiMap as $opaqueId => $opsi) {
            $jawabanKeId[(string) $opsi['answer']] = $opaqueId;
        }

        if ($tipe === 'pg') {
            return $jawabanKeId[(string) $jawaban] ?? $jawaban;
        }

        if ($tipe === 'pg_kompleks' && is_array($jawaban)) {
            return array_map(fn ($label) => $jawabanKeId[(string) $label] ?? $label, $jawaban);
        }

        if ($tipe === 'benar_salah' && is_array($jawaban)) {
            $normalized = [];
            foreach ($jawaban as $statementNumber => $value) {
                $normalized[$jawabanKeId[(string) $statementNumber] ?? $statementNumber] = $keTampilan($value);
            }

            return $normalized;
        }

        if ($tipe === 'menjodohkan' && is_array($jawaban)) {
            $normalized = [];
            foreach ($jawaban as $left => $right) {
                $normalized[$jawabanKeId[(string) $left] ?? $left] = $jawabanKeId[(string) $right] ?? $right;
            }

            return $normalized;
        }

        return $jawaban;
    }

    /**
     * Submit manual oleh siswa (FR-BE-66).
     */
    public function submit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'alasan' => ['nullable', 'string', 'in:waktu_habis'],
            'peserta_id' => ['nullable', 'integer'],
        ]);
        $siswaId = (int) $request->user()->siswa?->id;
        $berjalan = ['mengerjakan', 'terkunci'];
        $peserta = isset($validated['peserta_id'])
            ? PesertaUjian::where('siswa_id', $siswaId)->whereIn('status', $berjalan)->find($validated['peserta_id'])
            : $this->pesertaSaatIni($siswaId, $berjalan);

        if (! $peserta) {
            return response()->json(['error' => ['code' => 'ALREADY_SUBMITTED', 'message' => 'Ujian sudah diselesaikan.']], 422);
        }

        $waktuHabis = isset($validated['alasan']);

        // Hitung mundur di perangkat bisa meleset; pengiriman otomatis hanya diterima bila waktu di server memang habis.
        if ($waktuHabis && $peserta->waktu_selesai && Carbon::now()->addSeconds(5)->lessThan($peserta->waktu_selesai)) {
            return response()->json(['error' => ['code' => 'WAKTU_BELUM_HABIS', 'message' => 'Waktu ujian masih tersisa.']], 409);
        }

        $this->prosesSubmit($peserta, $waktuHabis, $request);

        // Siswa HANYA menerima pesan selesai tanpa nilai / skor / pembahasan (FR-BE-69)
        return response()->json([
            'message' => 'Ujian selesai. Terima kasih telah mengerjakan dengan jujur.',
            'status' => 'selesai',
        ]);
    }

    /**
     * Logika internal submit dan hitung nilai otomatis.
     */
    private function prosesSubmit(PesertaUjian $peserta, bool $waktuHabis = false, ?Request $request = null): void
    {
        $sesiRuangId = DB::transaction(function () use ($peserta, $waktuHabis, $request): ?int {
            $peserta = PesertaUjian::query()->whereKey($peserta->id)->lockForUpdate()->first();

            if (! $peserta || $peserta->status === 'selesai') {
                return null;
            }

            if (! in_array($peserta->status, ['mengerjakan', 'terkunci'], true)) {
                return null;
            }

            $peserta->update(['status' => 'selesai']);
            $this->auditLog->record(
                $request?->user(),
                $waktuHabis ? 'ujian.dikirim_otomatis' : 'ujian.disubmit',
                'peserta_ujian',
                $peserta->id,
                $waktuHabis ? ['alasan' => 'waktu_habis'] : [],
                $request,
            );

            return $peserta->sesi_ruang_id;
        });

        if ($sesiRuangId) {
            app(PenilaianService::class)->nilaiSekarang($peserta->id);
            event(new PesertaStatusChanged($peserta->id, $sesiRuangId, 'selesai'));
            event(new PesertaSubmitted($peserta->id, $sesiRuangId));
            if ($waktuHabis) {
                event(new WaktuHabis($peserta->id));
            }
        }
    }
}
