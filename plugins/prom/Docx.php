<?php

declare(strict_types=1);

namespace app\plugins\prom;

/** A minimal writer for Word documents: headings, paragraphs and tables are all a protocol needs. */
class Docx
{
    private string $body = '';

    private static function esc(string $text): string
    {
        return htmlspecialchars((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function run(string $text, bool $bold = false): string
    {
        $lines = array_map(fn (string $line): string => '<w:t xml:space="preserve">' . self::esc($line) . '</w:t>', explode("\n", $text));
        return '<w:r>' . ($bold ? '<w:rPr><w:b/></w:rPr>' : '') . implode('<w:br/>', $lines) . '</w:r>';
    }

    public function title(string $text): self
    {
        $this->body .= '<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr>' . self::run($text) . '</w:p>';
        return $this;
    }

    public function heading(string $text): self
    {
        $this->body .= '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr>' . self::run($text) . '</w:p>';
        return $this;
    }

    public function text(string $text): self
    {
        $this->body .= '<w:p>' . self::run($text) . '</w:p>';
        return $this;
    }

    public function field(string $label, string $value): self
    {
        $this->body .= '<w:p>' . self::run($label . ': ', true) . self::run($value) . '</w:p>';
        return $this;
    }

    /** @param string[] $header @param array<array<string|int>> $rows @param int[] $widths in per cent */
    public function table(array $header, array $rows, array $widths): self
    {
        $total = 9070;
        $cell = fn (string $text, int $i, bool $bold): string => '<w:tc><w:tcPr><w:tcW w:w="' . intdiv($total * $widths[$i], 100) . '" w:type="dxa"/>'
            . ($bold ? '<w:shd w:val="clear" w:color="auto" w:fill="EDEDED"/>' : '') . '</w:tcPr><w:p><w:pPr><w:spacing w:before="40" w:after="40"/></w:pPr>' . self::run($text, $bold) . '</w:p></w:tc>';
        $row = fn (array $cells, bool $bold): string => '<w:tr><w:trPr><w:cantSplit/>' . ($bold ? '<w:tblHeader/>' : '') . '</w:trPr>'
            . implode('', array_map(fn ($text, int $i): string => $cell((string)$text, $i, $bold), array_values($cells), array_keys(array_values($cells)))) . '</w:tr>';

        $borders = '';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $side) {
            $borders .= '<w:' . $side . ' w:val="single" w:sz="4" w:space="0" w:color="808080"/>';
        }
        $this->body .= '<w:tbl><w:tblPr><w:tblW w:w="' . $total . '" w:type="dxa"/><w:tblBorders>' . $borders . '</w:tblBorders><w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>'
            . implode('', array_map(fn (int $width): string => '<w:gridCol w:w="' . intdiv($total * $width, 100) . '"/>', $widths)) . '</w:tblGrid>'
            . $row($header, true) . implode('', array_map(fn (array $cells): string => $row($cells, false), $rows)) . '</w:tbl><w:p/>';
        return $this;
    }

    public function build(): string
    {
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $style = fn (string $id, string $name, string $ppr, string $rpr): string => '<w:style w:type="paragraph"' . ($id === 'Normal' ? ' w:default="1"' : '') . ' w:styleId="' . $id . '"><w:name w:val="' . $name . '"/>'
            . ($id === 'Normal' ? '' : '<w:basedOn w:val="Normal"/>') . '<w:qFormat/><w:pPr>' . $ppr . '</w:pPr><w:rPr>' . $rpr . '</w:rPr></w:style>';
        $files = [
            '[Content_Types].xml' => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>',
            '_rels/.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/_rels/document.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'word/styles.xml' => $head . '<w:styles ' . $ns . '><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/><w:sz w:val="22"/><w:lang w:val="pl-PL"/></w:rPr></w:rPrDefault></w:docDefaults>'
                . $style('Normal', 'Normal', '<w:spacing w:after="120"/>', '')
                . $style('Title', 'Title', '<w:spacing w:after="240"/>', '<w:b/><w:sz w:val="32"/>')
                . $style('Heading1', 'heading 1', '<w:keepNext/><w:spacing w:before="280" w:after="120"/><w:outlineLvl w:val="0"/>', '<w:b/><w:sz w:val="26"/>') . '</w:styles>',
            'word/document.xml' => $head . '<w:document ' . $ns . '><w:body>' . $this->body . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1418" w:right="1418" w:bottom="1418" w:left="1418" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr></w:body></w:document>',
        ];

        return self::zip($files);
    }

    /** @param array<string, string> $files name => content */
    public static function zip(array $files): string
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'prom');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = (string)file_get_contents($path);
        unlink($path);
        return $content;
    }
}
