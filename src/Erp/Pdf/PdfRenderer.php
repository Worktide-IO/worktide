<?php

declare(strict_types=1);

namespace App\Erp\Pdf;

/**
 * Turns one self-contained HTML page (inline CSS, images as data: URIs) into
 * a PDF. The HTML must not load anything: the renderer may refuse every URL.
 */
interface PdfRenderer
{
    /**
     * @param string|null $footerHtml printed in the bottom page margin of every page; its own
     *                                complete page with inline styles
     *
     * @throws PdfUnavailableException when no renderer is configured or it fails
     */
    public function render(string $html, ?string $footerHtml = null): string;
}
