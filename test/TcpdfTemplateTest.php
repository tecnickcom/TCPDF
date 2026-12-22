<?php

declare(strict_types=1);

/**
 * XObject template tests: startTemplate(), endTemplate() and printTemplate().
 *
 * @package com.tecnick.tcpdf
 */

require_once __DIR__ . '/TcpdfTestCase.php';
require_once __DIR__ . '/TcpdfHtmlTagTestPdf.php';

class TcpdfTemplateTest extends TcpdfTestCase
{
    private const string LINK = 'https://tcpdf.org/';

    /**
     * Document with one page, helvetica 12 and 10 mm margins (20 mm bottom).
     */
    private function templatePdf(?TCPDF $pdf = null): TCPDF
    {
        $pdf ??= $this->newPdf();
        $pdf->setCompression(false);
        $pdf->setMargins(10, 10, 10);
        $pdf->setAutoPageBreak(true, 20);
        $pdf->setFont('helvetica', '', 12);
        $pdf->AddPage();

        return $pdf;
    }

    /**
     * Raw document data.
     */
    private function raw(TCPDF $pdf): string
    {
        $raw = $pdf->getPDFData();
        $this->assertIsString($raw);

        return $raw;
    }

    /**
     * Dictionary and decoded stream of an object.
     *
     * @return array{dict: string, stream: string}
     */
    private function getObject(string $raw, int $oid): array
    {
        $match = [];
        $found = preg_match('/(?:^|\n)' . $oid . ' 0 obj\n(.*?)\nendobj/s', $raw, $match);
        $this->assertSame(1, $found, 'object ' . $oid . ' must be written');
        $body = $match[1] ?? '';
        $parts = preg_split('/\s?stream\n/', $body, 2);
        $this->assertIsArray($parts);
        $stream = $parts[1] ?? '';
        if (str_ends_with($stream, "\nendstream")) {
            $stream = substr($stream, 0, -10);
        }

        if (str_starts_with($stream, "\x78")) {
            $data = gzuncompress($stream);
            $stream = is_string($data) ? $data : '';
        }

        return ['dict' => $parts[0], 'stream' => $stream];
    }

    /**
     * Object of a template.
     *
     * @return array{dict: string, stream: string}
     */
    private function getTemplateObject(string $raw, string $tid): array
    {
        return $this->getObject($raw, (int) substr($tid, 2));
    }

    /**
     * Decoded content stream of each page, in page order.
     *
     * @return list<string>
     */
    private function pageStreams(string $raw): array
    {
        $out = [];
        foreach ($this->pageDicts($raw) as $dict) {
            $match = [];
            if (preg_match('/\/Contents ([0-9]+) 0 R/', $dict, $match) === 1) {
                $out[] = $this->getObject($raw, (int) ($match[1] ?? 0))['stream'];
            }
        }

        return $out;
    }

    /**
     * Dictionary of each page, in page order.
     *
     * @return list<string>
     */
    private function pageDicts(string $raw): array
    {
        $kids = [];
        $this->assertSame(1, preg_match('/\/Type \/Pages \/Kids \[([^\]]*)\]/', $raw, $kids));
        $refs = [];
        preg_match_all('/([0-9]+) 0 R/', $kids[1] ?? '', $refs);
        $out = [];
        foreach ($refs[1] ?? [] as $oid) {
            $out[] = $this->getObject($raw, (int) $oid)['dict'];
        }

        return $out;
    }

    /**
     * Annotations of a page, with the rectangle in mm from the top left of the page.
     *
     * @return list<array{subtype: string, x: float, y: float, w: float, h: float, dict: string}>
     */
    private function annotations(TCPDF $pdf, string $raw, int $page = 1): array
    {
        $dict = $this->pageDicts($raw)[$page - 1] ?? '';
        $list = [];
        if (preg_match('/\/Annots \[([^\]]*)\]/', $dict, $list) !== 1) {
            return [];
        }

        $refs = [];
        preg_match_all('/([0-9]+) 0 R/', $list[1] ?? '', $refs);
        $ptmm = 72.0 / 25.4;
        $pageh = $pdf->getPageHeight($page) * $ptmm;
        $out = [];
        foreach ($refs[1] ?? [] as $oid) {
            $annot = $this->getObject($raw, (int) $oid)['dict'];
            $subtype = [];
            $rect = [];
            preg_match('/\/Subtype \/([A-Za-z]+)/', $annot, $subtype);
            $this->assertSame(1, preg_match('/\/Rect \[([-0-9.]+) ([-0-9.]+) ([-0-9.]+) ([-0-9.]+)\]/', $annot, $rect));
            $x1 = (float) ($rect[1] ?? 0);
            $y1 = (float) ($rect[2] ?? 0);
            $x2 = (float) ($rect[3] ?? 0);
            $y2 = (float) ($rect[4] ?? 0);
            $out[] = [
                'subtype' => $subtype[1] ?? '',
                'x' => $x1 / $ptmm,
                'y' => ($pageh - $y2) / $ptmm,
                'w' => ($x2 - $x1) / $ptmm,
                'h' => ($y2 - $y1) / $ptmm,
                'dict' => $annot,
            ];
        }

        return $out;
    }

    /**
     * Asserts the rectangle of an annotation in mm.
     *
     * @param ?array{subtype: string, x: float, y: float, w: float, h: float, dict: string} $annot
     * @param array{0: float, 1: float, 2: float, 3: float} $rect
     */
    private function assertRect(?array $annot, array $rect): void
    {
        $this->assertNotNull($annot);
        $this->assertEqualsWithDelta($rect, [$annot['x'], $annot['y'], $annot['w'], $annot['h']], 0.01);
    }

    /**
     * Asserts that each reference has its object and that only object 0 is free.
     */
    private function assertObjectsResolved(string $raw): void
    {
        $objs = [];
        preg_match_all('/(?:^|\n)([0-9]+) 0 obj\b/', $raw, $objs);
        $written = array_flip($objs[1] ?? []);
        $refs = [];
        preg_match_all('/\b([0-9]+) 0 R\b/', $raw, $refs);
        foreach (array_unique($refs[1] ?? []) as $oid) {
            $this->assertArrayHasKey($oid, $written, 'reference to a missing object: ' . $oid);
        }

        $xref = [];
        $this->assertSame(1, preg_match('/\nxref\n0 [0-9]+\n(.*?)trailer/s', $raw, $xref));
        $this->assertSame(1, substr_count($xref[1] ?? '', ' f '), 'free entries other than object 0');
    }

    public function testLinksInATemplateAreAddedToThePageAnnotations(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate();
        foreach (['A', 'B', 'C'] as $idx => $txt) {
            $pdf->Text(0, $idx * 5, $txt, 0, false, true, 0, 0, '', false, self::LINK);
        }

        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid);
        $raw = $this->raw($pdf);

        $this->assertDoesNotMatchRegularExpression('/^[0-9]+$/m', $this->pageStreams($raw)[0] ?? '');
        $links = $this->annotations($pdf, $raw);
        $this->assertCount(3, $links);
        foreach ($links as $idx => $link) {
            $this->assertSame('Link', $link['subtype']);
            $this->assertEqualsWithDelta([10.0, 10.0 + ($idx * 5)], [$link['x'], $link['y']], 0.01);
        }
    }

    public function testTemplateAnnotationsFollowEachPlacement(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(60, 20);
        $pdf->Cell(20, 10, 'LNK', 1, 0, 'C', false, self::LINK);
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30);
        $pdf->printTemplate($tid, 100, 30, 120, 40);
        $pdf->AddPage();
        $pdf->printTemplate($tid, 20, 200);
        $raw = $this->raw($pdf);

        $first = $this->annotations($pdf, $raw);
        $second = $this->annotations($pdf, $raw, 2);
        $this->assertCount(2, $first);
        $this->assertCount(1, $second);
        $this->assertRect($first[0] ?? null, [20.0, 30.0, 20.0, 10.0]);
        $this->assertRect($first[1] ?? null, [100.0, 30.0, 40.0, 20.0]);
        $this->assertRect($second[0] ?? null, [20.0, 200.0, 20.0, 10.0]);
    }

    public function testInternalLinkInATemplateTargetsItsDestination(): void
    {
        $pdf = $this->templatePdf();
        $pdf->AddPage();
        $lnk = $pdf->AddLink();
        $pdf->setLink($lnk, 50, 2);
        $pdf->setPage(1);
        $pdf->startTemplate(60, 20);
        $pdf->Cell(20, 10, 'GO', 1, 0, 'C', false, $lnk);
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30);
        $raw = $this->raw($pdf);

        $links = $this->annotations($pdf, $raw);
        $this->assertCount(1, $links);
        $kids = [];
        $this->assertSame(1, preg_match('/\/Type \/Pages \/Kids \[ [0-9]+ 0 R ([0-9]+) 0 R/', $raw, $kids));
        $dest = [];
        $this->assertSame(1, preg_match(
            '/\/Dest \[([0-9]+) 0 R \/XYZ [-0-9.]+ ([-0-9.]+)/',
            $links[0]['dict'] ?? '',
            $dest,
        ));
        $this->assertSame($kids[1] ?? '', $dest[1] ?? '');
        $this->assertEqualsWithDelta(((297.0 - 50.0) * 72.0) / 25.4, (float) ($dest[2] ?? 0), 0.01);
    }

    public function testSetLinkAfterTheLinkIsDrawnMovesItsDestination(): void
    {
        $pdf = $this->templatePdf();
        $lnk = $pdf->AddLink();
        $pdf->startTemplate(60, 20);
        $pdf->Cell(20, 10, 'GO', 1, 0, 'C', false, $lnk);
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30);
        $pdf->setXY(20, 60);
        $pdf->Cell(20, 10, 'ALSO', 1, 0, 'C', false, $lnk);
        $pdf->AddPage();
        $pdf->setLink($lnk, 50, 2);
        $raw = $this->raw($pdf);

        $links = $this->annotations($pdf, $raw);
        $this->assertCount(2, $links);
        $kids = [];
        $this->assertSame(1, preg_match('/\/Type \/Pages \/Kids \[ [0-9]+ 0 R ([0-9]+) 0 R/', $raw, $kids));
        foreach ($links as $link) {
            $dest = [];
            $this->assertSame(1, preg_match('/\/Dest \[([0-9]+) 0 R \/XYZ [-0-9.]+ ([-0-9.]+)/', $link['dict'], $dest));
            $this->assertSame($kids[1] ?? '', $dest[1] ?? '');
            $this->assertEqualsWithDelta(((297.0 - 50.0) * 72.0) / 25.4, (float) ($dest[2] ?? 0), 0.01);
        }
    }

    public function testAnnotationInATemplateIsPlacedWithTheTemplate(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(60, 20);
        $pdf->Annotation(30, 2, 5, 5, 'note', ['Subtype' => 'Text', 'Name' => 'Comment']);
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30);
        $pdf->printTemplate($tid, 100, 30, 120, 40);
        $raw = $this->raw($pdf);

        $notes = $this->annotations($pdf, $raw);
        $this->assertCount(2, $notes);
        $this->assertSame('Text', $notes[0]['subtype'] ?? '');
        $this->assertRect($notes[0] ?? null, [50.0, 32.0, 5.0, 5.0]);
        $this->assertRect($notes[1] ?? null, [160.0, 34.0, 10.0, 10.0]);
    }

    public function testHtmlInATemplateIsDrawnInTheTemplate(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(100, 30);
        $pdf->writeHTML('<p>See <a href="' . self::LINK . '">the site</a> now.</p>');
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30);
        $raw = $this->raw($pdf);

        $this->assertStringNotContainsString('(See', $this->pageStreams($raw)[0] ?? '');
        $this->assertStringContainsString('See', $this->getTemplateObject($raw, $tid)['stream']);
        $links = $this->annotations($pdf, $raw);
        $this->assertCount(1, $links);
        $this->assertGreaterThanOrEqual(19.999, $links[0]['x'] ?? 0.0);
        $this->assertGreaterThanOrEqual(29.999, $links[0]['y'] ?? 0.0);
        $this->assertLessThanOrEqual(60.0, ($links[0]['y'] ?? 0.0) + ($links[0]['h'] ?? 0.0));
    }

    public function testLongHtmlInATemplateAddsNoPage(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(100, 50);
        $pdf->writeHTML(str_repeat('<p>Para <a href="' . self::LINK . '">link</a> text.</p>', 80));
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30);
        $raw = $this->raw($pdf);

        $this->assertSame(1, $pdf->getNumPages());
        $links = $this->annotations($pdf, $raw);
        $this->assertNotEmpty($links);
        foreach ($links as $link) {
            $this->assertLessThanOrEqual(80.01, $link['y'] + $link['h']);
        }
    }

    public function testNestedTemplateCarriesItsAnnotations(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(40, 10);
        $pdf->Cell(20, 10, 'IN', 1, 0, 'C', false, self::LINK);
        $inner = (string) $pdf->endTemplate();
        $pdf->startTemplate(100, 40);
        $pdf->printTemplate($inner, 10, 10);
        $pdf->Cell(20, 10, 'OUT', 1, 0, 'C', false, 'https://example.org/');
        $outer = (string) $pdf->endTemplate();
        $pdf->printTemplate($outer, 20, 50);
        $raw = $this->raw($pdf);

        $links = $this->annotations($pdf, $raw);
        $this->assertCount(2, $links);
        $this->assertRect($links[0] ?? null, [30.0, 60.0, 20.0, 10.0]);
        $this->assertRect($links[1] ?? null, [20.0, 50.0, 20.0, 10.0]);
        $this->assertStringContainsString('/' . $inner . ' Do', $this->getTemplateObject($raw, $outer)['stream']);
    }

    public function testFormFieldsInATemplateKeepThePageGeometry(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(100, 30);
        $pdf->TextField('fld', 40, 6, [], [], 0, 0);
        $pdf->Button('btn', 30, 6, 'Go', 'print()', [], [], 50, 0);
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30);
        $pdf->setXY(20, 100);
        $pdf->Cell(40, 10, 'page text', 1, 1);
        $raw = $this->raw($pdf);

        $this->assertSame(1, $pdf->getNumPages());
        $this->assertEqualsWithDelta(110.0, $pdf->GetY(), 0.001);
        $this->assertEqualsWithDelta(297.0, $pdf->getPageHeight(), 0.001);
        $widgets = $this->annotations($pdf, $raw);
        $this->assertCount(2, $widgets);
        $this->assertRect($widgets[0] ?? null, [20.0, 30.0, 40.0, 6.0]);
        $this->assertRect($widgets[1] ?? null, [70.0, 30.0, 30.0, 6.0]);
    }

    public function testRadioGroupInATemplateListsEachWidgetOnce(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(80, 30);
        $pdf->RadioButton('grp', 5, [], [], 'A', true, 0, 0);
        $pdf->RadioButton('grp', 5, [], [], 'B', false, 10, 0);
        $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 60);
        $pdf->printTemplate($tid, 20, 100);
        $raw = $this->raw($pdf);

        $kids = [];
        $this->assertSame(1, preg_match('/\/FT \/Btn \/Kids \[([^\]]*)\]/', $raw, $kids));
        $refs = [];
        preg_match_all('/([0-9]+) 0 R/', $kids[1] ?? '', $refs);
        $this->assertCount(4, array_unique($refs[1] ?? []));
        $this->assertStringContainsString('/V /A', $raw);
        $this->assertObjectsResolved($raw);
    }

    public function testTemplateStartsAtTheOriginWithoutMargins(): void
    {
        $pdf = $this->templatePdf();
        $pdf->setXY(30, 40);
        $pdf->startTemplate(50, 20);

        $this->assertSame(0.0, $pdf->GetX());
        $this->assertSame(0.0, $pdf->GetY());
        $margins = $pdf->getMargins();
        $this->assertSame([0.0, 0.0, 0.0, 0.0], [
            $margins['left'] ?? null,
            $margins['right'] ?? null,
            $margins['top'] ?? null,
            $margins['bottom'] ?? null,
        ]);
        $this->assertSame(50.0, $pdf->getPageWidth());
        $this->assertSame(20.0, $pdf->getPageHeight());
        $this->assertEqualsWithDelta(210.0, $pdf->getPageWidth(1), 0.001);
    }

    public function testDefaultTemplateSizeIsThePageRegion(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate();

        $this->assertEqualsWithDelta(190.0, $pdf->getPageWidth(), 0.001);
        $this->assertEqualsWithDelta(267.0, $pdf->getPageHeight(), 0.001);
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid);

        $this->assertEqualsWithDelta(200.0, $pdf->getImageRBX(), 0.001);
        $this->assertEqualsWithDelta(277.0, $pdf->getImageRBY(), 0.001);
    }

    public function testEndTemplateRestoresTheCursorAndMargins(): void
    {
        $pdf = $this->templatePdf();
        $margins = $pdf->getMargins();
        $pdf->setXY(30, 40);
        $pdf->startTemplate(50, 20);
        $pdf->Cell(0, 5, 'X', 1, 1, '', false, self::LINK);
        $pdf->endTemplate();

        $this->assertSame(30.0, $pdf->GetX());
        $this->assertSame(40.0, $pdf->GetY());
        $this->assertSame($margins, $pdf->getMargins());
        $this->assertEqualsWithDelta([210.0, 297.0], [$pdf->getPageWidth(), $pdf->getPageHeight()], 0.001);
    }

    public function testEndTemplateRestoresTheFont(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(80, 20);
        $pdf->setFont('times', 'B', 20);
        $pdf->setTextColor(255, 0, 0);
        $pdf->Cell(0, 10, 'inside');
        $pdf->endTemplate();

        $this->assertSame('helvetica', $pdf->getFontFamily());
        $this->assertSame('', $pdf->getFontStyle());
        $this->assertSame(12.0, $pdf->getFontSizePt());
        $pdf->setXY(10, 50);
        $pdf->Cell(0, 10, 'after');
        $box = $this->wordBox($pdf, 'after');
        $this->assertLessThan(14.0, $box['ymax'] - $box['ymin']);
        $this->assertStringContainsString('Helvetica', $this->popplerTool('pdffonts', $pdf));
    }

    public function testStartTemplateInsideATemplateReturnsFalse(): void
    {
        $pdf = $this->templatePdf();
        $tid = $pdf->startTemplate(50, 20);

        $this->assertFalse($pdf->startTemplate(20, 10));
        $this->assertSame($tid, $pdf->endTemplate());
        $this->assertFalse($pdf->endTemplate());
    }

    public function testEndTemplateWithoutAnOpenTemplateReturnsFalse(): void
    {
        $pdf = $this->templatePdf();
        $margins = $pdf->getMargins();
        $pdf->setXY(30, 40);

        $this->assertFalse($pdf->endTemplate());
        $this->assertSame(30.0, $pdf->GetX());
        $this->assertSame(40.0, $pdf->GetY());
        $this->assertSame($margins, $pdf->getMargins());
    }

    public function testPrintTemplateClosesTheOpenTemplate(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(40, 20);
        $pdf->Rect(0, 0, 40, 20);
        $pdf->printTemplate($tid, 20, 30);
        $raw = $this->raw($pdf);

        $this->assertFalse($pdf->endTemplate());
        $this->assertEqualsWithDelta([60.0, 50.0], [$pdf->getImageRBX(), $pdf->getImageRBY()], 0.001);
        $this->assertStringContainsString('/' . $tid . ' Do', $this->pageStreams($raw)[0] ?? '');
        $this->assertStringNotContainsString('/' . $tid . ' Do', $this->getTemplateObject($raw, $tid)['stream']);
    }

    public function testPrintTemplateIgnoresAnUnknownTemplate(): void
    {
        $pdf = $this->templatePdf();
        $pdf->setXY(30, 40);
        $pdf->printTemplate('XT999', 20, 30);
        $raw = $this->raw($pdf);

        $this->assertEqualsWithDelta([30.0, 40.0], [$pdf->GetX(), $pdf->GetY()], 0.001);
        $this->assertStringNotContainsString('XT999', $raw);
    }

    public function testEndTemplateRestoresTheEngineCellSettings(): void
    {
        $pdf = $this->templatePdf();
        $pdf->setCellPaddings(1, 1, 1, 1);
        $pdf->setCellMargins(0, 0, 0, 0);
        $accessor = new \ReflectionMethod($pdf, 'engine');
        $engine = $accessor->invoke($pdf);
        $this->assertInstanceOf(\Com\Tecnick\Pdf\Tcpdf::class, $engine);
        $defcell = new \ReflectionProperty(\Com\Tecnick\Pdf\Base::class, 'defcell');
        $rtl = new \ReflectionProperty(\Com\Tecnick\Pdf\Base::class, 'rtl');
        $cell = $defcell->getValue($engine);

        $pdf->startTemplate(50, 20);
        $pdf->setCellPaddings(5, 5, 5, 5);
        $pdf->setCellMargins(3, 3, 3, 3);
        $pdf->setRTL(true);
        $pdf->endTemplate();

        $this->assertSame($cell, $defcell->getValue($engine));
        $this->assertFalse($rtl->getValue($engine));
        $this->assertFalse($pdf->getRTL());
    }

    public function testPrintTemplateIgnoresTheCellMargins(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(40, 20);
        $pdf->Cell(0, 5, 'X', 1, 1, '', false, self::LINK);
        $pdf->endTemplate();
        $pdf->setCellMargins(5, 5, 5, 5);
        $pdf->printTemplate($tid, 20, 30);
        $raw = $this->raw($pdf);

        $this->assertEqualsWithDelta([60.0, 50.0], [$pdf->getImageRBX(), $pdf->getImageRBY()], 0.001);
        $ctm = [];
        $this->assertSame(1, preg_match(
            '/1\.0+ 0\.0+ 0\.0+ 1\.0+ ([0-9.]+) ([0-9.]+) cm\n\/' . $tid . ' Do/',
            $this->pageStreams($raw)[0] ?? '',
            $ctm,
        ));
        $ptmm = 72.0 / 25.4;
        $this->assertEqualsWithDelta(
            [20.0 * $ptmm, (297.0 - 50.0) * $ptmm],
            [(float) ($ctm[1] ?? 0), (float) ($ctm[2] ?? 0)],
            0.01,
        );
        $link = $this->annotations($pdf, $raw)[0] ?? null;
        $this->assertNotNull($link);
        $this->assertEqualsWithDelta([20.0, 30.0], [$link['x'], $link['y']], 0.01);
    }

    public function testStartTemplateGroupAcceptsOnlyDeviceColorSpaces(): void
    {
        $pdf = $this->templatePdf();
        $gray = (string) $pdf->startTemplate(60, 30, ['CS' => 'DeviceGray']);
        $pdf->endTemplate();
        $other = (string) $pdf->startTemplate(60, 30, ['CS' => 'DeviceRGB >> /Foo (bar']);
        $pdf->endTemplate();
        $raw = $this->raw($pdf);

        $this->assertStringContainsString('/CS /DeviceGray /I', $this->getTemplateObject($raw, $gray)['dict']);
        $dict = $this->getTemplateObject($raw, $other)['dict'];
        $this->assertStringContainsString('/CS /DeviceRGB /I', $dict);
        $this->assertStringNotContainsString('/Foo', $dict);
    }

    public function testHtmlInATemplateHasTheTextShadow(): void
    {
        $pdf = $this->templatePdf();
        $plain = (string) $pdf->startTemplate(80, 20);
        $pdf->writeHTML('<b>Title</b>');
        $pdf->endTemplate();
        $pdf->setTextShadow([
            'enabled' => true,
            'depth_w' => 0.5,
            'depth_h' => 0.5,
            'color' => [128, 128, 128],
            'opacity' => 1,
            'blend_mode' => 'Normal',
        ]);
        $shadow = (string) $pdf->startTemplate(80, 20);
        $pdf->writeHTML('<b>Title</b>');
        $pdf->endTemplate();
        $raw = $this->raw($pdf);

        $this->assertSame(1, substr_count($this->getTemplateObject($raw, $plain)['stream'], '(Title) Tj'));
        $stream = $this->getTemplateObject($raw, $shadow)['stream'];
        $this->assertSame(2, substr_count($stream, '(Title) Tj'));
        $this->assertStringContainsString("1 0 0 1 1.417323 -1.417323 cm\n", $stream);
    }

    public function testHtmlTextShadowOnThePage(): void
    {
        $pdf = $this->templatePdf();
        $pdf->setTextShadow([
            'enabled' => true,
            'depth_w' => 0.5,
            'depth_h' => 0.5,
            'color' => [128, 128, 128],
            'opacity' => 1,
            'blend_mode' => 'Normal',
        ]);
        $pdf->writeHTML('<b>Title</b>');
        $layer = new \ReflectionMethod($pdf, 'getTextShadowLayer');
        $apply = new \ReflectionMethod($pdf, 'applyHtmlTextShadow');
        $apply->invoke($pdf, 0, 1000);

        $this->assertSame('', $layer->invoke($pdf, "0 0 m 10 10 l S\n"));
        $this->assertSame(2, substr_count($this->pageStreams($this->raw($pdf))[0] ?? '', '(Title) Tj'));
    }

    public function testStartTemplateGroupAddsATransparencyGroup(): void
    {
        $pdf = $this->templatePdf();
        $plain = (string) $pdf->startTemplate(60, 30);
        $pdf->endTemplate();
        $default = (string) $pdf->startTemplate(60, 30, true);
        $pdf->endTemplate();
        $custom = (string) $pdf->startTemplate(60, 30, ['CS' => 'DeviceCMYK', 'I' => true]);
        $pdf->endTemplate();
        $raw = $this->raw($pdf);

        $this->assertStringNotContainsString('/Group', $this->getTemplateObject($raw, $plain)['dict']);
        $this->assertStringContainsString(
            '/Group << /Type /Group /S /Transparency /CS /DeviceRGB /I false /K false >>',
            $this->getTemplateObject($raw, $default)['dict'],
        );
        $this->assertStringContainsString(
            '/Group << /Type /Group /S /Transparency /CS /DeviceCMYK /I true /K false >>',
            $this->getTemplateObject($raw, $custom)['dict'],
        );
    }

    public function testPrintTemplateAlignMovesTheCursor(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(40, 20);
        $pdf->endTemplate();
        $expected = [
            'T' => [60.0, 30.0],
            'M' => [60.0, 40.0],
            'B' => [60.0, 50.0],
            'N' => [10.0, 50.0],
            '' => [15.0, 25.0],
        ];
        foreach ($expected as $align => $cursor) {
            $pdf->setXY(15, 25);
            $pdf->printTemplate($tid, 20, 30, 0, 0, $align);
            $this->assertEqualsWithDelta($cursor, [$pdf->GetX(), $pdf->GetY()], 0.001, 'align ' . $align);
        }
    }

    public function testPrintTemplatePalignAndFitOnPage(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(40, 20);
        $pdf->endTemplate();
        $wide = (string) $pdf->startTemplate(300, 100);
        $pdf->endTemplate();

        foreach (['L' => 10.0, 'C' => 85.0, 'R' => 160.0] as $palign => $left) {
            $pdf->printTemplate($tid, 50, 30, 0, 0, '', $palign);
            $this->assertEqualsWithDelta($left + 40.0, $pdf->getImageRBX(), 0.001, 'palign ' . $palign);
        }

        $pdf->printTemplate($wide, 10, 60, 300, 100, '', '', true);
        $this->assertEqualsWithDelta(200.0, $pdf->getImageRBX(), 0.001);
        $this->assertEqualsWithDelta(60.0 + ((100.0 * 190.0) / 300.0), $pdf->getImageRBY(), 0.001);
    }

    public function testPrintTemplateWithExplicitYMovesToTheNextPage(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(40, 50);
        $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 260);

        $this->assertSame(2, $pdf->getNumPages());
        $this->assertSame(2, $pdf->getPage());
        $this->assertEqualsWithDelta(60.0, $pdf->getImageRBY(), 0.001);
    }

    public function testPrintTemplateKeepsTheAspectRatio(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(40, 20);
        $pdf->endTemplate();
        $wide = (string) $pdf->startTemplate(400, 100);
        $pdf->endTemplate();

        $pdf->printTemplate($tid, 20, 30, 80);
        $this->assertEqualsWithDelta([100.0, 70.0], [$pdf->getImageRBX(), $pdf->getImageRBY()], 0.001);
        $pdf->printTemplate($tid, 20, 100, 0, 10);
        $this->assertEqualsWithDelta([40.0, 110.0], [$pdf->getImageRBX(), $pdf->getImageRBY()], 0.001);
        $pdf->printTemplate($wide, 10, 150, 0, 0, '', '', true);
        $this->assertEqualsWithDelta([200.0, 197.5], [$pdf->getImageRBX(), $pdf->getImageRBY()], 0.001);
    }

    public function testPrintTemplateWithNoSizeKeepsTheTemplateSize(): void
    {
        $pdf = $this->templatePdf();
        $wide = (string) $pdf->startTemplate(400, 100);
        $pdf->endTemplate();

        $pdf->printTemplate($wide, 10, 150);

        $this->assertSame(1, $pdf->getNumPages());
        $this->assertEqualsWithDelta([410.0, 250.0], [$pdf->getImageRBX(), $pdf->getImageRBY()], 0.001);
        $this->assertMatchesRegularExpression(
            '/1\.000000 0\.000000 0\.000000 1\.000000 [0-9.]+ [0-9.]+ cm\n\/' . $wide . ' Do/',
            $this->pageStreams($this->raw($pdf))[0] ?? '',
        );
    }

    public function testPageSizedTemplateWithNoSizeCoversThePage(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate($pdf->getPageWidth(), $pdf->getPageHeight());
        $pdf->Rect(0, 0, $pdf->getPageWidth(), $pdf->getPageHeight(), 'F', [], [230, 230, 255]);
        $pdf->endTemplate();

        $pdf->printTemplate($tid, 0, 0);

        $this->assertSame(1, $pdf->getNumPages());
        $this->assertEqualsWithDelta([210.0, 297.0], [$pdf->getImageRBX(), $pdf->getImageRBY()], 0.001);
        $this->assertMatchesRegularExpression(
            '/1\.000000 0\.000000 0\.000000 1\.000000 0\.000000 -?0\.000000 cm\n\/' . $tid . ' Do/',
            $this->pageStreams($this->raw($pdf))[0] ?? '',
        );
    }

    public function testBarcodeTagInATemplateKeepsTheTemplateState(): void
    {
        $pdf = $this->templatePdf(new TcpdfHtmlTagTestPdf('P', 'mm', 'A4', true, 'UTF-8', false));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $margins = $pdf->getMargins();
        $pdf->setXY(30, 40);
        $tid = (string) $pdf->startTemplate(120, 40);
        $code = $pdf->serializeTCPDFtag('write1DBarcode', ['ABC123', 'C39', '', '', 60, 12, 0.4, [], 'N']);
        $pdf->writeHTML('<p>before</p><tcpdf data="' . $code . '" /><p>after</p>');

        $this->assertSame(120.0, $pdf->getPageWidth());
        $inside = $pdf->getMargins();
        $this->assertSame(0.0, $inside['left'] ?? null);
        $pdf->endTemplate();
        $this->assertSame([30.0, 40.0], [$pdf->GetX(), $pdf->GetY()]);
        $this->assertSame($margins, $pdf->getMargins());
        $this->assertEqualsWithDelta(210.0, $pdf->getPageWidth(), 0.001);
        $pdf->printTemplate($tid, 20, 60);
        $raw = $this->raw($pdf);

        $this->assertMatchesRegularExpression('/\/XT[0-9]+ Do/', $this->getTemplateObject($raw, $tid)['stream']);
        $this->assertObjectsResolved($raw);
    }

    public function testEmptyTemplateIsWritten(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate();
        $tid = (string) $pdf->endTemplate();
        $pdf->printTemplate($tid);
        $raw = $this->raw($pdf);

        $this->assertStringContainsString('/Subtype /Form', $this->getTemplateObject($raw, $tid)['dict']);
        $this->assertStringContainsString('/' . $tid . ' Do', $this->pageStreams($raw)[0] ?? '');
        $this->assertObjectsResolved($raw);
    }

    public function testEmptyTemplateInsideATemplateIsWritten(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(50, 50);
        $inner = (string) $pdf->endTemplate();
        $pdf->startTemplate(100, 100);
        $pdf->printTemplate($inner);
        $outer = (string) $pdf->endTemplate();
        $pdf->printTemplate($outer);
        $raw = $this->raw($pdf);

        $this->assertStringContainsString('/Subtype /Form', $this->getTemplateObject($raw, $inner)['dict']);
        $this->assertStringContainsString('/' . $inner . ' Do', $this->getTemplateObject($raw, $outer)['stream']);
        $this->assertObjectsResolved($raw);
    }

    public function testTemplateInsideATemplateIsPainted(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(100, 100);
        $pdf->Write(0, 'A simple test');
        $inner = (string) $pdf->endTemplate();
        $pdf->startTemplate(200, 200);
        $pdf->printTemplate($inner);
        $outer = (string) $pdf->endTemplate();
        $pdf->printTemplate($outer);
        $raw = $this->raw($pdf);

        $obj = $this->getTemplateObject($raw, $outer);
        $this->assertStringContainsString('/' . $inner . ' Do', $obj['stream']);
        $resdic = [];
        $this->assertSame(1, preg_match('/\/Resources ([0-9]+) 0 R/', $obj['dict'], $resdic));
        $resources = $this->getObject($raw, (int) ($resdic[1] ?? 0))['dict'];
        $this->assertStringContainsString('/' . $inner . ' ' . substr($inner, 2) . ' 0 R', $resources);
        $this->assertStringContainsString('A simple test', $this->extractText($pdf));
        $box = $this->wordBox($pdf, 'simple');
        $this->assertLessThan(60.0, $box['xmin']);
        $this->assertObjectsResolved($raw);
    }

    public function testTemplateInsideATemplateKeepsThePageSize(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(100, 100);
        $pdf->Write(0, 'A simple test');
        $inner = (string) $pdf->endTemplate();
        $pdf->startTemplate(200, 200);
        $pdf->printTemplate($inner);
        $outer = (string) $pdf->endTemplate();

        $this->assertEqualsWithDelta([210.0, 297.0], [$pdf->getPageWidth(), $pdf->getPageHeight()], 0.001);
        $pdf->printTemplate($outer);
        $this->assertEqualsWithDelta([210.0, 297.0], [$pdf->getPageWidth(), $pdf->getPageHeight()], 0.001);
        $pdf->setXY(10, 250);
        $pdf->Cell(0, 10, 'page cell', 0, 1);
        $this->assertSame(1, $pdf->getNumPages());
        $this->assertEqualsWithDelta(260.0, $pdf->GetY(), 0.001);
    }

    public function testTemplateInsideATemplateIsPrintedAtItsSize(): void
    {
        $pdf = $this->templatePdf();
        $posx = $pdf->GetX();
        $pdf->Write(0, 'A simple test');
        $pdf->startTemplate(100, 100);
        $pdf->SetTextColor(255, 0, 0);
        $pdf->Write(0, 'A simple test');
        $inner = (string) $pdf->endTemplate();
        $pdf->startTemplate(200, 200);
        $pdf->printTemplate($inner);
        $outer = (string) $pdf->endTemplate();
        $posy = $pdf->GetY();
        $pdf->printTemplate($outer, $posx);
        $raw = $this->raw($pdf);

        $this->assertEqualsWithDelta([$posx + 200.0, $posy + 200.0], [$pdf->getImageRBX(), $pdf->getImageRBY()], 0.001);
        $scale = '1\.000000 0\.000000 0\.000000 1\.000000 [0-9.]+ [0-9.]+ cm\n\/';
        $this->assertMatchesRegularExpression('/' . $scale . $outer . ' Do/', $this->pageStreams($raw)[0] ?? '');
        $this->assertMatchesRegularExpression(
            '/' . $scale . $inner . ' Do/',
            $this->getTemplateObject($raw, $outer)['stream'],
        );
    }

    public function testTemplateTextKeepsItsFontAfterAFontChange(): void
    {
        $pdf = $this->templatePdf();
        $pdf->startTemplate(100, 20);
        $pdf->Cell(60, 8, 'WWWW helvetica', 1);
        $tid = (string) $pdf->endTemplate();
        $pdf->setFont('courier', 'B', 30);
        $pdf->printTemplate($tid, 10, 50);

        $box = $this->wordBox($pdf, 'WWWW');
        // 4 x 0.944 em at 12 pt in helvetica; courier bold 30 would give 72 pt.
        $this->assertEqualsWithDelta(45.3, $box['xmax'] - $box['xmin'], 0.5);
    }

    public function testScaledButtonInATemplateKeepsItsAppearanceSize(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(60, 10);
        $pdf->Button('ring', 40, 8, 'Ring', 'print()', [], [], 0, 0);
        $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30, 120);
        $raw = $this->raw($pdf);

        $widgets = $this->annotations($pdf, $raw);
        $this->assertCount(1, $widgets);
        $this->assertRect($widgets[0] ?? null, [20.0, 30.0, 80.0, 16.0]);
        $ap = [];
        $this->assertSame(1, preg_match('/\/AP << \/N ([0-9]+) 0 R/', $widgets[0]['dict'] ?? '', $ap));
        $ptmm = 72.0 / 25.4;
        $this->assertStringContainsString(
            sprintf('/BBox [0 0 %F %F]', 40 * $ptmm, 8 * $ptmm),
            $this->getObject($raw, (int) ($ap[1] ?? 0))['dict'],
        );
    }

    public function testCheckBoxesSharingANameShowTheCheckedState(): void
    {
        $pdf = $this->templatePdf();
        $pdf->CheckBox('lamp', 5, false, [], [], 'amber', 20, 30);
        $pdf->CheckBox('lamp', 5, true, [], [], 'amber', 40, 30);
        $raw = $this->raw($pdf);

        $parent = [];
        $this->assertSame(1, preg_match('/<< \/FT \/Btn \/T \(lamp\) \/Kids \[[^\]]*\]([^\n]*)>>/', $raw, $parent));
        $parentDict = $parent[1] ?? '';
        $this->assertStringContainsString('/V /Yes', $parentDict);
        $this->assertStringContainsString('/Opt [', $parentDict);
        $widgets = $this->annotations($pdf, $raw);
        $this->assertCount(2, $widgets);
        foreach ($widgets as $widget) {
            $this->assertStringContainsString('/AS /Yes', $widget['dict']);
        }
    }

    public function testHtmlCheckBoxesSharingANameAreSeparateFields(): void
    {
        $pdf = $this->templatePdf();
        $pdf->writeHTML(
            '<form><input type="checkbox" name="topping" value="olive" /> olive'
            . ' <input type="checkbox" name="topping" value="basil" checked="checked" /> basil</form>',
        );
        $raw = $this->raw($pdf);

        $this->assertSame(1, substr_count($raw, '/T (topping)'));
        $this->assertSame(1, substr_count($raw, '/T (topping_2)'));
        $this->assertStringNotContainsString('/Kids [', implode('', array_column(
            $this->annotations($pdf, $raw),
            'dict',
        )));
        $this->assertSame(0, preg_match('/\/FT \/Btn \/T \(topping\) \/Kids/', $raw));
    }

    public function testButtonCrossingTheTemplateEdgesShowsItsVisiblePart(): void
    {
        $pdf = $this->templatePdf();
        $tid = (string) $pdf->startTemplate(60, 20);
        $pdf->Button('edge', 30, 10, 'Edge', 'print()', [], [], -10, 12);
        $pdf->endTemplate();
        $pdf->printTemplate($tid, 20, 30);
        $raw = $this->raw($pdf);

        $widgets = $this->annotations($pdf, $raw);
        $this->assertCount(1, $widgets);
        $this->assertRect($widgets[0] ?? null, [20.0, 42.0, 20.0, 8.0]);
        $ap = [];
        $this->assertSame(1, preg_match('/\/AP << \/N ([0-9]+) 0 R/', $widgets[0]['dict'] ?? '', $ap));
        $ptmm = 72.0 / 25.4;
        $this->assertStringContainsString(
            vsprintf('/BBox [%F %F %F %F]', [10 * $ptmm, 2 * $ptmm, 30 * $ptmm, 10 * $ptmm]),
            $this->getObject($raw, (int) ($ap[1] ?? 0))['dict'],
        );
    }

    public function testHtmlControlsGetUnusedFieldNames(): void
    {
        $pdf = $this->templatePdf();
        $pdf->writeHTML(
            '<form><input type="text" name="memo" value="first" /> <input type="text" name="memo" value="second" />'
            . ' <input type="text" name="memo_2" value="third" /> <input type="checkbox" name="tint" value="teal" />'
            . ' <input type="radio" name="tint" value="rose" /> <input type="radio" name="tint" value="sand" /></form>',
        );
        $raw = $this->raw($pdf);

        foreach (['memo', 'memo_2', 'memo_2_2', 'tint', 'tint_2'] as $name) {
            $this->assertSame(1, substr_count($raw, '/T (' . $name . ')'), $name);
        }
    }

    public function testRadioButtonsWithTheDefaultValueStayExclusive(): void
    {
        $pdf = $this->templatePdf();
        foreach ([20, 30, 40] as $posx) {
            $pdf->RadioButton('lane', 5, [], [], 'On', false, $posx, 30);
        }

        $raw = $this->raw($pdf);

        $this->assertSame(1, preg_match('/\/Ff 49152 \/T \(lane\)/', $raw));
    }

    public function testCheckBoxesSharingANameWithDifferentValuesAreDistinct(): void
    {
        $pdf = $this->templatePdf();
        $pdf->CheckBox('mood', 5, false, [], [], 'calm', 20, 30);
        $pdf->CheckBox('mood', 5, true, [], [], 'brisk', 40, 30);
        $raw = $this->raw($pdf);

        $parent = [];
        $this->assertSame(1, preg_match('/<< \/FT \/Btn \/T \(mood\) \/Kids \[[^\]]*\]([^\n]*)>>/', $raw, $parent));
        $this->assertStringContainsString('/V /1', $parent[1] ?? '');
        $widgets = $this->annotations($pdf, $raw);
        $this->assertCount(2, $widgets);
        $this->assertStringContainsString('/AS /Off', $widgets[0]['dict'] ?? '');
        $this->assertStringContainsString('/AS /1', $widgets[1]['dict'] ?? '');
    }
}
