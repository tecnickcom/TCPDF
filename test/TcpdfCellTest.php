<?php

declare(strict_types=1);

/**
 * Cell / MultiCell / Write cursor model tests.
 *
 * @package com.tecnick.tcpdf
 */

require_once __DIR__ . '/TcpdfTestCase.php';

class TcpdfCellTest extends TcpdfTestCase
{
    public function testCellCursorAdvance(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 12);
        $pdf->setMargins(10, 10, 10);
        $pdf->AddPage();
        $pdf->setXY(10, 20);

        // ln = 0: cursor moves right by the cell width.
        $pdf->Cell(50, 8, 'one', 0, 0);
        $this->assertSame(60.0, $pdf->GetX());
        $this->assertSame(20.0, $pdf->GetY());

        // ln = 1: cursor moves below the cell, X back to the left margin.
        $pdf->Cell(50, 8, 'two', 0, 1);
        $this->assertSame(10.0, $pdf->GetX());
        $this->assertSame(28.0, $pdf->GetY());
        $this->assertSame(8.0, $pdf->getLastH());

        // ln = 2: cursor moves below, X unchanged.
        $pdf->setXY(30, 40);
        $pdf->Cell(50, 8, 'three', 0, 2);
        $this->assertSame(30.0, $pdf->GetX());
        $this->assertSame(48.0, $pdf->GetY());

        $text = $this->extractText($pdf);
        $this->assertStringContainsString('one', $text);
        $this->assertStringContainsString('two', $text);
        $this->assertStringContainsString('three', $text);
    }

    public function testCellMinimumHeightIsEnforced(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 12);
        $pdf->AddPage();
        $starty = $pdf->GetY();
        $pdf->Cell(0, 0, 'minimum height', 0, 1);
        $this->assertGreaterThan($starty, $pdf->GetY());
        $this->assertEqualsWithDelta($pdf->getCellHeight($pdf->getFontSize()), $pdf->getLastH(), 0.001);
    }

    public function testEmptyCellStillDrawsBorderAndFill(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 12);
        $pdf->AddPage();
        $pdf->setFillColor(255, 0, 0);
        $pdf->Cell(50, 10, '', 1, 1, '', true);
        $raw = $pdf->getPDFData();
        $this->assertIsString($raw);
        $this->assertStringStartsWith('%PDF-', $raw);
        $this->assertSame(10.0, $pdf->getLastH());
    }

    public function testMultiCellWrapsAndAdvances(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 12);
        $pdf->setMargins(10, 10, 10);
        $pdf->AddPage();
        $pdf->setXY(10, 20);

        $longtext = str_repeat('wrap me around the cell width please ', 10);
        $lines = $pdf->MultiCell(60, 0, $longtext, 0, 'L');
        $this->assertIsInt($lines);
        $this->assertGreaterThan(3, $lines, 'long text must wrap on multiple lines');
        $this->assertGreaterThan(20.0, $pdf->GetY(), 'cursor must move below the cell');
        $this->assertSame(10.0, $pdf->GetX(), 'default ln=1 must reset X to the left margin');
    }

    public function testMultiCellFrameContinuesOnEveryPage(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 12);
        $pdf->AddPage();
        $pdf->MultiCell(80, 0, str_repeat('frame me over the pages please ', 150), 1, 'L');

        $pages = $this->pageContents($pdf);
        $this->assertGreaterThan(2, count($pages));
        foreach ($pages as $idx => $content) {
            $this->assertMatchesRegularExpression('/ l\n/', $content, 'page ' . ($idx + 1) . ' must draw the frame');
        }
    }

    /**
     * The engine keeps only the last cell bounding box, whatever the number of cells.
     */
    public function testCellBoundingBoxesAreNotAccumulated(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 10);
        $pdf->AddPage();
        for ($idx = 1; $idx <= 200; ++$idx) {
            $pdf->Cell(40, 5, 'Cell ' . $idx, 0, 1);
        }

        $pdf->MultiCell(80, 0, str_repeat('flowing text over the pages ', 300), 1, 'L');
        $pdf->writeHTMLCell(80, 0, 15, $pdf->GetY(), '<p>one</p><p>two</p>', 1, 1);

        $accessor = new \ReflectionMethod($pdf, 'engine');
        $engine = $accessor->invoke($pdf);
        $this->assertInstanceOf(\Com\Tecnick\Pdf\Tcpdf::class, $engine);
        $property = new \ReflectionProperty(\Com\Tecnick\Pdf\Base::class, 'cellbbox');
        $boxes = $property->getValue($engine);
        $this->assertIsArray($boxes);
        $this->assertCount(1, $boxes);
    }

    /**
     * Cells drawn by the page header while a MultiCell flows to new pages do not change
     * the number of frame segments of the MultiCell.
     */
    public function testMultiCellFrameIgnoresTheHeaderCells(): void
    {
        $pdf = new class('P', 'mm', 'A4', true, 'UTF-8', false) extends TCPDF {
            #[\Override]
            public function Header(): void
            {
                $this->SetFont('helvetica', '', 8);
                $this->Cell(0, 5, 'header line one', 0, 1);
                $this->Cell(0, 5, 'header line two', 0, 1);
            }
        };
        $pdf->setPrintFooter(false);
        $pdf->setFont('helvetica', '', 12);
        $pdf->AddPage();
        $pdf->MultiCell(80, 0, str_repeat('frame me over the pages please ', 150), 1, 'L');

        $pages = $this->pageContents($pdf);
        $this->assertGreaterThan(2, count($pages));
        foreach ($pages as $idx => $content) {
            $this->assertMatchesRegularExpression('/ l\n/', $content, 'page ' . ($idx + 1) . ' must draw the frame');
        }
    }

    public function testWriteHTMLMovesTheCursorBelowTheText(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 12);
        $pdf->AddPage();
        $starty = $pdf->GetY();
        $pdf->writeHTML('<div style="text-align:center">first line</div>', true, false, true, false, '');
        $this->assertGreaterThan($starty, $pdf->GetY(), 'the cursor must move below the text');

        $pdf->writeHTML('<p>second line</p>', true, false, true, false, '');
        $this->assertGreaterThanOrEqual(
            $this->wordBox($pdf, 'first')['ymax'] - 0.1,
            $this->wordBox($pdf, 'second')['ymin'],
            'the second block must start below the first',
        );
    }

    public function testWriteFlowsFromTheCursor(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 12);
        $pdf->setMargins(10, 10, 10);
        $pdf->AddPage();
        $pdf->setXY(50, 30);

        $pdf->Write(0, 'flowing text starts at the cursor', '', false, 'L', false);
        $this->assertGreaterThan(50.0, $pdf->GetX(), 'cursor must end after the written text');
        $this->assertEqualsWithDelta(30.0, $pdf->GetY(), 0.001, 'single line keeps the same baseline');

        $pdf->Write(0, ' and continues.', '', false, 'L', true);
        $this->assertSame(10.0, $pdf->GetX(), 'ln=true must reset X to the left margin');
        $this->assertGreaterThan(30.0, $pdf->GetY());

        $text = $this->extractText($pdf);
        $this->assertStringContainsString('flowing text starts at the cursor', $text);
        $this->assertStringContainsString('and continues.', $text);
    }

    public function testTextPlacesAtAbsolutePosition(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 12);
        $pdf->AddPage();
        $pdf->Text(25, 120, 'absolutely positioned');
        $this->assertStringContainsString('absolutely positioned', $this->extractText($pdf));
    }

    public function testWriteAppliesTheLeftCellPaddingWhereverTheCursorIs(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 11);
        $pdf->setMargins(20, 20, 20);
        $pdf->setCellPaddings(1, 0, 1, 0);
        $pdf->AddPage();

        $pdf->Write(5, "first\n");
        $pdf->setX(40.0);
        $pdf->Write(5, "second\n");

        $padding = $pdf->getCellPaddings()['L'];
        $this->assertGreaterThan(0.0, $padding);

        // Both lines start one left padding to the right of their cursor.
        $topt = 72.0 / 25.4;
        $margin = $this->wordBox($pdf, 'first');
        $indented = $this->wordBox($pdf, 'second');
        $this->assertEqualsWithDelta((20.0 + $padding) * $topt, $margin['xmin'], 0.01);
        $this->assertEqualsWithDelta((40.0 + $padding) * $topt, $indented['xmin'], 0.01);
    }

    public function testWriteRightAlignsToTheRightMarginWhereverTheCursorIs(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->setMargins(11, 11, 11);
        $pdf->AddPage();

        $height = $pdf->getCellHeight($pdf->getFontSize());
        $pdf->Write($height, 'alpha', '', false, 'R', true);
        $pdf->setX(107.95);
        $pdf->Write($height, 'bravo', '', false, 'R', true);

        // The cursor limits where a right aligned line may start, it does not
        // move the edge the line is aligned to.
        $plain = $this->wordBox($pdf, 'alpha');
        $moved = $this->wordBox($pdf, 'bravo');
        $this->assertEqualsWithDelta($plain['xmax'], $moved['xmax'], 0.01);
    }

    public function testConsecutiveWriteRunsAreAdjacent(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 11);
        $pdf->setMargins(20, 20, 20);
        $pdf->setCellPaddings(1, 0, 1, 0);
        $pdf->AddPage();

        $start = $pdf->GetX();
        $pdf->Write(5, 'plain');
        $plain = (float) $pdf->GetStringWidth('plain');
        $this->assertEqualsWithDelta($start + $plain, $pdf->GetX(), 0.01);

        $pdf->setFont('helvetica', 'I', 11);
        $italic = (float) $pdf->GetStringWidth('italic');
        $pdf->Write(5, 'italic');
        $this->assertEqualsWithDelta($start + $plain + $italic, $pdf->GetX(), 0.01);

        $pdf->setFont('helvetica', 'BU', 11);
        $bold = (float) $pdf->GetStringWidth('bold');
        $pdf->Write(5, 'bold');

        // pdftotext splits a word at a visible gap: one word spanning the
        // three runs means they touch.
        $topt = 72.0 / 25.4;
        $word = $this->wordBox($pdf, 'plainitalicbold');
        $this->assertEqualsWithDelta(($start + 1.0) * $topt, $word['xmin'], 0.01);
        $this->assertEqualsWithDelta(($plain + $italic + $bold) * $topt, $word['xmax'] - $word['xmin'], 0.01);
    }

    public function testCellAfterWriteIsAdjacent(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 11);
        $pdf->setCellPaddings(1, 0, 1, 0);
        $pdf->AddPage();

        $pdf->Write(5, 'write');
        $pdf->Cell(0, 5, 'cell', 0, 1);
        $pdf->Write(5, 'text');
        $pdf->addHtmlLink('https://example.com', 'link');
        $pdf->Write(5, 'tail');

        $this->wordBox($pdf, 'writecell');
        $this->wordBox($pdf, 'textlinktail');
    }

    public function testRtlWriteRunsAreAdjacent(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 11);
        $pdf->setMargins(10, 10, 10);
        $pdf->setCellPaddings(1, 0, 1, 0);
        $pdf->setRTL(true);
        $pdf->AddPage();

        $top = $pdf->GetY();
        $pdf->Write(5, 'alpha');
        $alpha = (float) $pdf->GetStringWidth('alpha');
        $this->assertEqualsWithDelta(10.0 + $alpha, $pdf->GetX(), 0.01);
        $pdf->Write(5, 'bravo');
        $this->assertEqualsWithDelta($top, $pdf->GetY(), 0.001);
        $pdf->Cell(0, 5, 'cell', 0, 1);

        $topt = 72.0 / 25.4;
        $first = $this->wordBox($pdf, 'alpha');
        $second = $this->wordBox($pdf, 'bravo');
        $cell = $this->wordBox($pdf, 'cell');
        $this->assertEqualsWithDelta(($pdf->getPageWidth() - 11.0) * $topt, $first['xmax'], 0.01);
        $this->assertEqualsWithDelta($first['xmin'], $second['xmax'], 0.01);
        $this->assertEqualsWithDelta($second['xmin'], $cell['xmax'], 0.01);
        $this->assertEqualsWithDelta($first['ymin'], $second['ymin'], 0.01);
        $this->assertEqualsWithDelta($first['ymin'], $cell['ymin'], 0.01);
    }

    public function testWriteRunsInAColumnAreAdjacent(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 11);
        $pdf->setMargins(10, 10, 10);
        $pdf->setCellPaddings(1, 0, 1, 0);
        $pdf->AddPage();
        $pdf->setEqualColumns(2, 90);
        $pdf->selectColumn(1);

        $start = $pdf->GetX();
        $pdf->Write(5, 'left');
        $pdf->Write(5, 'right');

        $topt = 72.0 / 25.4;
        $word = $this->wordBox($pdf, 'leftright');
        $this->assertEqualsWithDelta(($start + 1.0) * $topt, $word['xmin'], 0.01);
    }

    public function testCellWiderTextStaysOnOneLine(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->AddPage();
        $text = 'The quick brown fox jumps';
        $width = (float) $pdf->GetStringWidth($text) + 1.5;

        $pdf->Cell($width, 5, $text, 0, 0, 'L');
        $pdf->Cell(10, 5, 'X', 0, 1);

        $this->assertSame(5.0, $pdf->getLastH());
        $first = $this->wordBox($pdf, 'The');
        $last = $this->wordBox($pdf, 'jumps');
        $this->assertEqualsWithDelta($first['ymin'], $last['ymin'], 0.01);
        $x = $this->wordBox($pdf, 'X');
        $this->assertEqualsWithDelta($first['ymin'], $x['ymin'], 0.01);
    }

    public function testCellWiderTextWithBorderStaysOnOneLine(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->setLineWidth(0.4);
        $pdf->AddPage();
        $text = 'The quick brown fox jumps';
        $width = (float) $pdf->GetStringWidth($text) + 0.1;

        $pdf->Cell($width, 5, $text, 1, 1, 'L');

        $first = $this->wordBox($pdf, 'The');
        $last = $this->wordBox($pdf, 'jumps');
        $this->assertEqualsWithDelta($first['ymin'], $last['ymin'], 0.01);
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: string}>
     */
    public static function overflowAlignmentProvider(): array
    {
        return [
            'left' => ['L', false, 'start'],
            'right' => ['R', false, 'end'],
            'center' => ['C', false, 'center'],
            'justify' => ['J', false, 'start'],
            'rtl default' => ['', true, 'end'],
            'rtl justify' => ['J', true, 'end'],
            'rtl left' => ['L', true, 'start'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('overflowAlignmentProvider')]
    public function testCellOverflowFollowsAlignment(string $align, bool $rtl, string $anchor): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->setRTL($rtl);
        $pdf->AddPage();
        $pdf->setCellPaddings(1, 0, 2, 0);
        // Cell box spans [100, 110] mm on both directions.
        $pdf->setX($rtl ? $pdf->getPageWidth() - 110 : 100);
        $pdf->Cell(10, 5, 'overflowing', 0, 0, $align);

        $box = $this->wordBox($pdf, 'overflowing');
        $k = 72 / 25.4;
        $this->assertGreaterThan(10 * $k, $box['xmax'] - $box['xmin']);
        match ($anchor) {
            'start' => $this->assertEqualsWithDelta(101 * $k, $box['xmin'], 0.1),
            'end' => $this->assertEqualsWithDelta(108 * $k, $box['xmax'], 0.1),
            default => $this->assertEqualsWithDelta(104.5 * $k, ($box['xmin'] + $box['xmax']) / 2, 0.1),
        };
    }

    public function testCellFittingTextKeepsAlignment(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->AddPage();
        $pdf->setCellPaddings(1, 0, 2, 0);
        $pdf->setX(100);
        $pdf->Cell(40, 5, 'fits', 0, 1, 'R');

        $k = 72 / 25.4;
        $this->assertEqualsWithDelta(138 * $k, $this->wordBox($pdf, 'fits')['xmax'], 0.1);
    }

    public function testRtlStretchedCellTextStaysInsideTheCell(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->setRTL(true);
        $pdf->AddPage();
        // In RTL setX() is measured from the right page edge.
        $pdf->setX(100);
        $right = $pdf->getPageWidth() - 100;
        $pdf->Cell(20, 5, 'stretched', 1, 0, '', false, '', 2);

        $box = $this->wordBox($pdf, 'stretched');
        $k = 72 / 25.4;
        $this->assertGreaterThanOrEqual((($right - 20) * $k) - 0.1, $box['xmin']);
        $this->assertLessThanOrEqual(($right * $k) + 0.1, $box['xmax']);
    }

    public function testCellOverflowKeepsTheBorderGeometry(): void
    {
        $fits = $this->borderedCellContent('ab');
        $overflows = $this->borderedCellContent('overflowing text');

        $this->assertStringContainsString(' re', $fits);
        $this->assertSame($this->boxOperators($fits), $this->boxOperators($overflows));
        $fitsorigin = [];
        // Same text origin: the overflowing text starts where the fitting one does.
        $this->assertSame(1, preg_match('/([\d.]+ [\d.]+) Td \(ab\)/', $fits, $fitsorigin));
        $this->assertStringContainsString(($fitsorigin[1] ?? '') . ' Td (overflowing text)', $overflows);
    }

    /**
     * Decompressed page content of a document holding one filled cell with
     * a 1 mm border.
     *
     * @param array{0: float, 1: float} $margins Left and top cell margins.
     */
    private function borderedCellContent(
        string $txt,
        string $mode = 'ext',
        int $stretch = 0,
        array $margins = [0.0, 0.0],
    ): string {
        $pdf = $this->newPdf();
        $pdf->setCellMargins($margins[0], $margins[1], 0, 0);
        $pdf->setFont('helvetica', '', 9);
        $pdf->AddPage();
        $pdf->setXY(50, 50);
        $pdf->Cell(10, 5, $txt, ['LTRB' => ['width' => 1], 'mode' => $mode], 0, 'L', true, '', $stretch);

        $raw = (string) $pdf->getPDFData();
        $streams = [];
        preg_match_all('/stream\r?\n(.*?)\nendstream/s', $raw, $streams);
        $content = '';
        foreach ($streams[1] ?? [] as $stream) {
            if (!str_starts_with($stream, "\x78")) {
                continue;
            }

            $data = gzuncompress($stream);
            if (is_string($data) && str_contains($data, 'BT')) {
                $content .= $data;
            }
        }

        return $content;
    }

    /**
     * Decompressed content streams of the document pages that hold text.
     *
     * @return list<string>
     */
    private function pageContents(TCPDF $pdf): array
    {
        $raw = (string) $pdf->getPDFData();
        $streams = [];
        preg_match_all('/stream\r?\n(.*?)\nendstream/s', $raw, $streams);
        $pages = [];
        foreach ($streams[1] ?? [] as $stream) {
            if (!str_starts_with($stream, "\x78")) {
                continue;
            }

            $data = gzuncompress($stream);
            if (is_string($data) && str_contains($data, 'BT')) {
                $pages[] = $data;
            }
        }

        return $pages;
    }

    /**
     * Graphics state lines of a content stream, without text objects.
     */
    private function boxOperators(string $content): string
    {
        return (string) preg_replace('/^BT .*$/m', '', $content);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function stretchModeProvider(): array
    {
        return [
            'scale if needed' => [1],
            'force scale' => [2],
            'space if needed' => [3],
            'force space' => [4],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stretchModeProvider')]
    public function testStretchedTextInFilledCellUsesTheTextColor(int $stretch): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->AddPage();
        $pdf->setFillColor(255, 255, 0);
        $pdf->setTextColor(255, 0, 0);
        $pdf->Cell(20, 5, 'stretched text wider than the cell', 1, 1, 'L', true, '', $stretch);

        $this->assertSame('1.000000 0.000000 0.000000 rg', $this->colorAtText($pdf, 'stretched', 'rg'));
    }

    public function testStretchedTextOutlineUsesTheDrawColor(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->AddPage();
        $pdf->setDrawColor(0, 255, 0);
        $pdf->setTextRenderingMode(0.2, false);
        $border = ['LTRB' => ['width' => 1, 'color' => [0, 0, 255]]];
        $pdf->Cell(20, 5, 'stretched text wider than the cell', $border, 1, 'L', false, '', 1);

        $this->assertSame('0.000000 1.000000 0.000000 RG', $this->colorAtText($pdf, 'stretched', 'RG'));
    }

    public function testEmptyFilledCellKeepsTheGraphicsState(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->AddPage();
        $pdf->setDrawColor(0, 255, 0);
        $pdf->setTextRenderingMode(0.2, false);
        $border = ['LTRB' => ['width' => 1, 'color' => [0, 0, 255]]];
        $pdf->Cell(20, 5, '', $border, 1, 'L', true);
        $pdf->Cell(20, 5, 'after', 0, 1);

        $this->assertSame('0.000000 1.000000 0.000000 RG', $this->colorAtText($pdf, 'after', 'RG'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function borderModeProvider(): array
    {
        return ['normal' => ['normal'], 'external' => ['ext'], 'internal' => ['int']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('borderModeProvider')]
    public function testCellBorderPositionDoesNotDependOnTheText(string $mode): void
    {
        $fits = $this->boxPath($this->borderedCellContent('ab', $mode));

        $this->assertNotSame('', $fits);
        $this->assertSame($fits, $this->boxPath($this->borderedCellContent('stretched text', $mode, 1)));
        $this->assertSame($fits, $this->boxPath($this->borderedCellContent('stretched text', $mode, 3)));
        $this->assertSame($fits, $this->boxPath($this->borderedCellContent('', $mode)));
    }

    public function testStretchedTextStaysInsideAnInternalBorder(): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->AddPage();
        $pdf->setXY(50, 50);
        $border = ['LTRB' => ['width' => 3], 'mode' => 'int'];
        $pdf->Cell(30, 12, 'stretchedtextwiderthanthecell', $border, 1, 'L', false, '', 1);

        $box = $this->wordBox($pdf, 'stretchedtextwiderthanthecell');
        $topt = 72 / 25.4;
        $this->assertEqualsWithDelta(53 * $topt, $box['xmin'], 0.1);
        $this->assertEqualsWithDelta(77 * $topt, $box['xmax'], 0.1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stretchModeProvider')]
    public function testStretchIsIgnoredWithoutRoomForTheText(int $stretch): void
    {
        foreach ([1.0, 2.0] as $width) {
            $pdf = $this->newPdf();
            $pdf->setFont('helvetica', '', 9);
            $pdf->AddPage();
            $border = ['LTRB' => ['width' => $width], 'mode' => 'int'];
            $pdf->Cell(2, 8, 'text', $border, 1, 'L', true, '', $stretch);

            $content = implode("\n", $this->pageContents($pdf));
            $this->assertStringContainsString('(text) Tj', $content);
            $this->assertStringNotContainsString(' cm', $content);
            $this->assertStringNotContainsString(' Tc', $content);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('borderModeProvider')]
    public function testCellTextKeepsThePaddingInEveryBorderMode(string $mode): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->setCellPaddings(4, 0, 4, 0);
        $pdf->AddPage();
        $border = ['LTRB' => ['width' => 1], 'mode' => $mode];
        $pdf->setXY(50, 50);
        $pdf->Cell(40, 8, 'left', $border, 0, 'L');
        $pdf->setXY(50, 70);
        $pdf->Cell(40, 8, 'right', $border, 0, 'R');

        $topt = 72 / 25.4;
        $this->assertEqualsWithDelta(54 * $topt, $this->wordBox($pdf, 'left')['xmin'], 0.1);
        $this->assertEqualsWithDelta(86 * $topt, $this->wordBox($pdf, 'right')['xmax'], 0.1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('borderModeProvider')]
    public function testCellMarginsMoveTheBoxWithTheText(string $mode): void
    {
        $margins = [5.0, 2.0];
        $fits = $this->boxPath($this->borderedCellContent('ab', $mode, 0, $margins));

        $this->assertNotSame($this->boxPath($this->borderedCellContent('ab', $mode)), $fits);
        foreach ([['', 0], ['stretched text', 0], ['stretched text', 1], ['stretched text', 3]] as [$txt, $stretch]) {
            $this->assertSame($fits, $this->boxPath($this->borderedCellContent($txt, $mode, $stretch, $margins)));
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rtlProvider')]
    public function testStretchedTextStaysInsideACellWithMargins(bool $rtl): void
    {
        $pdf = $this->newPdf();
        $pdf->setFont('helvetica', '', 9);
        $pdf->setCellMargins(5, 2, 0, 0);
        $pdf->AddPage();
        $pdf->setRTL($rtl);
        $pdf->setXY($rtl ? $pdf->getPageWidth() - 80 : 50, 50);
        $pdf->Cell(30, 8, 'stretchedtextwiderthanthecell', 1, 1, '', false, '', 1);

        $box = $this->wordBox($pdf, 'stretchedtextwiderthanthecell');
        $topt = 72 / 25.4;
        $this->assertEqualsWithDelta(56 * $topt, $box['xmin'], 0.1);
        $this->assertEqualsWithDelta(84 * $topt, $box['xmax'], 0.1);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function rtlProvider(): array
    {
        return ['ltr' => [false], 'rtl' => [true]];
    }

    public function testCellLinkCoversTheCellWithMargins(): void
    {
        $pdf = $this->newPdf('P', 'pt');
        $pdf->setFont('helvetica', '', 9);
        $pdf->setCellMargins(20, 10, 0, 0);
        $pdf->AddPage();
        $pdf->setXY(100, 100);
        $pdf->Cell(50, 30, 'link', 0, 1, 'L', false, 'https://example.com');

        $rect = [];
        $this->assertSame(1, preg_match(
            '/\/Rect \[\s*([\d.]+) ([\d.]+) ([\d.]+) ([\d.]+)/',
            (string) $pdf->getPDFData(),
            $rect,
        ));
        $this->assertEqualsWithDelta(120.0, (float) ($rect[1] ?? 0), 0.01);
        $this->assertEqualsWithDelta(170.0, (float) ($rect[3] ?? 0), 0.01);
        $this->assertEqualsWithDelta($pdf->getPageHeight() - 110, (float) ($rect[4] ?? 0), 0.01);
    }

    /**
     * Path construction and painting operators of a content stream.
     */
    private function boxPath(string $content): string
    {
        $lines = [];
        preg_match_all('/^(?:[-\d. ]+ (?:re|m|l)|[bBfsS])$/m', $content, $lines);
        return implode("\n", $lines[0] ?? []);
    }

    /**
     * Last color operator ('rg' or 'RG') in effect where a text is shown,
     * following the q/Q graphics state stack.
     */
    private function colorAtText(TCPDF $pdf, string $text, string $operator): string
    {
        $color = '';
        $stack = [];
        $items = [];
        $pattern = '/\((?:\\\\.|[^\\\\)])*\)|(?:[\d.]+ ){3}(?:rg|RG)\b|(?<![^\s])[qQ](?![^\s])/s';
        preg_match_all($pattern, implode("\n", $this->pageContents($pdf)), $items);
        foreach ($items[0] ?? [] as $item) {
            if ($item === 'q') {
                $stack[] = $color;
            } elseif ($item === 'Q') {
                $color = (string) array_pop($stack);
            } elseif (str_starts_with($item, '(' . $text)) {
                return $color;
            } elseif (str_ends_with($item, ' ' . $operator)) {
                $color = $item;
            }
        }

        $this->fail('text "' . $text . '" must be present');
    }
}
