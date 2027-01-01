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
    public int $calls = 0;
    public bool $unavailable = false;

    public function render(string $html, ?string $footerHtml = null): string
    {
        if ($this->unavailable) {
            throw new PdfUnavailableException('Renderer switched off in the test.');
        }
        ++$this->calls;
        $this->lastHtml = $html;
        $this->lastFooter = $footerHtml;

        return "%PDF-1.7\n% fake " . hash('sha256', $html) . "\n";
    }
}
