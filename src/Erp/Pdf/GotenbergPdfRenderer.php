<?php

declare(strict_types=1);

namespace App\Erp\Pdf;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Gotenberg's Chromium route (POST /forms/chromium/convert/html). Size and
 * margins come from the template's @page rules (preferCssPageSize); the
 * footer page is drawn into the bottom margin of every page, with Chromium's
 * pageNumber / totalPages placeholders.
 */
#[AsAlias(PdfRenderer::class)]
final class GotenbergPdfRenderer implements PdfRenderer
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(string:GOTENBERG_URL)%')]
        private readonly string $gotenbergUrl,
    ) {}

    public function render(string $html, ?string $footerHtml = null, ?string $appendixHtml = null): string
    {
        if ($this->gotenbergUrl === '') {
            throw new PdfUnavailableException('PDF rendering is not configured (GOTENBERG_URL).');
        }
        $document = $this->convert($html, $footerHtml);
        if ($appendixHtml === null) {
            return $document;
        }

        // Chromium prints the footer template on every page, whatever the page's
        // margins — so the appendix is rendered on its own and merged (qpdf).
        // Gotenberg merges in alphanumeric order of the file names.
        return $this->post('/forms/pdfengines/merge', [
            ['files' => new DataPart($document, '1-document.pdf', 'application/pdf')],
            ['files' => new DataPart($this->convert($appendixHtml, null), '2-appendix.pdf', 'application/pdf')],
        ]);
    }

    private function convert(string $html, ?string $footerHtml): string
    {
        $fields = [
            ['files' => new DataPart($html, 'index.html', 'text/html')],
            ['preferCssPageSize' => 'true'],
            ['printBackground' => 'true'],
        ];
        if ($footerHtml !== null) {
            $fields[] = ['files' => new DataPart($footerHtml, 'footer.html', 'text/html')];
        }

        return $this->post('/forms/chromium/convert/html', $fields);
    }

    /** @param list<array<string, mixed>> $fields */
    private function post(string $route, array $fields): string
    {
        $form = new FormDataPart($fields);
        try {
            $response = $this->httpClient->request('POST', rtrim($this->gotenbergUrl, '/') . $route, [
                'headers' => $form->getPreparedHeaders()->toArray(),
                'body' => $form->bodyToIterable(),
                'timeout' => 60,
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new PdfUnavailableException(sprintf('Gotenberg answered %d.', $response->getStatusCode()));
            }

            return $response->getContent();
        } catch (ExceptionInterface $e) {
            throw new PdfUnavailableException('Gotenberg is not reachable: ' . $e->getMessage(), 0, $e);
        }
    }
}
