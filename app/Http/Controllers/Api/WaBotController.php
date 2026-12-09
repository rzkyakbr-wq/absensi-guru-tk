<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WaBotController extends Controller
{
    public function handleWebhook(Request $request)
    {
        $rawSender  = (string) ($request->input('sender') ?? $request->input('pengirim') ?? '');
        $rawMessage = (string) ($request->input('message') ?? $request->input('pesan') ?? '');

        $sender  = $this->normalizePhone($rawSender);
        $message = strtolower(trim($rawMessage));

        if ($sender === '') {
            return response()->json(['status' => 'error', 'message' => 'No sender data'], 400);
        }

        // Cari guru berdasarkan nomor HP yang sudah dinormalisasi (mendukung format 62... atau 08...)
        $localFormat = str_starts_with($sender, '62') ? '0' . substr($sender, 2) : $sender;
        $guru = User::where(function ($q) use ($sender, $localFormat) {
            $q->where('no_hp', $sender)
              ->orWhere('no_hp', $localFormat)
              ->orWhere('no_hp', '+' . $sender);
        })->first();

        if (!$guru) {
            $reply = "Maaf, nomor WhatsApp Anda ({$sender}) belum terdaftar di sistem Absensi TK Aisyiyah 06.\n\nSilakan login ke web absensi dan isi Nomor WhatsApp di menu *Profil* atau hubungi Admin.";
            $fonnteResult = $this->kirimWA($sender, $reply);

            return response()->json(['status' => 'success', 'reply' => $reply, 'fonnte' => $fonnteResult]);
        }

        $now       = Carbon::now('Asia/Jakarta');
        $today     = $now->toDateString();
        $timeNow   = $now->format('H:i:s');
        $timeShort = $now->format('H:i');

        // 1. Absen Masuk
        if (in_array($message, ['absen', 'masuk', 'absen masuk', 'hadir'], true)) {
            $existing = Attendance::where('user_id', $guru->id)->where('date', $today)->first();

            if ($existing && $existing->time_in) {
                $reply = "Halo *{$guru->name}*, Anda sudah melakukan absen masuk hari ini pada jam *" . substr($existing->time_in, 0, 5) . " WIB* (Status: *{$existing->status}*).";
            } else {
                $attendanceStatus = ($timeShort <= '07:00') ? 'Hadir' : 'Terlambat';

                Attendance::updateOrCreate(
                    ['user_id' => $guru->id, 'date' => $today],
                    [
                        'time_in' => $timeNow,
                        'status'  => $attendanceStatus,
                    ]
                );

                $reply = "✅ *ABSEN MASUK BERHASIL*\n\n"
                    . "Nama: *{$guru->name}*\n"
                    . "Tanggal: " . $now->locale('id')->translatedFormat('d F Y') . "\n"
                    . "Jam Masuk: *{$timeShort} WIB*\n"
                    . "Status: *{$attendanceStatus}*\n\n"
                    . "Selamat bertugas!";
            }
        }
        // 2. Absen Pulang
        elseif (in_array($message, ['pulang', 'absen pulang', 'keluar'], true)) {
            $attendance = Attendance::where('user_id', $guru->id)->where('date', $today)->first();

            if (!$attendance || !$attendance->time_in) {
                $reply = "⚠️ Halo *{$guru->name}*, Anda belum melakukan *Absen Masuk* hari ini. Ketik *MASUK* terlebih dahulu.";
            } elseif ($attendance->time_out) {
                $reply = "Halo *{$guru->name}*, Anda sudah melakukan absen pulang hari ini pada jam *" . substr($attendance->time_out, 0, 5) . " WIB*.";
            } else {
                $attendance->update(['time_out' => $timeNow]);

                $reply = "🏠 *ABSEN PULANG BERHASIL*\n\n"
                    . "Nama: *{$guru->name}*\n"
                    . "Tanggal: " . $now->locale('id')->translatedFormat('d F Y') . "\n"
                    . "Jam Masuk: " . substr($attendance->time_in, 0, 5) . " WIB\n"
                    . "Jam Pulang: *{$timeShort} WIB*\n\n"
                    . "Hati-hati di jalan!";
            }
        }
        // 3. Pengajuan Izin (IZIN#Alasan / IZIN Alasan / IZIN)
        elseif ($message === 'izin' || str_starts_with($message, 'izin#') || str_starts_with($message, 'izin ')) {
            $alasan = trim(str_contains($rawMessage, '#') ? (explode('#', $rawMessage, 2)[1] ?? '') : substr($rawMessage, 4));
            $alasan = $alasan !== '' ? $alasan : 'Izin tidak hadir';

            Attendance::updateOrCreate(
                ['user_id' => $guru->id, 'date' => $today],
                ['status' => 'Izin']
            );

            $reply = "📩 *PENGAJUAN IZIN DICATAT*\n\n"
                . "Nama: *{$guru->name}*\n"
                . "Tanggal: " . $now->locale('id')->translatedFormat('d F Y') . "\n"
                . "Status: *Izin*\n"
                . "Keterangan: {$alasan}\n\n"
                . "Data sudah masuk ke rekap Admin.";
        }
        // 4. Pengajuan Sakit (SAKIT#Alasan / SAKIT Alasan / SAKIT)
        elseif ($message === 'sakit' || str_starts_with($message, 'sakit#') || str_starts_with($message, 'sakit ')) {
            $alasan = trim(str_contains($rawMessage, '#') ? (explode('#', $rawMessage, 2)[1] ?? '') : substr($rawMessage, 5));
            $alasan = $alasan !== '' ? $alasan : 'Sakit';

            Attendance::updateOrCreate(
                ['user_id' => $guru->id, 'date' => $today],
                ['status' => 'Sakit']
            );

            $reply = "🏥 *LAPORAN SAKIT DICATAT*\n\n"
                . "Nama: *{$guru->name}*\n"
                . "Tanggal: " . $now->locale('id')->translatedFormat('d F Y') . "\n"
                . "Status: *Sakit*\n"
                . "Keterangan: {$alasan}\n\n"
                . "Semoga lekas sembuh!";
        }
        // 5. Cek Status Hari Ini
        elseif (in_array($message, ['status', 'cek', 'info'], true)) {
            $attendance = Attendance::where('user_id', $guru->id)->where('date', $today)->first();

            if (!$attendance) {
                $reply = "📋 *STATUS ABSENSI HARI INI*\n\nNama: *{$guru->name}*\nStatus: *Belum Absen*\n\nKetik *MASUK* untuk absen masuk.";
            } else {
                $in  = $attendance->time_in ? substr($attendance->time_in, 0, 5) . ' WIB' : '-';
                $out = $attendance->time_out ? substr($attendance->time_out, 0, 5) . ' WIB' : '-';
                $reply = "📋 *STATUS ABSENSI HARI INI*\n\n"
                    . "Nama: *{$guru->name}*\n"
                    . "Status: *{$attendance->status}*\n"
                    . "Jam Masuk: {$in}\n"
                    . "Jam Pulang: {$out}";
            }
        }
        // 6. Menu Bantuan
        else {
            $reply = "🤖 *BOT ABSENSI TK AISYIYAH 06*\n\n"
                . "Halo *{$guru->name}*, ketik salah satu perintah:\n"
                . "• *MASUK* : Absen masuk harian\n"
                . "• *PULANG* : Absen pulang harian\n"
                . "• *IZIN#Alasan* : Ajukan izin (cth: IZIN#Urusan keluarga)\n"
                . "• *SAKIT#Alasan* : Lapor sakit (cth: SAKIT#Demam)\n"
                . "• *STATUS* : Cek absensi hari ini";
        }

        $fonnteResult = $this->kirimWA($sender, $reply);

        return response()->json([
            'status' => 'success',
            'reply'  => $reply,
            'fonnte' => $fonnteResult,
        ]);
    }

    /**
     * Normalisasi nomor HP ke format 628xxx (hanya digit).
     */
    public static function normalizePhone(?string $phone): string
    {
        if (!$phone) {
            return '';
        }

        // Buang suffix WA seperti @s.whatsapp.net atau @c.us
        $clean = explode('@', $phone)[0];
        $digits = preg_replace('/\D+/', '', $clean);

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0')) {
            return '62' . substr($digits, 1);
        }

        return $digits;
    }

    private function kirimWA(string $target, string $pesan): array
    {
        $token = env('FONNTE_TOKEN');
        if (empty($token)) {
            Log::info("WA Bot [SIMULASI ke {$target}]: {$pesan}");
            return ['sent' => false, 'reason' => 'FONNTE_TOKEN belum diisi'];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => $token,
            ])->asForm()->timeout(10)->post('https://api.fonnte.com/send', [
                'target'      => $target,
                'message'     => $pesan,
                'countryCode' => '62',
            ]);

            $body = $response->json();
            if (!$response->successful() || empty($body['status'])) {
                Log::warning("Fonnte response untuk {$target}: " . $response->body());
            }

            return [
                'sent'   => (bool) ($body['status'] ?? $response->successful()),
                'detail' => $body ?? $response->body(),
            ];
        } catch (\Throwable $e) {
            Log::error("Gagal kirim WA ke {$target}: " . $e->getMessage());
            return ['sent' => false, 'reason' => $e->getMessage()];
        }
    }
}
