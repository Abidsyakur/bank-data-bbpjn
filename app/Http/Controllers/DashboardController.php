<?php

namespace App\Http\Controllers;

use App\Models\Dokumen;
use App\Models\Layanan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use App\Support\PesanValidasi;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user()->loadMissing('role');
        $filter = $request->validate([
            'dari' => ['nullable', 'date'],
            'sampai' => ['nullable', 'date', 'after_or_equal:dari'],
        ], PesanValidasi::pesan(), PesanValidasi::atribut());
        $filter = ['dari' => $filter['dari'] ?? null, 'sampai' => $filter['sampai'] ?? null];
        $terapkanTanggal = fn ($q) => $q
            ->when($filter['dari'], fn ($x) => $x->whereDate('tanggal', '>=', $filter['dari']))
            ->when($filter['sampai'], fn ($x) => $x->whereDate('tanggal', '<=', $filter['sampai']));

        // Rekap per layanan; admin hanya melihat layanan miliknya.
        $rekap = Layanan::untukUser($user)
            ->orderBy('nama')
            ->withCount([
                'dokumen as total' => fn ($q) => $terapkanTanggal($q),
                'dokumen as menunggu' => fn ($q) => $terapkanTanggal($q)->where('status', Dokumen::STATUS_MENUNGGU),
                'dokumen as selesai' => fn ($q) => $terapkanTanggal($q)->where('status', Dokumen::STATUS_SELESAI),
            ])
            ->get();

        $pengaduan = $rekap->where('is_pengaduan', true);

        // Hanya layanan tertentu yang melacak status; sisanya murni arsip.
        $berstatus = $rekap->where('butuh_tindak_lanjut', true)->values();
        $arsip = $rekap->where('butuh_tindak_lanjut', false)->values();

        // Persentase = selesai / (menunggu + selesai), hanya dari layanan yang melacak status.
        $dipantau = $berstatus->sum('menunggu') + $berstatus->sum('selesai');

        $ringkasan = [
            'total' => $rekap->sum('total'),
            'menunggu' => $berstatus->sum('menunggu'),
            'selesai' => $berstatus->sum('selesai'),
            'pengaduan' => $pengaduan->sum('total'),
            'pengaduan_menunggu' => $pengaduan->where('butuh_tindak_lanjut', true)->sum('menunggu'),
            'pengaduan_berstatus' => $pengaduan->where('butuh_tindak_lanjut', true)->isNotEmpty(),
            'ada_status' => $berstatus->isNotEmpty(),
            'dipantau' => $dipantau,
            'persen_selesai' => $dipantau > 0 ? (int) round($berstatus->sum('selesai') / $dipantau * 100) : null,
            'arsip' => $arsip->sum('total'),
        ];

        // Rentang grafik mengikuti filter. Jika hanya tanggal akhir diisi,
        // grafik dimulai dari bulan dokumen paling awal yang dapat dilihat pengguna.
        $akhir = $filter['sampai']
            ? \Illuminate\Support\Carbon::parse($filter['sampai'])->startOfMonth()
            : now()->startOfMonth();

        if ($filter['dari']) {
            $awal = \Illuminate\Support\Carbon::parse($filter['dari'])->startOfMonth();
        } elseif ($filter['sampai']) {
            $tanggalPertama = Dokumen::dapatDilihat($user)
                ->whereDate('tanggal', '<=', $filter['sampai'])
                ->min('tanggal');
            $awal = $tanggalPertama
                ? \Illuminate\Support\Carbon::parse($tanggalPertama)->startOfMonth()
                : $akhir->copy();
        } else {
            $awal = now()->startOfMonth()->subMonths(11);
        }
        $ekspresiBulan = match (DB::getDriverName()) {
            'sqlite' => "strftime('%Y-%m', tanggal)",
            'pgsql' => "to_char(tanggal, 'YYYY-MM')",
            default => "DATE_FORMAT(tanggal, '%Y-%m')",
        };

        $perBulan = Dokumen::dapatDilihat($user)
            ->when($filter['dari'], fn ($q) => $q->whereDate('tanggal', '>=', $filter['dari']), fn ($q) => $q->where('tanggal', '>=', $awal->toDateString()))
            ->when($filter['sampai'], fn ($q) => $q->whereDate('tanggal', '<=', $filter['sampai']))
            ->selectRaw("{$ekspresiBulan} as bulan, COUNT(*) as jumlah")
            ->groupBy('bulan')
            ->pluck('jumlah', 'bulan');

        $labelBulan = [];
        $dataBulan = [];
        $akhir = $akhir->lessThan($awal) ? $awal->copy() : $akhir;
        $jumlahBulan = (int) $awal->diffInMonths($akhir) + 1;
        for ($i = 0; $i < $jumlahBulan; $i++) {
            $bulan = $awal->copy()->addMonths($i);
            $labelBulan[] = $bulan->locale('id')->translatedFormat('M Y');
            $dataBulan[] = (int) ($perBulan[$bulan->format('Y-m')] ?? 0);
        }

        $chartBulan = [
            'type' => 'bar',
            'data' => [
                'labels' => $labelBulan,
                'datasets' => [[
                    'label' => 'Dokumen',
                    'data' => $dataBulan,
                    'backgroundColor' => '#42517c',
                    'borderRadius' => 4,
                ]],
            ],
            'options' => [
                'responsive' => true,
                'maintainAspectRatio' => false,
                'plugins' => ['legend' => ['display' => false]],
                'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
            ],
        ];

        // Grafik status: hanya layanan yang melacak tindak lanjut (tanpa kelompok "Tanpa status").
        $chartStatus = [
            'type' => 'bar',
            'data' => [
                'labels' => $berstatus->pluck('nama')->all(),
                'datasets' => [
                    ['label' => 'Menunggu', 'data' => $berstatus->pluck('menunggu')->all(), 'backgroundColor' => '#d93a4a'],
                    ['label' => 'Selesai', 'data' => $berstatus->pluck('selesai')->all(), 'backgroundColor' => '#1f7a4d'],
                ],
            ],
            'options' => [
                'indexAxis' => 'y',
                'responsive' => true,
                'maintainAspectRatio' => false,
                'scales' => [
                    'x' => ['stacked' => true, 'beginAtZero' => true, 'ticks' => ['precision' => 0]],
                    'y' => ['stacked' => true],
                ],
            ],
        ];

        // Grafik arsip: jumlah dokumen saja, tanpa status.
        $chartArsip = [
            'type' => 'bar',
            'data' => [
                'labels' => $arsip->pluck('nama')->all(),
                'datasets' => [[
                    'label' => 'Dokumen',
                    'data' => $arsip->pluck('total')->all(),
                    'backgroundColor' => '#42517c',
                    'borderRadius' => 4,
                ]],
            ],
            'options' => [
                'indexAxis' => 'y',
                'responsive' => true,
                'maintainAspectRatio' => false,
                'plugins' => ['legend' => ['display' => false]],
                'scales' => ['x' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
            ],
        ];

        $tinggiStatus = max(160, 44 * $berstatus->count() + 70);
        $tinggiArsip = max(160, 44 * $arsip->count() + 50);

        return view('dashboard', compact('user', 'filter', 'berstatus', 'arsip', 'ringkasan', 'chartBulan', 'chartStatus', 'chartArsip', 'tinggiStatus', 'tinggiArsip'));
    }
}
