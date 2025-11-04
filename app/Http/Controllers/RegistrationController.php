<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Registration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use App\Mail\TicketConfirmationMail;
use Illuminate\Support\Facades\Mail;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Picqer\Barcode\BarcodeGeneratorHTML;
use Picqer\Barcode\BarcodeGeneratorSVG;

class RegistrationController extends Controller
{
    public function create(Event $event)
    {
        return view('registrations.create', compact('event'));
    }

    public function store(Request $request, Event $event)
    {
        // VALIDASI dengan unique email
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('registrations')->where(function ($query) use ($event) {
                    return $query->where('event_id', $event->id);
                })
            ],
            'phone' => 'required|string|max:20',
        ]);

        // Generate barcode number (lebih pendek dari QR code)
        $barcodeNumber = 'ICA' . date('ym') . rand(1000, 9999);

        $registration = Registration::create([
            'event_id' => $event->id,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'],
            'qr_code' => $barcodeNumber, // Simpan sebagai barcode number
        ]);

        try {
            // GENERATE BARCODE (seperti di kemasan produk)
            $generator = new BarcodeGeneratorPNG();
            
            // Pilih tipe barcode:
            // - CODE_128: Serbaguna, bisa encode huruf dan angka
            // - CODE_39: Hanya angka dan huruf kapital
            // - EAN_13: Seperti di produk retail
            $barcodePng = $generator->getBarcode($barcodeNumber, $generator::TYPE_CODE_128, 3, 70);

            Log::info('🎯 BARCODE GENERATED: ' . $barcodeNumber);

            // Simpan barcode sebagai file
            $barcodeFilename = 'barcode-' . $barcodeNumber . '.png';
            $barcodePath = storage_path('app/public/' . $barcodeFilename);

            // Save barcode to file
            file_put_contents($barcodePath, $barcodePng);

            Log::info('🌀 Barcode PNG generated: ' . $barcodePath);

            // ✅ KIRIM EMAIL DENGAN BARCODE
            Mail::to($registration->email)->send(new TicketConfirmationMail($registration, $barcodePath, $barcodeFilename));

            Log::info('✅ EMAIL WITH BARCODE ATTACHMENT SENT');
        } catch (\Exception $e) {
            Log::error('❌ EMAIL FAILED: ' . $e->getMessage());
            // Fallback bisa menggunakan barcode HTML
        }

        return redirect()->route('registrations.success', $registration);
    }

    public function success(Registration $registration)
    {
        // Generate barcode untuk ditampilkan di halaman success
        $generator = new BarcodeGeneratorHTML();
        $barcodeHtml = $generator->getBarcode($registration->qr_code, $generator::TYPE_CODE_128, 3, 70);

        return view('registrations.success', compact('registration', 'barcodeHtml'));
    }

    public function downloadBarcode(Registration $registration)
    {
        // Generate barcode PNG untuk download
        $generator = new BarcodeGeneratorPNG();
        $barcodePng = $generator->getBarcode($registration->qr_code, $generator::TYPE_CODE_128, 3, 70);

        $filename = 'barcode-' . $registration->qr_code . '.png';

        return response($barcodePng)
            ->header('Content-Type', 'image/png')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    public function showBarcode($barcodeNumber)
    {
        $registration = Registration::where('qr_code', $barcodeNumber)->firstOrFail();

        $generator = new BarcodeGeneratorHTML();
        $barcodeHtml = $generator->getBarcode($registration->qr_code, $generator::TYPE_CODE_128, 3, 70);

        return view('barcode.show', compact('registration', 'barcodeHtml'));
    }

    public function checkIn(Request $request)
    {
        Log::info('🔍 SCAN ATTEMPT - Barcode: ' . $request->barcode . ' - Scanner: ' . $request->ip());

        $registration = Registration::with('event')->where('qr_code', $request->barcode)->first();

        if (!$registration) {
            Log::warning('❌ SCAN FAILED - Barcode not found: ' . $request->barcode);
            return response()->json([
                'success' => false,
                'message' => 'Barcode tidak ditemukan.'
            ]);
        }

        Log::info('✅ SCAN SUCCESS - Registration: ' . $registration->id);

        // Cek apakah sudah check-in
        if ($registration->is_checked_in) {
            return response()->json([
                'success' => true,
                'message' => 'Peserta sudah check-in sebelumnya pada: ' . $registration->checked_in_at->format('d/m/Y H:i'),
                'registration' => $registration
            ]);
        }

        // Lakukan check-in
        $registration->update([
            'is_checked_in' => true,
            'checked_in_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Check-in berhasil!',
            'registration' => $registration
        ]);
    }

    // Method untuk generate barcode SVG (alternatif)
    public function generateBarcodeSVG($barcodeNumber)
    {
        $generator = new BarcodeGeneratorSVG();
        $barcodeSvg = $generator->getBarcode($barcodeNumber, $generator::TYPE_CODE_128, 3, 70);
        
        return response($barcodeSvg)
            ->header('Content-Type', 'image/svg+xml');
    }
}