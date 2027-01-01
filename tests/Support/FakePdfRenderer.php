<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Erp\Pdf\PdfRenderer;
use App\Erp\Pdf\PdfUnavailableException;

/** Stands in for Gotenberg in the test environment: records the HTML, returns fake PDF bytes. */
final class FakePdfRenderer implements PdfRenderer
{
    public ?string $lastHtml = null;
    public ?string $lastFooter = null;
    public ?string $lastAppendix = null;
    public int $calls = 0;
    public bool $unavailable = false;

    public function render(string $html, ?string $footerHtml = null, ?string $appendixHtml = null): string
    {
        if ($this->unavailable) {
            throw new PdfUnavailableException('Renderer switched off in the test.');
        }
        ++$this->calls;
        $this->lastHtml = $html;
        $this->lastFooter = $footerHtml;
        $this->lastAppendix = $appendixHtml;

        return self::minimalPdf('fake ' . hash('sha256', $html));
    }

    /** A real one-page PDF (valid xref), so the ZUGFeRD merger can import it. */
    private static function minimalPdf(string $comment): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << >> >>',
            "<< /Length 0 >>\nstream\n\nendstream",
        ];
        $pdf = "%PDF-1.4\n% {$comment}\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = \strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$body}\nendobj\n";
        }
        $xref = \strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (\count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf . 'trailer' . "\n<< /Size " . (\count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
