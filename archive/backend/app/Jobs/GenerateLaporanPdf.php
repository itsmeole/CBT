<?php

namespace App\Jobs;

use App\Models\GuruMapel;
use App\Models\JadwalUjian;
use App\Models\LaporanPdf;
use App\Models\PesertaUjian;
use App\Models\SesiRuang;
use App\Services\DokumenExcelService;
use App\Services\PengerjaanUjianService;
use App\Services\PenilaianService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Membuat dokumen cetak (daftar hadir, rekap nilai) sebagai berkas Excel. Nama kelas dipertahankan dari versi PDF
 * agar tabel, rute, dan data riwayat tidak perlu dimigrasi.
 */
class GenerateLaporanPdf implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $laporanId) {}

    public function handle(): void
    {
        $laporan = LaporanPdf::query()->findOrFail($this->laporanId);
        $laporan->update(['status' => 'processing']);

        $lembar = match ($laporan->jenis) {
            'daftar-hadir' => $this->daftarHadir($laporan),
            'daftar-hadir-semua' => $this->daftarHadirSemuaRuang($laporan),
            'rekap-nilai' => $this->rekapNilai($laporan),
            default => throw new \LogicException('Jenis laporan tidak dikenal.'),
        };

        $path = 'reports/'.$laporan->id.'-'.Str::uuid().'.xlsx';
        $stored = Storage::disk('local')->put($path, app(DokumenExcelService::class)->render($lembar), 'private');
        if (! $stored) {
            Storage::disk('local')->delete($path);
            throw new \RuntimeException('Gagal menyimpan berkas laporan pada disk privat.');
        }
        $laporan->update(['status' => 'completed', 'file_path' => $path]);
    }

    public function failed(?Throwable $exception): void
    {
        LaporanPdf::query()->whereKey($this->laporanId)->update(['status' => 'failed']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function daftarHadir(LaporanPdf $laporan): array
    {
        $sesi = SesiRuang::query()->with($this->relasiDaftarHadir())->findOrFail($laporan->sesi_ruang_id);

        return [$this->lembarDaftarHadir($sesi)];
    }

    /**
     * Satu berkas berisi daftar hadir setiap ruang pada sebuah jadwal ujian (satu lembar kerja per ruang/sesi).
     *
     * @return list<array<string, mixed>>
     */
    private function daftarHadirSemuaRuang(LaporanPdf $laporan): array
    {
        $jadwal = JadwalUjian::query()->findOrFail($laporan->jadwal_ujian_id);
        $sesiList = SesiRuang::query()
            ->with($this->relasiDaftarHadir())
            ->where('jadwal_ujian_id', $jadwal->id)
            ->orderBy('sesi_ke')
            ->orderBy('jam_mulai')
            ->orderBy('id')
            ->get();

        if ($sesiList->isEmpty()) {
            return [[
                'nama' => 'Daftar Hadir',
                'judul' => 'Daftar Hadir Peserta Ujian',
                'kolom' => [['No', 6], ['NIS', 16], ['Nama', 36], ['Kelas', 10], ['Tanda tangan', 24]],
                'baris' => [],
                'catatan' => 'Belum ada ruang/sesi dan penempatan peserta untuk jadwal ini.',
            ]];
        }

        // Ruang yang dipakai bersama beberapa ujian pada jam yang sama hanya dicetak sekali.
        $sudah = [];
        $lembar = [];
        foreach ($sesiList as $sesi) {
            $kunci = $sesi->ruang_id.'|'.$sesi->jam_mulai.'|'.$sesi->jam_akhir;
            if (isset($sudah[$kunci])) {
                continue;
            }
            $sudah[$kunci] = true;
            $lembar[] = $this->lembarDaftarHadir($sesi);
        }

        return $lembar;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function relasiDaftarHadir(): array
    {
        return [
            'ruang',
            'jadwalUjian.mapel',
            'pengawasSesi.guru.user',
            'pesertaUjian' => fn ($peserta) => $peserta->orderBy('id'),
            'pesertaUjian.siswa.user',
            'pesertaUjian.siswa.kelas',
        ];
    }

    /**
     * Satu lembar daftar hadir untuk satu ruang: keterangan singkat dan tabel nama siswa di ruang itu untuk ditandatangani.
     *
     * @return array<string, mixed>
     */
    private function lembarDaftarHadir(SesiRuang $sesi): array
    {
        $jadwal = $sesi->jadwalUjian;
        $tanggal = $jadwal?->tanggal?->locale('id')->translatedFormat('l, d F Y') ?? '-';
        $waktu = substr((string) $sesi->jam_mulai, 0, 5).' - '.substr((string) $sesi->jam_akhir, 0, 5);

        // Ujian lain yang berbagi ruang dan jam yang sama (kelas/mapel berbeda) digabung dalam satu lembar.
        $serumpun = SesiRuang::query()
            ->with($this->relasiDaftarHadir())
            ->where('ruang_id', $sesi->ruang_id)
            ->where('jam_mulai', $sesi->jam_mulai)
            ->where('jam_akhir', $sesi->jam_akhir)
            ->whereHas('jadwalUjian', fn ($j) => $j->whereDate('tanggal', $jadwal?->tanggal))
            ->orderBy('id')
            ->get();
        if ($serumpun->isEmpty()) {
            $serumpun = collect([$sesi]);
        }
        $gabungan = $serumpun->count() > 1;
        $pengawas = $serumpun->flatMap(fn (SesiRuang $s) => $s->pengawasSesi->map(fn ($p) => $p->guru?->user?->name))->filter()->unique()->implode(', ');

        $baris = $serumpun->flatMap(fn (SesiRuang $s) => $s->pesertaUjian->map(fn (PesertaUjian $item): array => ['peserta' => $item, 'mapel' => $s->jadwalUjian?->mapel?->nama]));
        $baris = $baris->sortBy(fn (array $b): string => ($b['peserta']->siswa?->kelas?->nama ?? '').'|'.($b['peserta']->siswa?->user?->name ?? ''))->values();

        $data = [];
        foreach ($baris as $index => $b) {
            $item = $b['peserta'];
            $data[] = array_merge(
                [$index + 1, (string) $item->siswa?->nis, (string) $item->siswa?->user?->name, (string) $item->siswa?->kelas?->nama],
                $gabungan ? [(string) $b['mapel']] : [],
                [''],
            );
        }
        $namaUjian = $gabungan
            ? $serumpun->map(fn (SesiRuang $s): string => ($s->jadwalUjian?->mapel?->nama ?? '-'))->unique()->implode(', ')
            : ($jadwal?->nama.' - '.$jadwal?->mapel?->nama);

        return [
            'nama' => (string) ($sesi->ruang?->nama ?? 'Ruang'),
            'judul' => 'Daftar Hadir Peserta Ujian',
            'keterangan' => [
                ['Ujian', $namaUjian],
                ['Ruang', (string) $sesi->ruang?->nama],
                ['Hari / tanggal', $tanggal],
                ['Waktu', $waktu],
                ['Pengawas', $pengawas !== '' ? $pengawas : '-'],
            ],
            'kolom' => array_merge(
                [['No', 6], ['NIS', 16], ['Nama', 36], ['Kelas', 10]],
                $gabungan ? [['Mapel', 24]] : [],
                [['Tanda tangan', 24]],
            ),
            'baris' => $data,
            'catatan' => 'Belum ada siswa yang ditempatkan di ruang ini.',
            'tinggi_baris' => 22,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rekapNilai(LaporanPdf $laporan): array
    {
        $jadwal = JadwalUjian::query()->with('mapel')->findOrFail($laporan->jadwal_ujian_id);
        $penilaian = app(PenilaianService::class);
        $sesiIds = $jadwal->sesiRuang()->pluck('id')->all();
        app(PengerjaanUjianService::class)->submitKedaluwarsa($sesiIds);
        $penilaian->nilaiYangBelumDihitung($sesiIds);
        $peserta = PesertaUjian::query()->with(['siswa.user', 'siswa.kelas', 'nilai'])
            ->whereIn('sesi_ruang_id', $sesiIds)
            ->orderBy('id')
            ->when($laporan->kelas_id, fn ($query) => $query->whereHas('siswa', fn ($siswa) => $siswa->where('kelas_id', $laporan->kelas_id)));
        if ($laporan->peminta?->role === 'guru') {
            $kelasDiampu = GuruMapel::query()
                ->where('guru_id', $laporan->peminta->guru?->id)
                ->where('mapel_id', $jadwal->mapel_id)
                ->where('tahun_ajaran_id', $jadwal->tahun_ajaran_id)
                ->when($laporan->kelas_id, fn ($query) => $query->where('kelas_id', $laporan->kelas_id))
                ->pluck('kelas_id');
            $peserta->whereHas('siswa', fn ($siswa) => $siswa->whereIn('kelas_id', $kelasDiampu));
        }
        $data = [];
        $maksimal = null;
        foreach ($peserta->with('sesiRuang.jadwalUjian')->get() as $index => $item) {
            $nilai = $item->nilai;
            $nol = $penilaian->nilaiTidakMengerjakan($item, $maksimal);
            $maksimal ??= $nol['maksimal'] ?? null;
            $data[] = [
                $index + 1,
                (string) $item->siswa?->nis,
                (string) $item->siswa?->user?->name,
                (string) $item->siswa?->kelas?->nama,
                $nol ? 0.0 : ($nilai?->nilai_akhir !== null ? (float) $nilai->nilai_akhir : '-'),
                $nol ? 'tidak mengerjakan' : (string) ($nilai?->status ?? 'belum dinilai'),
            ];
        }

        return [[
            'nama' => 'Rekap Nilai',
            'judul' => 'Rekap Nilai',
            'keterangan' => [['Ujian', (string) $jadwal->nama], ['Mata pelajaran', (string) $jadwal->mapel?->nama]],
            'kolom' => [['No', 6], ['NIS', 16], ['Nama', 36], ['Kelas', 10], ['Nilai akhir', 14], ['Status', 18]],
            'baris' => $data,
            'catatan' => 'Belum ada peserta pada jadwal ini.',
        ]];
    }
}
