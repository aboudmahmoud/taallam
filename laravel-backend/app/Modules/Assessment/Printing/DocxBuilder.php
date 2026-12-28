<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Printing;

use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * A plain Word document of paragraphs and tables (what Kotlin built with POI's XWPFDocument), written with ZipArchive:
 * right-to-left paragraphs carry `w:bidi` and runs `w:rtl`, tables `w:bidiVisual`.
 */
final class DocxBuilder
{
    private const string W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private string $body = '';

    public function __construct(private readonly bool $rtl) {}

    public function para(string $text, bool $bold = false, int $size = 12, bool $center = false, bool $pageBreak = false): void
    {
        $align = $center ? 'center' : ($this->rtl ? 'right' : 'left');
        $this->body .= '<w:p><w:pPr>'.($pageBreak ? '<w:pageBreakBefore/>' : '').($this->rtl ? '<w:bidi/>' : '').'<w:jc w:val="'.$align.'"/></w:pPr>'
            .'<w:r><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/>'.($bold ? '<w:b/><w:bCs/>' : '')
            .'<w:sz w:val="'.($size * 2).'"/><w:szCs w:val="'.($size * 2).'"/>'.($this->rtl ? '<w:rtl/>' : '').'</w:rPr>'
            .'<w:t xml:space="preserve">'.self::esc($text).'</w:t></w:r></w:p>';
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    public function table(array $headers, array $rows): void
    {
        $cell = fn (string $v): string => '<w:tc><w:tcPr><w:tcW w:w="0" w:type="auto"/></w:tcPr><w:p><w:pPr>'.($this->rtl ? '<w:bidi/>' : '').'</w:pPr>'
            .'<w:r><w:rPr>'.($this->rtl ? '<w:rtl/>' : '').'</w:rPr><w:t xml:space="preserve">'.self::esc($v).'</w:t></w:r></w:p></w:tc>';
        $border = '<w:tblBorders>'.implode('', array_map(static fn (string $s): string => "<w:{$s} w:val=\"single\" w:sz=\"4\" w:space=\"0\" w:color=\"000000\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])).'</w:tblBorders>';
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="0" w:type="auto"/>'.($this->rtl ? '<w:bidiVisual/>' : '').$border.'</w:tblPr>';
        foreach ([$headers, ...$rows] as $row) {
            $xml .= '<w:tr>'.implode('', array_map($cell, $row)).'</w:tr>';
        }
        $this->body .= $xml.'</w:tbl>';
    }

    public function bytes(): string
    {
        $ct = 'http://schemas.openxmlformats.org/package/2006/content-types';
        $rel = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="'.$ct.'">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="'.$rel.'">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="'.self::W.'"><w:body>'.$this->body
                .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="567" w:footer="567" w:gutter="0"/>'
                .($this->rtl ? '<w:bidi/>' : '').'</w:sectPr></w:body></w:document>',
        ];
        $path = tempnam(sys_get_temp_dir(), 'docx');
        if ($path === false) {
            throw new RuntimeException('No temporary file');
        }
        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            foreach ($files as $name => $xml) {
                $zip->addFromString($name, $xml);
            }
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            File::delete($path);
        }
    }

    private static function esc(string $s): string
    {
        // XML 1.0 has no place for control characters other than tab and newlines.
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
