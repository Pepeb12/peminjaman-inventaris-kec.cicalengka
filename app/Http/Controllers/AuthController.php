<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Peminjam;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check()) {
            if (Auth::user()->role === 'umpeg') {
                return redirect()->route('umpeg.dashboard');
            }
            return redirect()->route('peminjam.dashboard');
        }

        return response()
            ->view('auth.login')
            ->header('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate')
            ->header('Pragma', 'no-cache')
            ->header('Expires', 'Sat, 01 Jan 2000 00:00:00 GMT');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (Auth::attempt($credentials)) {
            $user = Auth::user();

            // Cek jika peminjam belum disetujui
            if ($user->role === 'peminjam' && $user->peminjam && !$user->peminjam->is_verified) {
                $status = $user->peminjam->status_akun;
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($status === 'Ditolak') {
                    return back()->withErrors(['email' => 'Akun Anda telah ditolak oleh admin'])->onlyInput('email');
                }

                if ($status === 'Nonaktif') {
                    return back()->withErrors(['email' => 'Akun Anda dinonaktifkan'])->onlyInput('email');
                }

                return back()->withErrors(['email' => 'Akun Anda belum disetujui oleh Umum Kepegawaian, harap tunggu proses verifikasi'])->onlyInput('email');
            }

            $request->session()->regenerate();
            $request->session()->forget('url.intended');

            // Cek role dan arahkan langsung ke dashboard yang sesuai
            if ($user->role === 'umpeg') {
                return redirect()->route('umpeg.dashboard');
            }

            return redirect()->route('peminjam.dashboard');
        }

        return back()->withErrors(['email' => 'Email atau password salah'])->onlyInput('email');
    }

    public function showRegister()
    {
        return view('auth.register');
    }

    public function register(Request $request)
    {
        // Cek jika NIK dan No WA sama sudah terdaftar
        $existing = Peminjam::where('nik', $request->nik)
            ->where('kontak_penanggung_jawab', $request->kontak_penanggung_jawab)
            ->first();

        if ($existing) {
            return back()->withErrors(['nik' => 'Akun dengan NIK dan No WA ini sudah pernah didaftarkan'])->withInput();
        }

        $messages = [
            'name.regex' => 'Nama hanya boleh berisi huruf dan spasi',
            'nik.required' => 'NIK wajib diisi',
            'nik.size' => 'NIK harus 16 digit',
            'nik.unique' => 'NIK telah digunakan',
            'password.confirmed' => 'Password tidak sesuai',
            'password.regex' => 'Password harus mengandung kombinasi huruf besar, huruf kecil, dan angka',
            'email.unique' => 'Email telah digunakan',
            'foto_profil.required' => 'Upload KTP anda',
            'foto_profil.image' => 'File KTP harus berupa gambar',
            'foto_profil.mimes' => 'Format gambar KTP harus jpeg, png, jpg, atau gif',
            'foto_profil.max' => 'Ukuran gambar KTP maksimal 2MB'
        ];

        $request->validate([
            'name' => 'required|string|max:255|regex:/^[a-zA-Z\s]+$/',
            'nik' => 'required|string|size:16|unique:peminjams,nik',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
                'regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).+$/'
            ],
            'jenis_peminjam' => 'required|string',
            'nama_instansi' => 'nullable|string|max:255',
            'kontak_penanggung_jawab' => 'required|string|max:20',
            'alamat' => 'required|string',
            'foto_profil' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
        ], $messages);

        // Handle file upload
        $fotoPath = null;
        if ($request->hasFile('foto_profil')) {
            $fotoPath = $request->file('foto_profil')->store('ktp', 'public');
        }

        // Insert ke 2 tabel menggunakan Database Transaction
        $data = DB::transaction(function () use ($request, $fotoPath) {
            $formattedName = ucwords(strtolower($request->name));

            // Generate Kode Peminjam: PMJ-[TH]-[NNN]
            $tahun = date('y');
            $prefix = "PMJ-{$tahun}-";

            $lastPeminjam = Peminjam::where('kode_peminjam', 'LIKE', "{$prefix}%")
                ->lockForUpdate() // Mencegah race condition
                ->orderBy('kode_peminjam', 'desc')
                ->first();

            if ($lastPeminjam && $lastPeminjam->kode_peminjam) {
                $lastUrutan = (int) substr($lastPeminjam->kode_peminjam, -3);
                $newUrutan = str_pad($lastUrutan + 1, 3, '0', STR_PAD_LEFT);
            } else {
                $newUrutan = '001';
            }
            $kodePeminjam = $prefix . $newUrutan;

            $user = User::create([
                'name' => $formattedName,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'role' => 'peminjam', // Paksa set role peminjam saat register publik
                'alamat' => $request->alamat,
                'foto_profil' => null,
            ]);

            $peminjam = Peminjam::create([
                'user_id' => $user->id,
                'kode_peminjam' => $kodePeminjam,
                'nik' => $request->nik,
                'jenis_peminjam' => $request->jenis_peminjam,
                'nama_instansi' => $request->nama_instansi,
                'kontak_penanggung_jawab' => $request->kontak_penanggung_jawab,
                'foto_ktp' => $fotoPath,
            ]);

            return ['user' => $user, 'peminjam' => $peminjam];
        });

        // Kirim pemberitahuan WhatsApp otomatis ke Admin
        $this->notifyAdminWhatsapp($data['user'], $data['peminjam']);

        return redirect()->route('login')->with('success', 'Akun anda sudah di daftarkan dan menunggu persetujuan pihak kecamatan');
    }

    /**
     * Mengirim notifikasi WhatsApp otomatis ke Admin saat ada peminjam baru mendaftar.
     */
    private function notifyAdminWhatsapp(User $user, Peminjam $peminjam): void
    {
        $token = config('services.fonnte.token');
        $adminWa = preg_replace('/[^0-9]/', '', (string) config('services.fonnte.admin_wa'));

        if (str_starts_with($adminWa, '0')) {
            $adminWa = '62' . substr($adminWa, 1);
        }

        if (empty($token) || empty($adminWa)) {
            Log::warning('Notifikasi WA admin dilewati: FONNTE_TOKEN atau ADMIN_WA belum diatur di file .env.');
            return;
        }

        $instansi = $peminjam->nama_instansi ?: '-';
        $linkVerifikasi = route('umpeg.peminjam.index');

        $message = "*NOTIFIKASI PENDAFTARAN PEMINJAM BARU*\n"
            . "Sistem Peminjaman Inventaris Kecamatan Cicalengka\n\n"
            . "Ada akun peminjam baru yang mendaftar dan *perlu diverifikasi* oleh Admin:\n"
            . "• *Kode Peminjam:* {$peminjam->kode_peminjam}\n"
            . "• *Nama Lengkap:* {$user->name}\n"
            . "• *NIK:* {$peminjam->nik}\n"
            . "• *Kategori:* {$peminjam->jenis_peminjam}\n"
            . "• *Instansi:* {$instansi}\n"
            . "• *No. WhatsApp:* {$peminjam->kontak_penanggung_jawab}\n"
            . "• *Email:* {$user->email}\n"
            . "• *Waktu Daftar:* " . now()->format('d-m-Y H:i') . " WIB\n\n"
            . "Silakan login ke dashboard Admin untuk memeriksa KTP dan melakukan verifikasi:\n"
            . $linkVerifikasi;

        try {
            $http = Http::timeout(15)->withHeaders([
                'Authorization' => $token,
            ]);

            // Hindari gagal SSL cURL saat pengujian di server lokal (Laragon/XAMPP)
            if (app()->environment('local')) {
                $http = $http->withoutVerifying();
            }

            $response = $http->post('https://api.fonnte.com/send', [
                'target' => $adminWa,
                'message' => $message,
                'countryCode' => '62',
            ]);

            if ($response->failed() || $response->json('status') === false) {
                Log::warning('Gagal mengirim notifikasi WA admin via Fonnte.', [
                    'status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                ]);
            } else {
                Log::info('Notifikasi WA pendaftaran peminjam baru berhasil dikirim ke admin.', [
                    'kode_peminjam' => $peminjam->kode_peminjam,
                    'admin_wa' => $adminWa,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Error saat menghubungi Fonnte API untuk notifikasi admin: ' . $e->getMessage());
        }
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }
}
