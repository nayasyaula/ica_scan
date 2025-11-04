<?php
// app/Http/Controllers/ScanController.php
namespace App\Http\Controllers;

use App\Models\Registration;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ScanController extends Controller
{
    public function index()
    {
        $events = Event::where('is_active', true)->get();
        return view('scan.index', compact('events'));
    }

    public function verify(Request $request)
    {
        $request->validate([
            'qr_code' => 'required|string|max:20' // ✅ Batasi panjang untuk security
        ]);

        // ✅ LOGGING untuk debugging scanner
        Log::info('🔍 SCAN ATTEMPT', [
            'qr_code' => $request->qr_code,
            'scanner_ip' => $request->ip(),
            'timestamp' => now()
        ]);

        // ✅ NORMALIZE QR CODE (handle case sensitivity, trim spaces)
        $normalizedQrCode = trim(strtoupper($request->qr_code));
        
        $registration = Registration::with('event')
            ->where('qr_code', $normalizedQrCode)
            ->first();

        if (!$registration) {
            Log::warning('❌ SCAN FAILED - QR not found', ['qr_code' => $normalizedQrCode]);
            
            return response()->json([
                'success' => false,
                'message' => 'QR Code tidak valid! Peserta tidak terdaftar.'
            ], 404);
        }

        // ✅ CEK EVENT MASIH AKTIF
        if (!$registration->event->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Event sudah berakhir atau tidak aktif.'
            ]);
        }

        // ✅ CEK SUDAH CHECK-IN
        if ($registration->is_checked_in) {
            $checkinTime = $registration->checked_in_at->format('d/m/Y H:i');
            $checkedInBy = $registration->checked_in_by ?? 'System';
            
            Log::info('⚠️ DUPLICATE SCAN', [
                'qr_code' => $normalizedQrCode,
                'previous_checkin' => $checkinTime
            ]);

            return response()->json([
                'success' => false,
                'message' => "Peserta sudah check-in pada: {$checkinTime} (oleh: {$checkedInBy})"
            ], 409);
        }

        // ✅ PROSES CHECK-IN
        try {
            $registration->update([
                'is_checked_in' => true,
                'checked_in_at' => now(),
                'checked_in_by' => auth()->check() ? auth()->user()->name : 'Scanner', // ✅ Track who checked in
                'checkin_method' => 'qr_scanner' // ✅ Track method
            ]);

            Log::info('✅ CHECK-IN SUCCESS', [
                'registration_id' => $registration->id,
                'name' => $registration->name,
                'event' => $registration->event->name
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Check-in berhasil!',
                'data' => [
                    'name' => $registration->name,
                    'email' => $registration->email,
                    'phone' => $registration->phone,
                    'event' => $registration->event->name,
                    'event_date' => $registration->event->date->format('d/m/Y'),
                    'checkin_time' => now()->format('H:i:s'),
                    'ticket_type' => $registration->ticket_type ?? 'Regular' // ✅ Jika ada field ticket type
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('❌ CHECK-IN ERROR', [
                'qr_code' => $normalizedQrCode,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi error saat check-in. Silakan coba lagi.'
            ], 500);
        }
    }

    // ✅ API ENDPOINT UNTUK SCANNER HARDWARE (ScanLogic CS-700)
    public function apiVerify(Request $request)
    {
        // ✅ UNTUK SCANNER YANG MENGIRIM DATA VIA HTTP POST/GET
        $qrCode = $request->get('data') ?? $request->get('qr_code') ?? $request->qr_code;
        
        if (!$qrCode) {
            return response()->json([
                'status' => 'error',
                'message' => 'No QR code data received'
            ], 400);
        }

        $request->merge(['qr_code' => $qrCode]);
        return $this->verify($request);
    }

    // ✅ BATCH CHECK-IN (Untuk backup manual)
    public function batchCheckin(Request $request)
    {
        $request->validate([
            'qr_codes' => 'required|array',
            'qr_codes.*' => 'string|max:20'
        ]);

        $results = [];
        foreach ($request->qr_codes as $qrCode) {
            $request->merge(['qr_code' => $qrCode]);
            $response = $this->verify($request);
            $results[$qrCode] = json_decode($response->getContent(), true);
        }

        return response()->json([
            'success' => true,
            'processed' => count($request->qr_codes),
            'results' => $results
        ]);
    }

    // ✅ DASHBOARD STATS UNTUK SCANNING TEAM
    public function dashboard()
    {
        $today = now()->format('Y-m-d');
        
        $stats = [
            'total_checked_in' => Registration::where('is_checked_in', true)->count(),
            'today_checked_in' => Registration::whereDate('checked_in_at', $today)->count(),
            'total_registrations' => Registration::count(),
            'checkin_rate' => Registration::count() > 0 ? 
                round((Registration::where('is_checked_in', true)->count() / Registration::count()) * 100, 2) : 0
        ];

        $recent_checkins = Registration::with('event')
            ->where('is_checked_in', true)
            ->orderBy('checked_in_at', 'desc')
            ->limit(10)
            ->get();

        return view('scan.dashboard', compact('stats', 'recent_checkins'));
    }
}