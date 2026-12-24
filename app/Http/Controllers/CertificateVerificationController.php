<?php

namespace App\Http\Controllers;

use App\Models\Certificate;

class CertificateVerificationController extends Controller
{
    /**
     * Публичная страница верификации сертификата по номеру (ссылка из QR-кода).
     */
    public function show(string $number)
    {
        $certificate = Certificate::where('number', $number)->first();

        // Снимки документа имеют приоритет; отношения нужны только как фолбэк.
        if ($certificate && ! $certificate->student_name) {
            $certificate->load('user:id,name');
        }
        if ($certificate && ! $certificate->course_title) {
            $certificate->load('course:id,title');
        }

        return view('certificate.verify', compact('certificate', 'number'));
    }
}
