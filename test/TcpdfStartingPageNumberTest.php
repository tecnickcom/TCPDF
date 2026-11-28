<?php

declare(strict_types=1);

/**
 * Starting page number: printed numbers, table of contents and viewer page labels.
 *
 * @package com.tecnick.tcpdf
 */

require_once __DIR__ . '/TcpdfTestCase.php';

class TcpdfStartingPageNumberTest extends TcpdfTestCase
{
    /**
     * Create a document with the default footer and the given number of pages.
     */
    private function newFooterPdf(int $pages, int $start): TCPDF
    {
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setFooterFont(['helvetica', '', 8]);
        $pdf->setFont('helvetica', '', 12);
        if ($start > 0) {
            $pdf->setStartingPageNumber($start);
        }

        for ($idx = 1; $idx <= $pages; ++$idx) {
            $pdf->AddPage();
            $pdf->Cell(0, 0, 'body ' . $idx, 0, 1);
        }

        return $pdf;
    }

    /**
     * Return the /Nums array of the /PageLabels catalog entry, or null without one.
     */
    private function getPageLabelNums(TCPDF $pdf): ?string
    {
        $raw = $pdf->getPDFData();
        $this->assertIsString($raw);
        $match = [];
        if (preg_match('/\/Type \/Catalog [^\n]*\/PageLabels << \/Nums \[(.*?) \] >>/', $raw, $match) !== 1) {
            return null;
        }

        return $match[1] ?? '';
    }

    public function testDefaultDocumentHasNoPageLabels(): void
    {
        $pdf = $this->newFooterPdf(2, 0);

        $this->assertNull($this->getPageLabelNums($pdf));
    }

    public function testStartingPageNumberOneHasNoPageLabels(): void
    {
        $pdf = $this->newFooterPdf(2, 1);

        $this->assertNull($this->getPageLabelNums($pdf));
    }

    public function testStartingPageNumberSetsTheViewerPageLabels(): void
    {
        $pdf = $this->newFooterPdf(2, 3);

        $this->assertSame(' 0 << /S /D /St 3 >>', $this->getPageLabelNums($pdf));
    }

    public function testStartingPageNumberOffsetsTheFooterNumbers(): void
    {
        $pdf = $this->newFooterPdf(2, 3);

        // pdftotext does not always preserve the spaces around the slash.
        $compact = str_replace(' ', '', $this->extractText($pdf));
        $this->assertStringContainsString('3/4', $compact);
        $this->assertStringContainsString('4/4', $compact);
        $this->assertStringNotContainsString('1/2', $compact);
    }

    public function testPageNoFormattedUsesTheStartingPageNumber(): void
    {
        $pdf = $this->newPdf();
        $pdf->setStartingPageNumber(5);
        $pdf->AddPage();
        $pdf->AddPage();

        $this->assertSame(2, $pdf->PageNo());
        $this->assertSame('6', $pdf->PageNoFormatted());
    }

    public function testTableOfContentsPrintsOffsetNumbers(): void
    {
        $pdf = $this->newPdf();
        $pdf->setStartingPageNumber(10);
        $pdf->setFont('helvetica', '', 12);
        $pdf->AddPage();
        $pdf->Bookmark('Chapter Alpha', 0, 0);
        $pdf->Cell(0, 0, 'alpha body', 0, 1);
        $pdf->AddPage();
        $pdf->Bookmark('Chapter Beta', 0, 0);
        $pdf->Cell(0, 0, 'beta body', 0, 1);
        $pdf->addTOCPage();
        $pdf->addTOC(1, 'courier', '.', 'INDEX');
        $pdf->endTOCPage();

        $lines = explode("\n", $this->popplerTool('pdftotext', $pdf, '-layout -'));
        $toc = [];
        foreach ($lines as $line) {
            $match = [];
            if (preg_match('/^(Chapter \w+)[ .]*?(\d+)$/', trim($line), $match) === 1) {
                $toc[$match[1] ?? ''] = (int) ($match[2] ?? 0);
            }
        }

        // The TOC page is inserted first, so the chapters are on the second and third page.
        $this->assertSame(['Chapter Alpha' => 11, 'Chapter Beta' => 12], $toc);
        $this->assertSame(' 0 << /S /D /St 10 >>', $this->getPageLabelNums($pdf));
    }
}
