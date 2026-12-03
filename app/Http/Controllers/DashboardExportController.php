<?php

namespace App\Http\Controllers;

use App\Exports\LaporanExport;
use App\Services\ActivityLogger;
use App\Services\LaporanService;
use App\Support\PesanValidasi;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Export ringkasan dashboard dengan pembatasan data sesuai role pengguna. */
class DashboardExportController extends Controller
{
    public function __construct(private LaporanService $laporanService) {}

    public function pdf(Request $request): Response
    {
        $laporan = $this->laporan($request);
        ActivityLogger::catat('dashboard.pdf', $laporan['periode']);

        return Pdf::loadView('laporan.pdf', $laporan + [
            'dicetakOleh' => $request->user()->nama,
            'dicetakPada' => now(),
        ])->setPaper('a4', 'landscape')->download($this->namaBerkas('pdf'));
    }

    public function excel(Request $request): BinaryFileResponse
    {
        $laporan = $this->laporan($request);
        ActivityLogger::catat('dashboard.excel', $laporan['periode']);

        return Excel::download(new LaporanExport($laporan), $this->namaBerkas('xlsx'));
    }

    private function laporan(Request $request): array
    {
        $filter = $request->validate([
            'dari' => ['nullable', 'date'],
            'sampai' => ['nullable', 'date', 'after_or_equal:dari'],
        ], PesanValidasi::pesan(), PesanValidasi::atribut());

        return $this->laporanService->bangun([
            'dari' => $filter['dari'] ?? null,
            'sampai' => $filter['sampai'] ?? null,
            'layanan' => null,
        ], $request->user());
    }

    private function namaBerkas(string $ekstensi): string
    {
        return 'dashboard-'.now()->format('Ymd-His').'.'.$ekstensi;
    }
}
