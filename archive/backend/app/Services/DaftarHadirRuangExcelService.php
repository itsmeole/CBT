<?php

namespace App\Services;

use App\Models\PemetaanRuang;
use App\Models\TahunAjaran;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Daftar hadir per ruang yang bersumber dari pemetaan ruangan (tanpa jadwal/sesi), sehingga bisa dicetak
 * sebelum jadwal ujian dibuat. Satu lembar kerja per ruang; nomor urut mengikuti abjad nama dalam kelas.
 */
class DaftarHadirRuangExcelService
{
    public function __construct(private readonly DokumenExcelService $excel) {}

    /**
     * @return string isi berkas xlsx
     */
    public function render(TahunAjaran $tahun, ?int $ruangId = null, ?string $judul = null, ?CarbonInterface $tanggal = null): string
    {
        $pemetaan = PemetaanRuang::query()
            ->with(['ruang', 'siswa.user', 'siswa.kelas'])
            ->where('tahun_ajaran_id', $tahun->id)
            ->whereHas('siswa')
            ->when($ruangId, fn ($query) => $query->where('ruang_id', $ruangId))
            ->get()
            ->groupBy('ruang_id');

        $lembar = $pemetaan
            ->sortBy(fn ($baris) => $baris->first()->ruang?->nama ?? '')
            ->map(fn ($baris): array => $this->lembarRuang($baris, $tahun, $judul, $tanggal))
            ->values()
            ->all();

        if ($lembar === []) {
            $lembar = [[
                'nama' => 'Daftar Hadir',
                'judul' => 'Daftar Hadir Peserta Ujian',
                'kolom' => [['No', 6], ['NIS', 16], ['Nama', 36], ['Kelas', 10], ['Tanda tangan', 24]],
                'baris' => [],
                'catatan' => 'Belum ada siswa yang dipetakan ke ruang pada tahun ajaran ini.',
            ]];
        }

        return $this->excel->render($lembar);
    }

    /**
     * @param  Collection<int, PemetaanRuang>  $baris
     * @return array<string, mixed>
     */
    private function lembarRuang($baris, TahunAjaran $tahun, ?string $judul, ?CarbonInterface $tanggal): array
    {
        $ruang = $baris->first()->ruang;
        $namaRuang = trim(($ruang?->kode ? $ruang->kode.' - ' : '').($ruang?->nama ?? ''));
        $titik = '.....................................';

        $urut = $baris
            ->sortBy(fn (PemetaanRuang $p): string => ($p->siswa?->kelas?->nama ?? '').'|'.mb_strtolower((string) $p->siswa?->user?->name))
            ->values();

        $data = [];
        foreach ($urut as $index => $p) {
            $data[] = [$index + 1, (string) $p->siswa?->nis, (string) $p->siswa?->user?->name, (string) $p->siswa?->kelas?->nama, ''];
        }

        return [
            'nama' => $namaRuang !== '' ? $namaRuang : 'Ruang',
            'judul' => 'Daftar Hadir Peserta Ujian',
            'keterangan' => [
                ['Ujian', $judul !== null && $judul !== '' ? $judul : $titik],
                ['Ruang', $namaRuang],
                ['Hari / tanggal', $tanggal?->locale('id')->translatedFormat('l, d F Y') ?? $titik],
                ['Tahun ajaran', $tahun->nama.' (Semester '.$tahun->semester.')'],
                ['Pengawas', $titik],
                ['Jumlah peserta', (string) $urut->count()],
            ],
            'kolom' => [['No', 6], ['NIS', 16], ['Nama', 36], ['Kelas', 10], ['Tanda tangan', 24]],
            'baris' => $data,
            'catatan' => 'Belum ada siswa yang dipetakan ke ruang ini.',
            'tinggi_baris' => 22,
        ];
    }
}
