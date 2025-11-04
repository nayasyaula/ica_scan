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
            'barcode' => 'required|string|max:20' // ✅ Ganti qr_code menjadi barcode
        ]);

        // ✅ LOGGING untuk debugging scanner
        Log::info('🔍 SCAN ATTEMPT', [
            'barcode' => $request->barcode,
            'scanner_ip' => $request->ip(),
            'timestamp' => now()
        ]);

        // ✅ NORMALIZE BARCODE (handle case sensitivity, trim spaces)
        $normalizedBarcode = trim(strtoupper($request->barcode));
        
        $registration = Registration::with('event')
            ->where('qr_code', $normalizedBarcode) // Tetap pakai field qr_code di database
            ->first();

        if (!$registration) {
            Log::warning('❌ SCAN FAILED - Barcode not found', ['barcode' => $normalizedBarcode]);
            
            return response()->json([
                'success' => false,
                'message' => 'Barcode tidak valid! Peserta tidak terdaftar.'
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
                'barcode' => $normalizedBarcode,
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
                'checked_in_by' => auth()->check() ? auth()->user()->name : 'Barcode Scanner', // ✅ Track who checked in
                'checkin_method' => 'barcode_scanner' // ✅ Track method
            ]);

            Log::info('✅ CHECK-IN SUCCESS', [
                'registration_id' => $registration->id,
                'name' => $registration->name,
                'event' => $registration->event->name,
                'barcode' => $normalizedBarcode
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
                    'barcode_number' => $normalizedBarcode, // ✅ Tambahkan barcode number di response
                    'ticket_type' => $registration->ticket_type ?? 'Regular'
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('❌ CHECK-IN ERROR', [
                'barcode' => $normalizedBarcode,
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
        $barcodeData = $request->get('data') ?? $request->get('barcode') ?? $request->barcode;
        
        if (!$barcodeData) {
            return response()->json([
                'status' => 'error',
                'message' => 'No barcode data received'
            ], 400);
        }

        $request->merge(['barcode' => $barcodeData]);
        return $this->verify($request);
    }

    // ✅ MANUAL CHECK-IN BY BARCODE (Untuk backup)
    public function manualCheckin(Request $request)
    {
        $request->validate([
            'barcode' => 'required|string|max:20'
        ]);

        return $this->verify($request);
    }

    // ✅ BATCH CHECK-IN (Untuk backup manual)
    public function batchCheckin(Request $request)
    {
        $request->validate([
            'barcodes' => 'required|array', // ✅ Ganti qr_codes menjadi barcodes
            'barcodes.*' => 'string|max:20'
        ]);

        $results = [];
        foreach ($request->barcodes as $barcode) {
            $request->merge(['barcode' => $barcode]);
            $response = $this->verify($request);
            $results[$barcode] = json_decode($response->getContent(), true);
        }

        return response()->json([
            'success' => true,
            'processed' => count($request->barcodes),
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

    // ✅ SEARCH REGISTRATION BY NAME/EMAIL (Untuk backup)
    public function search(Request $request)
    {
        $request->validate([
            'search' => 'required|string|min:2'
        ]);

        $registrations = Registration::with('event')
            ->where('name', 'like', '%' . $request->search . '%')
            ->orWhere('email', 'like', '%' . $request->search . '%')
            ->orWhere('qr_code', 'like', '%' . $request->search . '%') // Search by barcode number juga
            ->get();

        return response()->json([
            'success' => true,
            'data' => $registrations
        ]);
    }
}