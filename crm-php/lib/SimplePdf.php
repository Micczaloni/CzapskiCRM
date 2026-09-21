<?php
declare(strict_types=1);

namespace Crm;

/**
 * Minimalny generator PDF 1.4 z osadzonym TTF (Identity-H) — polskie znaki bez transliteracji.
 * Font: assets/fonts/DejaVuSans(.ttf|-Bold.ttf), z fallbackiem do systemowych ścieżek.
 */
final class SimplePdf
{
    /** @var list<string> */
    private array $pages = [];

    private float $w = 595.28; // A4
    private float $h = 841.89;
    private float $y = 0;
    private float $margin = 50;
    private string $buf = '';

    /** @var array{regular:array<string,mixed>,bold:array<string,mixed>}|null */
    private static ?array $fonts = null;

    public function __construct()
    {
        self::ensureFonts();
        $this->addPage();
    }

    public function addPage(): void
    {
        if ($this->buf !== '') {
            $this->pages[] = $this->buf;
            $this->buf = '';
        }
        $this->y = $this->h - $this->margin;
    }

    public function title(string $text, float $size = 18): void
    {
        $this->textLine($text, $size, true);
        $this->y -= 6;
    }

    public function muted(string $text, float $size = 10): void
    {
        $this->textLine($text, $size, false, 0.45);
        $this->y -= 2;
    }

    public function paragraph(string $text, float $size = 11): void
    {
        $this->textLine($text, $size, false);
        $this->y -= 6;
    }

    public function spacer(float $dy = 12): void
    {
        $this->y -= $dy;
    }

    public function keyValue(string $label, string $value, float $size = 11): void
    {
        if ($this->y < $this->margin + 40) {
            $this->addPage();
        }
        $x = $this->margin;
        $this->buf .= sprintf(
            "BT /F1 %.2F Tf 0.4 g %.2F %.2F Td <%s> Tj ET\n",
            $size,
            $x,
            $this->y,
            self::toCidHex($label, false)
        );
        $vw = $this->estimateWidth($value, $size);
        $vx = max($x + 160, $this->w - $this->margin - $vw);
        $this->buf .= sprintf(
            "BT /F2 %.2F Tf 0 g %.2F %.2F Td <%s> Tj ET\n",
            $size,
            $vx,
            $this->y,
            self::toCidHex($value, true)
        );
        $this->y -= 8;
        $this->buf .= sprintf(
            "0.9 g %.2F %.2F m %.2F %.2F l S 0 g\n",
            $this->margin,
            $this->y,
            $this->w - $this->margin,
            $this->y
        );
        $this->y -= ($size + 4);
    }

    public function output(): string
    {
        if ($this->buf !== '') {
            $this->pages[] = $this->buf;
            $this->buf = '';
        }
        if (!$this->pages) {
            $this->pages[] = '';
        }

        self::ensureFonts();
        $regular = self::$fonts['regular'];
        $bold = self::$fonts['bold'];

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';

        $pageCount = count($this->pages);
        // Layout: pages, contents, then font objects (Type0 + CIDFont + descriptor + stream + ToUnicode) × 2
        $baseFontId = 3 + $pageCount * 2;
        $font1Type0 = $baseFontId;
        $font1Cid = $baseFontId + 1;
        $font1Desc = $baseFontId + 2;
        $font1File = $baseFontId + 3;
        $font1ToUni = $baseFontId + 4;
        $font2Type0 = $baseFontId + 5;
        $font2Cid = $baseFontId + 6;
        $font2Desc = $baseFontId + 7;
        $font2File = $baseFontId + 8;
        $font2ToUni = $baseFontId + 9;

        $kids = [];
        for ($i = 0; $i < $pageCount; $i++) {
            $pageId = 3 + $i;
            $contentId = 3 + $pageCount + $i;
            $kids[] = $pageId . ' 0 R';
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Contents %d 0 R /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >> >> >>',
                $this->w,
                $this->h,
                $contentId,
                $font1Type0,
                $font2Type0
            );
            $stream = $this->pages[$i];
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }

        $objects[2] = sprintf(
            '<< /Type /Pages /Kids [%s] /Count %d >>',
            implode(' ', $kids),
            $pageCount
        );

        $this->emitFontObjects($objects, $font1Type0, $font1Cid, $font1Desc, $font1File, $font1ToUni, $regular, 'DejaVuSans');
        $this->emitFontObjects($objects, $font2Type0, $font2Cid, $font2Desc, $font2File, $font2ToUni, $bold, 'DejaVuSans-Bold');

        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $maxId = (int) max(array_keys($objects));
        $pdf .= "xref\n0 " . ($maxId + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $maxId; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    /**
     * @param array<int,string> $objects
     * @param array<string,mixed> $font
     */
    private function emitFontObjects(
        array &$objects,
        int $type0Id,
        int $cidId,
        int $descId,
        int $fileId,
        int $toUniId,
        array $font,
        string $baseName
    ): void {
        /** @var string $data */
        $data = $font['data'];
        /** @var array{0:int,1:int,2:int,3:int} $bbox */
        $bbox = $font['bbox'];
        $ascent = (int) $font['ascent'];
        $descent = (int) $font['descent'];
        $flags = 32; // non-symbolic

        $objects[$type0Id] = sprintf(
            '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
            $baseName,
            $cidId,
            $toUniId
        );
        $objects[$cidId] = sprintf(
            '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor %d 0 R /DW 1000 /CIDToGIDMap /Identity >>',
            $baseName,
            $descId
        );
        $objects[$descId] = sprintf(
            '<< /Type /FontDescriptor /FontName /%s /Flags %d /FontBBox [%d %d %d %d] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 %d 0 R >>',
            $baseName,
            $flags,
            $bbox[0],
            $bbox[1],
            $bbox[2],
            $bbox[3],
            $ascent,
            $descent,
            $ascent,
            $fileId
        );
        $objects[$fileId] = '<< /Length ' . strlen($data) . ' /Length1 ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
        $cmap = self::identityToUnicodeCmap();
        $objects[$toUniId] = '<< /Length ' . strlen($cmap) . " >>\nstream\n" . $cmap . "\nendstream";
    }

    private function textLine(string $text, float $size, bool $bold = false, float $gray = 0): void
    {
        if ($this->y < $this->margin + 24) {
            $this->addPage();
        }
        $font = $bold ? '/F2' : '/F1';
        $this->buf .= sprintf(
            "BT %s %.2F Tf %.3F g %.2F %.2F Td <%s> Tj ET\n",
            $font,
            $size,
            $gray,
            $this->margin,
            $this->y,
            self::toCidHex($text, $bold)
        );
        $this->y -= ($size + 8);
    }

    private function estimateWidth(string $text, float $size): float
    {
        return max(1, mb_strlen($text, 'UTF-8')) * $size * 0.5;
    }

    /** UTF-8 → hex CID string (glyph IDs, 2 bytes each) for Identity-H. */
    private static function toCidHex(string $utf8, bool $bold): string
    {
        self::ensureFonts();
        $cmap = $bold ? self::$fonts['bold']['cmap'] : self::$fonts['regular']['cmap'];
        $hex = '';
        $len = mb_strlen($utf8, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($utf8, $i, 1, 'UTF-8');
            $cp = self::utf8Ord($ch);
            if ($cp === 0x0A || $cp === 0x0D) {
                continue;
            }
            $gid = $cmap[$cp] ?? ($cmap[0x3F] ?? 0); // '?' fallback
            $hex .= sprintf('%04X', $gid & 0xFFFF);
        }
        return $hex;
    }

    private static function utf8Ord(string $ch): int
    {
        $u = unpack('N', mb_convert_encoding($ch, 'UCS-4BE', 'UTF-8'));
        return is_array($u) ? (int) $u[1] : 0x3F;
    }

    private static function identityToUnicodeCmap(): string
    {
        // Minimal ToUnicode: Identity mapping for BMP via bfchar ranges is heavy;
        // use Identity-H compatible CMap that maps CID→same Unicode for BMP.
        return "/CIDInit /ProcSet findresource begin\n"
            . "12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n"
            . "/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            . "1 beginbfrange\n<0000> <FFFF> <0000>\nendbfrange\n"
            . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
    }

    private static function ensureFonts(): void
    {
        if (self::$fonts !== null) {
            return;
        }
        $regularPath = self::resolveFontPath(false);
        $boldPath = self::resolveFontPath(true);
        self::$fonts = [
            'regular' => self::loadTrueType($regularPath),
            'bold' => self::loadTrueType($boldPath),
        ];
    }

    private static function resolveFontPath(bool $bold): string
    {
        $name = $bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf';
        $candidates = [
            CRM_ROOT . '/assets/fonts/' . $name,
            dirname(__DIR__) . '/assets/fonts/' . $name,
        ];
        if ($bold) {
            $candidates[] = 'C:/Windows/Fonts/arialbd.ttf';
            $candidates[] = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
        } else {
            $candidates[] = 'C:/Windows/Fonts/arial.ttf';
            $candidates[] = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
        }
        foreach ($candidates as $path) {
            if (is_file($path) && filesize($path) > 1000) {
                return $path;
            }
        }
        throw new \RuntimeException('Brak fontu TTF do PDF (DejaVuSans). Umieść plik w crm-php/assets/fonts/.');
    }

    /** @return array{data:string,cmap:array<int,int>,bbox:array{0:int,1:int,2:int,3:int},ascent:int,descent:int} */
    private static function loadTrueType(string $path): array
    {
        $data = file_get_contents($path);
        if ($data === false || strlen($data) < 100) {
            throw new \RuntimeException('Nie można odczytać fontu: ' . $path);
        }
        $tables = self::parseTableDirectory($data);
        $cmap = self::parseCmap($data, $tables['cmap'] ?? null);
        $head = self::parseHead($data, $tables['head'] ?? null);
        $hhea = self::parseHhea($data, $tables['hhea'] ?? null);
        $units = max(1, (int) ($head['unitsPerEm'] ?? 1000));
        $scale = 1000 / $units;
        $bbox = [
            (int) round(($head['xMin'] ?? 0) * $scale),
            (int) round(($head['yMin'] ?? 0) * $scale),
            (int) round(($head['xMax'] ?? 1000) * $scale),
            (int) round(($head['yMax'] ?? 1000) * $scale),
        ];
        $ascent = (int) round(($hhea['ascent'] ?? ($head['yMax'] ?? 800)) * $scale);
        $descent = (int) round(($hhea['descent'] ?? ($head['yMin'] ?? -200)) * $scale);
        return [
            'data' => $data,
            'cmap' => $cmap,
            'bbox' => $bbox,
            'ascent' => $ascent,
            'descent' => $descent,
        ];
    }

    /** @return array<string,array{offset:int,length:int}> */
    private static function parseTableDirectory(string $data): array
    {
        $numTables = self::u16($data, 4);
        $tables = [];
        for ($i = 0; $i < $numTables; $i++) {
            $o = 12 + $i * 16;
            $tag = substr($data, $o, 4);
            $tables[$tag] = [
                'offset' => self::u32($data, $o + 8),
                'length' => self::u32($data, $o + 12),
            ];
        }
        return $tables;
    }

    /**
     * @param array{offset:int,length:int}|null $entry
     * @return array<int,int>
     */
    private static function parseCmap(string $data, ?array $entry): array
    {
        if ($entry === null) {
            return [0x3F => 0];
        }
        $base = $entry['offset'];
        $numTables = self::u16($data, $base + 2);
        $format4Offset = null;
        for ($i = 0; $i < $numTables; $i++) {
            $rec = $base + 4 + $i * 8;
            $platform = self::u16($data, $rec);
            $encoding = self::u16($data, $rec + 2);
            $offset = self::u32($data, $rec + 4);
            if (($platform === 3 && ($encoding === 1 || $encoding === 10)) || ($platform === 0)) {
                $candidate = $base + $offset;
                $format = self::u16($data, $candidate);
                if ($format === 4) {
                    $format4Offset = $candidate;
                    if ($platform === 3 && $encoding === 1) {
                        break;
                    }
                }
            }
        }
        if ($format4Offset === null) {
            return [0x3F => 0];
        }
        return self::parseCmapFormat4($data, $format4Offset);
    }

    /** @return array<int,int> */
    private static function parseCmapFormat4(string $data, int $offset): array
    {
        $segCount = intdiv(self::u16($data, $offset + 6), 2);
        $endCountO = $offset + 14;
        $startCountO = $endCountO + 2 + $segCount * 2;
        $idDeltaO = $startCountO + $segCount * 2;
        $idRangeOffsetO = $idDeltaO + $segCount * 2;
        $map = [];
        for ($i = 0; $i < $segCount; $i++) {
            $end = self::u16($data, $endCountO + $i * 2);
            $start = self::u16($data, $startCountO + $i * 2);
            $delta = self::i16($data, $idDeltaO + $i * 2);
            $rangeOffset = self::u16($data, $idRangeOffsetO + $i * 2);
            for ($cp = $start; $cp <= $end; $cp++) {
                if ($rangeOffset === 0) {
                    $gid = ($cp + $delta) & 0xFFFF;
                } else {
                    $glyphOffset = $idRangeOffsetO + $i * 2 + $rangeOffset + ($cp - $start) * 2;
                    $gid = self::u16($data, $glyphOffset);
                    if ($gid !== 0) {
                        $gid = ($gid + $delta) & 0xFFFF;
                    }
                }
                if ($gid !== 0) {
                    $map[$cp] = $gid;
                }
            }
        }
        if (!isset($map[0x3F])) {
            $map[0x3F] = $map[0x0020] ?? 0;
        }
        return $map;
    }

    /**
     * @param array{offset:int,length:int}|null $entry
     * @return array{unitsPerEm:int,xMin:int,yMin:int,xMax:int,yMax:int}
     */
    private static function parseHead(string $data, ?array $entry): array
    {
        if ($entry === null) {
            return ['unitsPerEm' => 1000, 'xMin' => 0, 'yMin' => -200, 'xMax' => 1000, 'yMax' => 800];
        }
        $o = $entry['offset'];
        return [
            'unitsPerEm' => self::u16($data, $o + 18),
            'xMin' => self::i16($data, $o + 36),
            'yMin' => self::i16($data, $o + 38),
            'xMax' => self::i16($data, $o + 40),
            'yMax' => self::i16($data, $o + 42),
        ];
    }

    /**
     * @param array{offset:int,length:int}|null $entry
     * @return array{ascent:int,descent:int}
     */
    private static function parseHhea(string $data, ?array $entry): array
    {
        if ($entry === null) {
            return ['ascent' => 800, 'descent' => -200];
        }
        $o = $entry['offset'];
        return [
            'ascent' => self::i16($data, $o + 4),
            'descent' => self::i16($data, $o + 6),
        ];
    }

    private static function u16(string $data, int $offset): int
    {
        $u = unpack('n', substr($data, $offset, 2));
        return is_array($u) ? (int) $u[1] : 0;
    }

    private static function i16(string $data, int $offset): int
    {
        $v = self::u16($data, $offset);
        return $v > 0x7FFF ? $v - 0x10000 : $v;
    }

    private static function u32(string $data, int $offset): int
    {
        $u = unpack('N', substr($data, $offset, 4));
        return is_array($u) ? (int) $u[1] : 0;
    }
}
