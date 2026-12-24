<?php

namespace App\Services;

use App\Models\Payment;
use Barryvdh\DomPDF\Facade\Pdf;

class PdfService
{
    /**
     * Générer le reçu PDF.
     */
    public static function receipt(Payment $payment)
    {
        $payment->load([
            'enrollment.student',
            'enrollment.trainings',
            'paymentMethod',
            'receiver',
            'cashTransaction',
            'allocations.enrollment.student',
            'allocations.enrollment.trainings',
        ]);

        $pdf = Pdf::loadView(
            'pdf.receipt',
            [
                'payment' => $payment,
                'logo' => self::getLogo(),
                'qrcode' => null,
            ]
        );

        $pdf->setPaper('A5', 'landscape');

        $pdf->getDomPDF()->getOptions()->set([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
        ]);

        return $pdf->stream(
            sprintf('recu-%s.pdf', $payment->receipt_number)
        );
    }

    /**
     * Retourner le chemin absolu du logo.
     *
     * DomPDF charge ici le fichier local directement, sans data URI.
     */
    private static function getLogo(): ?string
    {
        $path = public_path('images/logo-test.jpg');
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        return $path;
    }
}
