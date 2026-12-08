<?php

namespace App\Support;

use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\WriterInterface;
use RuntimeException;

final class FelVerificationQr
{
    public function __construct(private readonly WriterInterface $writer = new PngWriter) {}

    public function pngDataUri(string $verificationUrl): string
    {
        $qrCode = new QrCode(
            data: $verificationUrl,
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 480,
            margin: 48,
        );
        $png = $this->writer->write($qrCode)->getString();
        if (strlen($png) <= 8 || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            throw new RuntimeException('FEL QR generation did not return a PNG.');
        }

        return 'data:image/png;base64,'.base64_encode($png);
    }
}
