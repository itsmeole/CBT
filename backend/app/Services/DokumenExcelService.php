<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Menyusun dokumen cetak (daftar hadir, rekap nilai) menjadi berkas Excel. Setiap lembar kerja memuat judul,
 * blok keterangan, lalu tabel; semuanya diatur agar langsung bisa dicetak pada kertas A4.
 *
 * Bentuk satu lembar: ['nama' => string, 'judul' => string, 'keterangan' => list<array{0: string, 1: string}> (label, isi),
 * 'kolom' => list<array{0: string, 1: int}> (judul kolom, lebar), 'baris' => list<list<scalar|null>>,
 * 'catatan' => ?string (ditampilkan bila tabel kosong), 'tinggi_baris' => ?int].
 */
class DokumenExcelService
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * @param  list<array<string, mixed>>  $lembar
     */
    public function render(array $lembar): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);
        $namaTerpakai = [];

        foreach ($lembar as $data) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($this->namaSheetUnik((string) ($data['nama'] ?? 'Lembar'), $namaTerpakai));
            $this->isiLembar($sheet, $data);
        }
        if ($spreadsheet->getSheetCount() === 0) {
            $spreadsheet->createSheet()->setTitle('Kosong');
        }
        $spreadsheet->setActiveSheetIndex(0);

        $temp = tempnam(sys_get_temp_dir(), 'dok');
        try {
            (new Xlsx($spreadsheet))->save($temp);

            return (string) file_get_contents($temp);
        } finally {
            @unlink($temp);
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isiLembar(Worksheet $sheet, array $data): void
    {
        $kolom = $data['kolom'];
        $jumlahKolom = count($kolom);
        $hurufAkhir = $this->huruf($jumlahKolom);

        $sheet->setCellValue('A1', (string) $data['judul']);
        $sheet->mergeCells("A1:{$hurufAkhir}1");
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $baris = 3;

        foreach ($data['keterangan'] ?? [] as $item) {
            // Label menempati kolom A-B, isi menempati kolom C sampai akhir.
            $sheet->setCellValueExplicit("A{$baris}", (string) ($item[0] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$baris}", (string) ($item[1] ?? ''), DataType::TYPE_STRING);
            $sheet->mergeCells("A{$baris}:B{$baris}");
            $sheet->mergeCells("C{$baris}:{$hurufAkhir}{$baris}");
            $sheet->getStyle("A{$baris}")->getFont()->setBold(true);
            $sheet->getStyle("C{$baris}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            $baris++;
        }
        $baris++;

        $awalTabel = $baris;
        foreach ($kolom as $index => [$judulKolom, $lebar]) {
            $huruf = $this->huruf($index + 1);
            $sheet->setCellValueExplicit("{$huruf}{$baris}", (string) $judulKolom, DataType::TYPE_STRING);
            $sheet->getColumnDimension($huruf)->setWidth((float) $lebar);
        }
        $sheet->getStyle("A{$baris}:{$hurufAkhir}{$baris}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'E5E7EB']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $baris++;

        $barisData = $data['baris'] ?? [];
        if ($barisData === []) {
            $sheet->setCellValueExplicit("A{$baris}", (string) ($data['catatan'] ?? 'Tidak ada data.'), DataType::TYPE_STRING);
            $sheet->mergeCells("A{$baris}:{$hurufAkhir}{$baris}");
            $baris++;
        }
        foreach ($barisData as $nilai) {
            foreach (array_values($nilai) as $index => $isi) {
                $huruf = $this->huruf($index + 1);
                if (is_int($isi) || is_float($isi)) {
                    $sheet->setCellValue("{$huruf}{$baris}", $isi);
                } else {
                    // Nama/NIS selalu teks: nilai yang diawali "=" atau angka nol di depan tidak boleh berubah.
                    $sheet->setCellValueExplicit("{$huruf}{$baris}", (string) ($isi ?? ''), DataType::TYPE_STRING);
                }
            }
            if (! empty($data['tinggi_baris'])) {
                $sheet->getRowDimension($baris)->setRowHeight((float) $data['tinggi_baris']);
            }
            $baris++;
        }
        $akhirTabel = $baris - 1;

        $sheet->getStyle("A{$awalTabel}:{$hurufAkhir}{$akhirTabel}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle("A{$awalTabel}:A{$akhirTabel}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->freezePane('A'.($awalTabel + 1));

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($awalTabel, $awalTabel);
        $sheet->getPageSetup()->setHorizontalCentered(true);
        $sheet->getPageMargins()->setTop(0.6)->setBottom(0.6)->setLeft(0.5)->setRight(0.5);
        $sheet->setShowGridlines(false);
        $sheet->getSheetView()->setZoomScale(100);
        $sheet->getPageSetup()->setFitToPage(true);
    }

    /**
     * @param  array<string, true>  $terpakai
     */
    private function namaSheetUnik(string $nama, array &$terpakai): string
    {
        $bersih = trim((string) preg_replace('/[\\\\\/\?\*\[\]:]+/', ' ', $nama));
        $bersih = mb_substr($bersih !== '' ? $bersih : 'Lembar', 0, 28);
        $kandidat = $bersih;
        $urut = 2;
        while (isset($terpakai[mb_strtolower($kandidat)])) {
            $kandidat = mb_substr($bersih, 0, 25).' '.$urut++;
        }
        $terpakai[mb_strtolower($kandidat)] = true;

        return $kandidat;
    }

    private function huruf(int $nomor): string
    {
        return Coordinate::stringFromColumnIndex($nomor);
    }
}
