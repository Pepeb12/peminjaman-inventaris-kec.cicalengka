<?php

namespace App\Http\Controllers\Peminjam;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Barang;
use App\Models\Peminjaman;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;

class RiwayatController extends Controller
{
    public function index()
    {
        $peminjamId = Auth::user()->peminjam?->id_peminjam;

        if (!$peminjamId) {
            return redirect()->route('peminjam.dashboard')->with('error', 'Data peminjam tidak ditemukan.');
        }

        $riwayat = Peminjaman::where('peminjam_id', $peminjamId)
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return view('peminjam.riwayat.index', compact('riwayat'));
    }

    public function show(string $id)
    {
        $peminjamId = Auth::user()->peminjam?->id_peminjam;

        $peminjaman = Peminjaman::with('detailPeminjaman.barang')
            ->where('id_peminjaman', $id)
            ->where('peminjam_id', $peminjamId)
            ->firstOrFail();

        return view('peminjam.riwayat.show', compact('peminjaman'));
    }

    public function cetakBukti(string $id)
    {
        $peminjamId = Auth::user()->peminjam?->id_peminjam;

        $peminjaman = Peminjaman::with('detailPeminjaman.barang', 'peminjam.user')
            ->where('id_peminjaman', $id)
            ->where('peminjam_id', $peminjamId)
            ->firstOrFail();

        if ($peminjaman->status === 'Menunggu Proses') {
            return back()->with('error', 'Menunggu persetujuan umum kepegawaian.');
        }

        if (in_array($peminjaman->status, ['Ditolak', 'Dibatalkan'])) {
            return back()->with('error', 'Bukti tidak dapat dicetak untuk pengajuan yang ditolak atau dibatalkan.');
        }

        $pdf = Pdf::loadView('peminjam.riwayat.pdf_bukti', compact('peminjaman'));
        return $pdf->stream('Bukti_Peminjaman_' . $peminjaman->id_peminjaman . '.pdf');
    }

    public function batal(string $id)
    {
        $peminjamId = Auth::user()->peminjam?->id_peminjam;

        if (!$peminjamId) {
            return redirect()->route('peminjam.dashboard')->with('error', 'Data peminjam tidak ditemukan.');
        }

        try {
            DB::transaction(function () use ($id, $peminjamId) {
                $peminjaman = Peminjaman::with('detailPeminjaman')
                    ->where('id_peminjaman', $id)
                    ->where('peminjam_id', $peminjamId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($peminjaman->status !== 'Menunggu Proses') {
                    throw new \Exception('Pengajuan hanya dapat dibatalkan jika masih berstatus Menunggu ACC.');
                }

                // Kembalikan stok barang yang sempat dikurangi saat pengajuan dibuat
                foreach ($peminjaman->detailPeminjaman as $detail) {
                    $barang = Barang::where('kode_barang', $detail->kode_barang)
                        ->lockForUpdate()
                        ->first();

                    if ($barang) {
                        $barang->increment('stok_tersedia', $detail->jumlah);
                    }
                }

                $peminjaman->status = 'Dibatalkan';
                $peminjaman->save();
            });

            return redirect()->route('peminjam.riwayat.index')
                ->with('success', "Pengajuan {$id} berhasil dibatalkan dan stok barang telah dikembalikan.");
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return redirect()->route('peminjam.riwayat.index')
                ->with('error', 'Data pengajuan tidak ditemukan.');
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', $e->getMessage());
        }
    }
}
