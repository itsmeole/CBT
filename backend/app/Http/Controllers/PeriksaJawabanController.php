<?php

namespace App\Http\Controllers;

use App\Models\BankSoal;
use App\Models\JadwalUjian;
use App\Models\PesertaUjian;
use App\Services\OtorisasiCbtService;
use App\Services\PengerjaanUjianService;
use App\Services\PenilaianService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Halaman periksa jawaban: guru/operator melihat jawaban setiap siswa berdampingan dengan kunci,
 * skor tersimpan, dan skor hasil hitung ulang (untuk mendeteksi kesalahan logika penilaian).
 */
class PeriksaJawabanController extends Controller
{
    public function __construct(
        private readonly OtorisasiCbtService $otorisasi,
        private readonly PenilaianService $penilaian,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'jadwal_id' => ['required', 'integer', 'exists:jadwal_ujian,id'],
            'kelas_id' => ['nullable', 'integer', 'exists:kelas,id'],
        ]);
        $jadwal = JadwalUjian::findOrFail($validated['jadwal_id']);
        $kelasId = isset($validated['kelas_id']) ? (int) $validated['kelas_id'] : null;

        if (! $this->boleh($request, $jadwal, $kelasId)) {
            return $this->error('FORBIDDEN', 'Anda tidak mengampu mapel atau kelas pada jadwal ini.', 403);
        }

        $sesiIds = $jadwal->sesiRuang()->pluck('id')->all();
        app(PengerjaanUjianService::class)->submitKedaluwarsa($sesiIds);
        $this->penilaian->nilaiYangBelumDihitung($sesiIds);

        $query = PesertaUjian::query()
            ->with(['siswa.user', 'siswa.kelas', 'nilai'])
            ->whereIn('sesi_ruang_id', $jadwal->sesiRuang()->select('id'))
            ->whereIn('status', ['mengerjakan', 'selesai', 'terkunci']);

        if ($request->user()->role === 'guru') {
            $kelasDiampu = $request->user()->guru->guruMapel()
                ->where('mapel_id', $jadwal->mapel_id)
                ->where('tahun_ajaran_id', $jadwal->tahun_ajaran_id)
                ->when($kelasId !== null, fn ($q) => $q->where('kelas_id', $kelasId))
                ->pluck('kelas_id');
            $query->whereHas('siswa', fn ($q) => $q->whereIn('kelas_id', $kelasDiampu));
        } elseif ($kelasId !== null) {
            $query->whereHas('siswa', fn ($q) => $q->where('kelas_id', $kelasId));
        }

        $data = $query->orderBy('id')->get()->map(fn (PesertaUjian $p): array => [
            'peserta_id' => $p->id,
            'nama_siswa' => $p->siswa?->user?->name,
            'nis' => $p->siswa?->nis,
            'kelas' => $p->siswa?->kelas?->nama,
            'status' => $p->status,
            'status_nilai' => $p->nilai?->status,
            'total' => $p->nilai?->total,
            'maksimal' => $p->nilai?->maksimal,
            'nilai_akhir' => $p->nilai?->nilai_akhir,
        ])->values();

        return response()->json(['data' => $data]);
    }

    public function show(Request $request, int $pesertaId): JsonResponse
    {
        $peserta = PesertaUjian::query()
            ->with(['siswa.user', 'siswa.kelas', 'nilai', 'jawaban', 'sesiRuang.jadwalUjian'])
            ->findOrFail($pesertaId);
        $jadwal = $peserta->sesiRuang->jadwalUjian;

        if (! $this->boleh($request, $jadwal, $peserta->siswa?->kelas_id)) {
            return $this->error('FORBIDDEN', 'Anda tidak mengampu mapel atau kelas peserta ini.', 403);
        }

        if ($peserta->status === 'selesai' && $peserta->nilai === null && $this->penilaian->nilaiSekarang($peserta->id)) {
            $peserta->load(['nilai', 'jawaban']);
        }

        $soalIds = $jadwal->soal_snapshot
            ?? $jadwal->paketSoal->items()->orderBy('urutan')->pluck('bank_soal_id')->all();
        $soalList = BankSoal::query()->with('opsiSoal')->whereIn('id', $soalIds)->get()->keyBy('id');
        $bobot = $this->penilaian->bobotPerSoal($jadwal, $soalList);
        $jawabanMap = $peserta->jawaban->keyBy('bank_soal_id');

        // Urutan sesuai yang dilihat siswa; bila belum tersimpan, pakai urutan jadwal.
        $urutan = is_array($peserta->urutan_soal) && $peserta->urutan_soal !== [] ? $peserta->urutan_soal : $soalIds;

        // Skor tersimpan baru bermakna setelah ujian selesai dinilai; selama mengerjakan nilainya masih bawaan 0.
        $sudahDinilai = $peserta->status === 'selesai' && $peserta->nilai !== null;

        $butir = [];
        $ringkasan = ['benar' => 0, 'sebagian' => 0, 'salah' => 0, 'kosong' => 0, 'menunggu_koreksi' => 0, 'tidak_sinkron' => 0];
        $nomor = 1;
        foreach ($urutan as $soalId) {
            $soal = $soalList->get($soalId);
            if (! $soal) {
                continue;
            }
            $item = $this->susunButir($soal, $jawabanMap->get($soal->id), (string) ($bobot[$soal->id] ?? '1.00'), $sudahDinilai);
            $item['nomor'] = $nomor++;
            $ringkasan[$item['status']]++;
            if ($item['tidak_sinkron']) {
                $ringkasan['tidak_sinkron']++;
            }
            $butir[] = $item;
        }

        return response()->json(['data' => [
            'peserta' => [
                'peserta_id' => $peserta->id,
                'nama_siswa' => $peserta->siswa?->user?->name,
                'nis' => $peserta->siswa?->nis,
                'kelas' => $peserta->siswa?->kelas?->nama,
                'status' => $peserta->status,
                'status_nilai' => $peserta->nilai?->status,
                'total' => $peserta->nilai?->total,
                'maksimal' => $peserta->nilai?->maksimal,
                'nilai_akhir' => $peserta->nilai?->nilai_akhir,
            ],
            'ringkasan' => $ringkasan,
            'butir' => $butir,
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function susunButir(BankSoal $soal, mixed $jawabanRecord, string $skorMaksimal, bool $sudahDinilai): array
    {
        $jawaban = $jawabanRecord?->jawaban;
        $kunci = $soal->kunci;
        $opsi = $soal->opsiSoal->sortBy('urutan')->values();
        $rincian = [];

        switch ($soal->tipe) {
            case 'pg':
                $dipilih = $this->labelTunggal($jawaban);
                $kunciLabel = $this->labelTunggal($kunci);
                $rincian = $opsi->map(fn ($o): array => [
                    'label' => chr(64 + (int) $o->urutan),
                    'konten' => $o->konten,
                    'dipilih' => $dipilih === chr(64 + (int) $o->urutan),
                    'kunci' => $kunciLabel === chr(64 + (int) $o->urutan),
                ])->all();
                break;

            case 'pg_kompleks':
                $dipilih = array_map(fn ($v): string => strtoupper(trim((string) $v)), is_array($jawaban) ? $jawaban : []);
                $kunciList = array_map(fn ($v): string => strtoupper(trim((string) $v)), is_array($kunci) ? $kunci : []);
                $rincian = $opsi->map(fn ($o): array => [
                    'label' => chr(64 + (int) $o->urutan),
                    'konten' => $o->konten,
                    'dipilih' => in_array(chr(64 + (int) $o->urutan), $dipilih, true),
                    'kunci' => in_array(chr(64 + (int) $o->urutan), $kunciList, true),
                ])->all();
                break;

            case 'benar_salah':
                $rincian = $opsi->map(function ($o) use ($jawaban, $kunci): array {
                    $dijawab = PenilaianService::normalisasiBenarSalah(is_array($jawaban) ? ($jawaban[(string) $o->urutan] ?? null) : null);
                    $kunciBS = PenilaianService::normalisasiBenarSalah(is_array($kunci) ? ($kunci[(string) $o->urutan] ?? null) : null);

                    return [
                        'label' => (string) $o->urutan,
                        'konten' => $o->konten,
                        'jawaban' => $dijawab,
                        'kunci' => $kunciBS,
                        'benar' => $dijawab !== null && $dijawab === $kunciBS,
                    ];
                })->all();
                break;

            case 'menjodohkan':
                $kanan = $opsi->where('sisi', 'kanan')->values();
                $kontenKanan = fn (mixed $label): ?string => is_string($label) || is_int($label)
                    ? $kanan->first(fn ($o): bool => chr(96 + (int) $o->urutan) === strtolower(trim((string) $label)))?->konten
                    : null;
                $rincian = $opsi->where('sisi', 'kiri')->values()->map(function ($o) use ($jawaban, $kunci, $kontenKanan): array {
                    $dijawab = is_array($jawaban) ? ($jawaban[(string) $o->urutan] ?? null) : null;
                    $kunciLabel = is_array($kunci) ? ($kunci[(string) $o->urutan] ?? null) : null;

                    return [
                        'label' => (string) $o->urutan,
                        'konten' => $o->konten,
                        'jawaban' => $dijawab === null ? null : $kontenKanan($dijawab),
                        'kunci' => $kunciLabel === null ? null : $kontenKanan($kunciLabel),
                        'benar' => $dijawab !== null && strtolower(trim((string) $dijawab)) === strtolower(trim((string) $kunciLabel)),
                    ];
                })->all();
                break;
        }

        $sudahMenjawab = $this->adaJawaban($jawaban);
        $skorTersimpan = $jawabanRecord?->skor;

        if ($soal->tipe === 'essay') {
            $dikoreksi = $jawabanRecord?->dikoreksi_oleh !== null;
            $skor = $dikoreksi ? (string) $skorTersimpan : '0.00';
            $status = ! $sudahMenjawab ? 'kosong' : ($dikoreksi ? $this->statusDariSkor($skor, $skorMaksimal) : 'menunggu_koreksi');
            $tidakSinkron = false;
        } else {
            $skor = $this->penilaian->hitungSkorSoal($soal->tipe, $jawaban, $kunci, $skorMaksimal, count($opsi));
            $status = ! $sudahMenjawab ? 'kosong' : $this->statusDariSkor($skor, $skorMaksimal);
            $tidakSinkron = $sudahDinilai && $skorTersimpan !== null
                && $this->penilaian->nilaiKeSatuanDesimal($skorTersimpan) !== $this->penilaian->nilaiKeSatuanDesimal($skor);
        }

        return [
            'soal_id' => (int) $soal->id,
            'tipe' => $soal->tipe,
            'konten' => $soal->konten,
            'rincian' => $rincian,
            'jawaban_teks' => $soal->tipe === 'essay' ? (is_string($jawaban) ? $jawaban : null) : null,
            'kunci_teks' => $soal->tipe === 'essay' && is_string($kunci) ? $kunci : null,
            'rubrik' => $soal->tipe === 'essay' ? $soal->rubrik : null,
            'catatan' => $jawabanRecord?->catatan_koreksi,
            'skor' => $skor,
            'skor_tersimpan' => $skorTersimpan,
            'skor_maksimal' => $skorMaksimal,
            'status' => $status,
            'tidak_sinkron' => $tidakSinkron,
        ];
    }

    private function statusDariSkor(string $skor, string $maksimal): string
    {
        $nilai = $this->penilaian->nilaiKeSatuanDesimal($skor);
        if ($nilai <= 0) {
            return 'salah';
        }

        return $nilai >= $this->penilaian->nilaiKeSatuanDesimal($maksimal) ? 'benar' : 'sebagian';
    }

    private function labelTunggal(mixed $nilai): ?string
    {
        $teks = strtoupper(trim(is_array($nilai) ? (string) reset($nilai) : (string) $nilai));

        return $teks === '' ? null : $teks;
    }

    private function adaJawaban(mixed $jawaban): bool
    {
        if (is_array($jawaban)) {
            return $jawaban !== [];
        }

        return $jawaban !== null && trim((string) $jawaban) !== '';
    }

    private function boleh(Request $request, JadwalUjian $jadwal, ?int $kelasId): bool
    {
        return $request->user()->role === 'operator'
            || $this->otorisasi->bolehAksesMapelKelas($request->user(), $jadwal, $kelasId);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
