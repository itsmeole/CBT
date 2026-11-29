<?php

namespace App\Http\Controllers;

use App\Services\AuditLogService;
use App\Services\ExcelService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ExcelController extends Controller
{
    public function __construct(
        private readonly ExcelService $excelService,
        private readonly AuditLogService $auditLog,
    ) {}

    /** Tahun ajaran hanya boleh diubah Superadmin (sama seperti pengelolaan manual di Master Data). */
    private function tolakBilaTidakBerhak(Request $request, string $jenis): ?JsonResponse
    {
        if ($jenis === 'tahun_ajaran' && $request->user()->role !== 'superadmin') {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Hanya Superadmin yang dapat mengimpor tahun ajaran.']], 403);
        }

        return null;
    }

    public function template(string $jenis): BinaryFileResponse|JsonResponse
    {
        try {
            $filePath = $this->excelService->generateTemplate($jenis);

            return response()->download($filePath, "template_{$jenis}.xlsx")->deleteFileAfterSend(true);
        } catch (Exception $e) {
            return response()->json(['error' => ['code' => 'BAD_REQUEST', 'message' => $e->getMessage()]], 400);
        }
    }

    public function preview(Request $request, string $jenis): JsonResponse
    {
        if ($ditolak = $this->tolakBilaTidakBerhak($request, $jenis)) {
            return $ditolak;
        }
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls|max:10240',
        ]);

        try {
            $result = $this->excelService->preview($jenis, $request->file('file'));

            return response()->json([
                'data' => $result,
                'message' => 'File berhasil divalidasi.',
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => ['code' => 'IMPORT_ERROR', 'message' => $e->getMessage()]], 400);
        }
    }

    /**
     * Simpan satu kelompok baris (maks. 50) langsung di request ini. Frontend mengirim kelompok demi kelompok dan
     * menampilkan kemajuan; tidak bergantung pada worker antrean. Setiap kelompok disimpan dalam satu transaksi,
     * dan impor bersifat upsert sehingga mengulang impor tidak menggandakan data.
     */
    public function commit(Request $request, string $jenis): JsonResponse
    {
        $request->validate([
            'items' => 'required|array|min:1|max:50',
        ]);

        if (! in_array($jenis, ExcelService::JENIS, true)) {
            return response()->json(['error' => ['code' => 'BAD_REQUEST', 'message' => 'Jenis data master tidak valid.']], 400);
        }
        if ($ditolak = $this->tolakBilaTidakBerhak($request, $jenis)) {
            return $ditolak;
        }

        // Hash password puluhan siswa memerlukan beberapa detik.
        @set_time_limit(180);

        try {
            $jumlah = $this->excelService->commit($jenis, $request->input('items'));
        } catch (Exception $e) {
            return response()->json(['error' => ['code' => 'IMPORT_ERROR', 'message' => $e->getMessage()]], 422);
        }

        $this->auditLog->record($request->user(), 'import.excel.disimpan', 'import_excel', null, [
            'jenis' => $jenis,
            'jumlah_baris' => $jumlah,
        ], $request);

        return response()->json([
            'message' => "Berhasil mengimpor {$jumlah} data {$jenis}.",
            'data' => ['imported_count' => $jumlah],
        ]);
    }

    /**
     * Unduh data master sebagai Excel dengan kolom yang sama seperti template impor. Pengguna wajib
     * memasukkan ulang password akunnya; password akun siswa/guru tidak ikut diekspor (tersimpan sebagai hash).
     */
    public function export(Request $request, string $jenis): BinaryFileResponse|JsonResponse
    {
        if (! in_array($jenis, ExcelService::JENIS, true)) {
            return response()->json([
                'error' => ['code' => 'BAD_REQUEST', 'message' => 'Jenis data master tidak valid untuk diekspor.'],
            ], 400);
        }

        $request->validate(['password' => ['required', 'string', 'max:255']], ['password.required' => 'Password wajib diisi.']);
        if (! Hash::check((string) $request->input('password'), $request->user()->password)) {
            $this->auditLog->record($request->user(), 'master_data.export_ditolak', $jenis, null, [], $request);

            return response()->json(['error' => [
                'code' => 'VALIDATION_ERROR',
                'message' => 'Password salah.',
                'details' => ['password' => ['Password salah.']],
            ]], 422);
        }

        $filePath = $this->excelService->export($jenis);
        $this->auditLog->record(
            $request->user(),
            'master_data.export_excel',
            $jenis,
            null,
            [],
            $request,
        );

        return response()->download($filePath, 'data_'.$jenis.'.xlsx')->deleteFileAfterSend(true);
    }
}
