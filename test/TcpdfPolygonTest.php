<?php

declare(strict_types=1);

/**
 * Polygon tests (point lists to path operators).
 *
 * @package com.tecnick.tcpdf
 */

require_once __DIR__ . '/TcpdfTestCase.php';

class TcpdfPolygonTest extends TcpdfTestCase
{
    /**
     * Return the inflated streams of a document with one polygon drawn on its page.
     *
     * @param array<int, float|int> $points
     */
    private function drawPolygon(array $points, bool $closed): string
    {
        $pdf = $this->newPdf();
        $pdf->AddPage();
        $pdf->Polygon($points, 'D', [], [], $closed);

        $streams = [];
        \preg_match_all('/\/FlateDecode[^>]*>>\s*stream\r?\n(.*?)endstream/s', (string) $pdf->getPDFData(), $streams);
        $out = '';
        foreach ($streams[1] ?? [] as $stream) {
            // zlib header, then raw deflate data
            $out .= (string) \gzinflate(\substr($stream, 2)) . "\n";
        }

        return $out;
    }

    public function testOpenPolygonEndingAtItsStartIsNotClosed(): void
    {
        $raw = $this->drawPolygon([20, 30, 90, 30, 55, 90, 20, 30], false);

        $this->assertMatchesRegularExpression('/ m\n(?:[-0-9.]+ [-0-9.]+ l\n){3}S\n/', $raw);
        $this->assertDoesNotMatchRegularExpression('/ l\ns\n/', $raw);
    }

    public function testClosedPolygonIsClosed(): void
    {
        $raw = $this->drawPolygon([20, 30, 90, 30, 55, 90], true);

        $this->assertMatchesRegularExpression('/ m\n(?:[-0-9.]+ [-0-9.]+ l\n){3}s\n/', $raw);
    }

    public function testTwoPointPolygonIsDrawn(): void
    {
        $raw = $this->drawPolygon([25, 40, 120, 70], true);

        $this->assertMatchesRegularExpression('/ m\n(?:[-0-9.]+ [-0-9.]+ l\n){2}s\n/', $raw);
    }

    public function testTwoPointOpenPolygonIsDrawn(): void
    {
        $raw = $this->drawPolygon([25, 40, 120, 70], false);

        $this->assertMatchesRegularExpression('/ m\n[-0-9.]+ [-0-9.]+ l\nS\n/', $raw);
    }
}
