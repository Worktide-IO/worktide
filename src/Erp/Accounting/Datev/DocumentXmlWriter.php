<?php

declare(strict_types=1);

namespace App\Erp\Accounting\Datev;

/**
 * document.xml of the DATEV XML interface (document v05.0): lists the PDFs
 * of the ZIP so DATEV Unternehmen online takes them as document images.
 * Each document's guid is the one the booking names in "Beleglink"
 * (BEDI "guid"), which links booking and image.
 */
final class DocumentXmlWriter
{
    /** @param list<array{guid: string, file: string}> $documents */
    public static function write(array $documents, \DateTimeImmutable $createdAt, string $description): string
    {
        $x = new \XMLWriter();
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('archive');
        $x->writeAttribute('xmlns', 'http://xml.datev.de/bedi/tps/document/v05.0');
        $x->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $x->writeAttribute('xsi:schemaLocation', 'http://xml.datev.de/bedi/tps/document/v05.0 document_v050.xsd');
        $x->writeAttribute('version', '5.0');
        $x->writeAttribute('generatingSystem', 'Worktide');
        $x->startElement('header');
        $x->writeElement('date', $createdAt->format('Y-m-d\TH:i:s'));
        $x->writeElement('description', mb_substr($description, 0, 255));
        $x->endElement();
        $x->startElement('content');
        foreach ($documents as $d) {
            $x->startElement('document');
            $x->writeAttribute('guid', $d['guid']);
            $x->startElement('extension');
            $x->writeAttribute('xsi:type', 'File');
            $x->writeAttribute('name', $d['file']);
            $x->endElement();
            $x->endElement();
        }
        $x->endElement();
        $x->endElement();
        $x->endDocument();

        return $x->outputMemory();
    }
}
