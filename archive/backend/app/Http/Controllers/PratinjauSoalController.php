<?php

namespace App\Http\Controllers;

use App\Models\BankSoal;
use App\Models\Mapel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pratinjau tampilan siswa untuk seluruh bank soal sebuah mapel (Operator/Superadmin), tanpa jadwal/peserta.
 * Bentuk keluaran sama dengan `ujian/soal`: kunci, rubrik, dan skor tidak pernah ikut terkirim.
 */
class PratinjauSoalController extends Controller
{
    public function mapel(): JsonResponse
    {
        $data = Mapel::query()
            ->withCount('bankSoal')
            ->orderBy('nama')
            ->get()
            ->filter(fn (Mapel $m) => $m->bank_soal_count > 0)
            ->map(fn (Mapel $m) => ['id' => $m->id, 'kode' => $m->kode, 'nama' => $m->nama, 'jumlah_soal' => $m->bank_soal_count])
            ->values();

        return response()->json(['data' => $data]);
    }

    public function soal(Request $request): JsonResponse
    {
        $request->validate(['mapel_id' => ['required', 'integer', 'exists:mapel,id']]);

        $hasil = [];
        $nomor = 1;

        BankSoal::with('opsiSoal')->where('mapel_id', $request->integer('mapel_id'))->orderBy('id')->get()
            ->each(function (BankSoal $soal) use (&$hasil, &$nomor): void {
                $opsi = $soal->opsiSoal->sortBy('urutan')->values();
                $format = fn ($daftar) => $daftar->map(fn ($o) => ['id' => $o->id, 'konten' => $o->konten])->values()->all();

                $hasil[] = [
                    'nomor' => $nomor++,
                    'soal_id' => $soal->id,
                    'tipe' => $soal->tipe,
                    'konten' => $soal->konten,
                    'opsi' => $soal->tipe === 'menjodohkan'
                        ? ['kiri' => $format($opsi->where('sisi', 'kiri')), 'kanan' => $format($opsi->where('sisi', 'kanan'))]
                        : $format($opsi),
                ];
            });

        return response()->json(['data' => $hasil]);
    }
}
