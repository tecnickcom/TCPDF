<?php

declare(strict_types=1);

/**
 * Cursor position after writeHTML() and writeHTMLCell().
 *
 * @package com.tecnick.tcpdf
 */

require_once __DIR__ . '/TcpdfTestCase.php';

class TcpdfHtmlFlowTest extends TcpdfTestCase
{
    private const string TABLE = '<table border="1"><tr><td>cell</td></tr></table>';

    /**
     * Create an A4 document with 10mm margins and a 10pt font.
     */
    private function newHtmlPdf(): TCPDF
    {
        $pdf = $this->newPdf();
        $pdf->setMargins(10, 10, 10);
        $pdf->setAutoPageBreak(true, 10);
        $pdf->AddPage();
        $pdf->setFont('helvetica', '', 10);
        return $pdf;
    }

    /**
     * Height taken by the given HTML in a new document.
     */
    private function htmlHeight(string $html): float
    {
        $pdf = $this->newHtmlPdf();
        $top = $pdf->GetY();
        $pdf->writeHTML($html, true, false, true, false, '');
        return $pdf->GetY() - $top;
    }

    /**
     * Distance between two lines of 10pt text.
     */
    private function linePitch(): float
    {
        $pdf = $this->newHtmlPdf();
        return $pdf->getCellHeight($pdf->getFontSize());
    }

    public function testEachTrailingBreakAfterTheFirstAddsALine(): void
    {
        $text = $this->htmlHeight('TEXT');

        $this->assertEqualsWithDelta($this->linePitch(), $text, 0.001);
        $this->assertEqualsWithDelta($text, $this->htmlHeight('TEXT<br/>'), 0.001);
        $this->assertEqualsWithDelta($text + $this->linePitch(), $this->htmlHeight('TEXT<br/><br/>'), 0.001);
    }

    public function testTrailingBreakAfterATableKeepsTheCursorBelowTheTable(): void
    {
        $table = $this->htmlHeight(self::TABLE);

        $this->assertEqualsWithDelta($table, $this->htmlHeight(self::TABLE . '<br/>'), 0.001);
        $this->assertEqualsWithDelta($table + $this->linePitch(), $this->htmlHeight(self::TABLE . '<br/><br/>'), 0.001);
    }

    public function testTrailingBreakAfterABlockAddsALine(): void
    {
        foreach (['<p>P</p>', '<h3>H</h3>', '<ul><li>x</li></ul>'] as $block) {
            $this->assertEqualsWithDelta(
                $this->htmlHeight($block) + $this->linePitch(),
                $this->htmlHeight($block . '<br/>'),
                0.001,
                $block,
            );
        }
    }

    public function testFixedRowHeightMovesTheCursorBelowTheTable(): void
    {
        $height = $this->htmlHeight('<table border="1"><tr><td height="60">a</td></tr></table>');

        // 60 CSS pixels, plus the line after a trailing table.
        $this->assertGreaterThan(((60 * 25.4) / 96) + $this->linePitch() - 0.001, $height);
    }

    public function testCellPaddingMovesTheCursorBelowTheTable(): void
    {
        $plain = $this->htmlHeight('<table border="1"><tr><td>a</td></tr></table>');
        $padded = $this->htmlHeight('<table border="1" cellpadding="10"><tr><td>a</td></tr></table>');

        // 10 CSS pixels above and below the cell content.
        $this->assertEqualsWithDelta($plain + ((20 * 25.4) / 96), $padded, 0.01);
    }

    public function testBlockPaddingAndBorderMoveTheCursorBelowTheBlock(): void
    {
        $height = $this->htmlHeight('<div style="padding:20px;border:1px solid black">a</div>');

        $this->assertGreaterThan($this->linePitch() + ((40 * 25.4) / 96) - 0.001, $height);
    }

    public function testSplitParagraphsEndWhereASingleCallEnds(): void
    {
        $split = $this->newHtmlPdf();
        $split->writeHTML('<p>A</p>', true, false, true, false, '');
        $split->writeHTML('<p>B</p>', true, false, true, false, '');

        $single = $this->newHtmlPdf();
        $single->writeHTML('<p>A</p><p>B</p>', true, false, true, false, '');

        $this->assertEqualsWithDelta($single->GetY(), $split->GetY(), 0.001);
    }

    public function testFixedHeightCellMovesTheCursorBelowTheCell(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->writeHTMLCell(80, 30, 20, 20, 'short', 1, 1);
        $this->assertEqualsWithDelta(50.0, $pdf->GetY(), 0.001);
        $this->assertEqualsWithDelta(10.0, $pdf->GetX(), 0.001);

        $pdf = $this->newHtmlPdf();
        $pdf->writeHTMLCell(80, 30, 20, 20, 'short', 1, 2);
        $this->assertEqualsWithDelta(50.0, $pdf->GetY(), 0.001);
    }

    public function testCellWithoutLineBreakReturnsToItsTop(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->writeHTMLCell(80, 0, 20, 20, 'a<br/>b<br/>c', 1, 0);

        $this->assertEqualsWithDelta(20.0, $pdf->GetY(), 0.001);
        $this->assertEqualsWithDelta(100.0, $pdf->GetX(), 0.001);
    }

    public function testFlowAcrossPagesEndsBelowItsLastLine(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->writeHTML(str_repeat('<p>Paragraph of text.</p>', 60) . 'LAST<br/><br/>', true, false, true, false, '');

        $this->assertSame(2, $pdf->getPage());
        $box = $this->wordBox($pdf, 'LAST');
        $lastbottom = ($box['ymax'] * 25.4) / 72;
        $this->assertGreaterThan($lastbottom + ($this->linePitch() / 2), $pdf->GetY());
    }

    public function testWriteHtmlWithoutLineBreakKeepsTheCursorAfterTheText(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->writeHTML('FIRST line<br/>second', false, false, true, false, '');
        $endx = $pdf->GetX();

        $this->assertEqualsWithDelta(10.0 + $this->linePitch(), $pdf->GetY(), 0.001, 'top of the last line');

        $pdf->writeHTML('THIRD', false, false, true, false, '');

        $second = $this->wordBox($pdf, 'secondTHIRD');
        $this->assertGreaterThan($endx, $pdf->GetX(), 'the cursor must follow the continued text');
        $this->assertEqualsWithDelta(10.0, ($second['xmin'] * 25.4) / 72, 0.1, 'the line must continue');
    }

    public function testWriteHtmlContinuationWrapsToTheMargin(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->writeHTML('START', false, false, true, false, '');
        $pdf->writeHTML(str_repeat('word ', 60) . 'END', false, false, true, false, '');

        $start = $this->wordBox($pdf, 'STARTword');
        $end = $this->wordBox($pdf, 'END');
        $this->assertGreaterThan($start['ymax'], $end['ymin'], 'the text must wrap below the first line');
        $this->assertStringContainsString('END', $this->extractText($pdf));
        $this->assertLessThan(200.0, $pdf->GetX());
    }

    public function testWriteHtmlEndingWithABreakMovesToTheNextLine(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->setX(50);
        $pdf->writeHTML('TEXT<br/>', false, false, true, false, '');

        $this->assertEqualsWithDelta(10.0 + $this->linePitch(), $pdf->GetY(), 0.001);
        $this->assertEqualsWithDelta(10.0, $pdf->GetX(), 0.001);
    }

    public function testBlockAfterAnInlineEndStartsBelowTheLine(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->writeHTML('inline', false, false, true, false, '');
        $pdf->writeHTML('<p>para</p>', true, false, true, false, '');

        $inline = $this->wordBox($pdf, 'inline');
        $para = $this->wordBox($pdf, 'para');
        $this->assertGreaterThanOrEqual($inline['ymax'], $para['ymin']);
        $this->assertEqualsWithDelta($inline['xmin'], $para['xmin'], 0.1);
    }

    public function testMovedCursorDoesNotContinueTheLine(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->writeHTML('inline', false, false, true, false, '');
        $pdf->setXY(60, 40);
        $pdf->writeHTML('moved', true, false, true, false, '');

        $moved = $this->wordBox($pdf, 'moved');
        $this->assertEqualsWithDelta(60.0, ($moved['xmin'] * 25.4) / 72, 0.1);
    }

    public function testRightToLeftContinuationEndsAtThePreviousText(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->setRTL(true);
        $pdf->writeHTML('ghi', false, false, true, false, '');
        $pdf->writeHTML('def', true, false, true, false, '');

        $ghi = $this->wordBox($pdf, 'ghi');
        $def = $this->wordBox($pdf, 'def');
        $this->assertEqualsWithDelta($ghi['xmin'], $def['xmax'], 0.5, 'the text must sit left of the previous text');
        $this->assertEqualsWithDelta($ghi['ymin'], $def['ymin'], 0.1, 'the text must stay on the same line');
    }

    public function testContinuationEndsBelowTheContinuedLine(): void
    {
        $pdf = $this->newHtmlPdf();
        $pdf->writeHTML('<span style="font-size:24pt">BIG</span> small', false, false, true, false, '');
        $pdf->writeHTML(' next', true, false, true, false, '');
        $pdf->writeHTML('FOLLOW', true, false, true, false, '');

        $big = $this->wordBox($pdf, 'BIG');
        $follow = $this->wordBox($pdf, 'FOLLOW');
        $this->assertGreaterThan($big['ymax'], $follow['ymin']);
    }
}
