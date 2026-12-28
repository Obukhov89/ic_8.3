<?php

use PhpOffice\PhpWord\SimpleType\TblWidth;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Element\Field;
use NcJoes\OfficeConverter\OfficeConverter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Writer\Pdf\Tcpdf;
use PhpOffice\PhpSpreadsheet\Writer\Html;
use Mpdf\Mpdf as MpdfLib;
use \Bitrix\Main\Loader;




class DocumentGenerator extends Model
{
    // ширина документа в твипах
    protected const WIDTH_DOC_TWIP = 9780;
    // ширина документа альбомная версия в твипах
    protected const WIDTH_DOC_ALBUM_TWIP = 14428;
    // высота строки в твипах
    protected const ROW_HEIGHT = 557;

    public function __construct()
    {
        parent::__construct();

        Loader::includeModule('documentgenerator');
    }


    /**
     * Возвращает ставку НДС по данным заявки.
     * Старое значение is_nds=1 трактуется как 7% для совместимости.
     * Пустое значение новой заявки по умолчанию означает 7%.
     * Допустимые значения нового формата: 0, 5, 7.
     *
     * @param array $dealInformation
     * @return int
     */
    protected function getNdsPercent(array $dealInformation)
    {
        $rawRate = $dealInformation['is_nds'] ?? null;

        if ($rawRate === null || $rawRate === '') {
            return 7;
        }

        if (is_bool($rawRate)) {
            return $rawRate ? 7 : 0;
        }

        $rawRate = strtolower(trim((string)$rawRate));
        if (in_array($rawRate, ['on', 'true', 'yes'], true)) {
            return 7;
        }

        $rate = (int)$rawRate;
        if ($rate === 1) {
            return 7;
        }

        return in_array($rate, [5, 7], true) ? $rate : 0;
    }

    /**
     * Convert numeric values from DB / legacy PHP 7.4 model formats to a float.
     * Supports Russian decimal comma, thousands spaces and a trailing currency label.
     * Empty values are treated as zero; non-numeric text is not silently stripped.
     *
     * @param mixed $value
     * @return float
     */
    protected function normalizeDocumentNumber($value)
    {
        if (is_int($value) || is_float($value)) {
            return (float)$value;
        }

        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }

        if ($value === null) {
            return 0.0;
        }

        if (!is_string($value) && !is_numeric($value)) {
            return 0.0;
        }

        $number = trim((string)$value);
        if ($number === '' || $number === '--' || $number === '-') {
            return 0.0;
        }

        // Remove only known formatting marks; do not strip arbitrary letters.
        $number = preg_replace('/\s*(руб\.?|₽)\s*$/ui', '', $number);
        $number = str_replace(["\xC2\xA0", "\xE2\x80\xAF", ' ', "\t", "\n", "\r"], '', $number);

        $commaPosition = strrpos($number, ',');
        $dotPosition = strrpos($number, '.');

        if ($commaPosition !== false && $dotPosition !== false) {
            // The last separator is considered the decimal separator.
            if ($commaPosition > $dotPosition) {
                $number = str_replace('.', '', $number);
                $number = str_replace(',', '.', $number);
            } else {
                $number = str_replace(',', '', $number);
            }
        } elseif ($commaPosition !== false) {
            $number = str_replace(',', '.', $number);
        }

        if (is_numeric($number)) {
            return (float)$number;
        }

        error_log('[DocumentGenerator] Non-numeric value in document amount: ' . substr($number, 0, 100));
        return 0.0;
    }

    /**
     * Normalize legacy and current Gost model rows once, before document calculations.
     * Older copies of Gost.php return localized `price` / `sum` strings, while newer
     * copies expose separate `price_numeric` / `sum_numeric` fields.
     *
     * @param mixed $rows
     * @return array
     */
    protected function normalizeGostNumericRows($rows)
    {
        if (!is_array($rows)) {
            return [];
        }

        foreach ($rows as &$row) {
            if (!is_array($row)) {
                continue;
            }

            $priceSource = $row['price_numeric'] ?? null;
            if ($priceSource === null || $priceSource === '') {
                $priceSource = $row['price'] ?? 0;
            }
            $row['price_numeric'] = $this->normalizeDocumentNumber($priceSource);

            $amount = $this->normalizeDocumentNumber($row['amount'] ?? 0);
            $sumSource = $row['sum_numeric'] ?? null;
            if ($sumSource === null || $sumSource === '') {
                $sumSource = $row['sum'] ?? ($row['price_numeric'] * $amount);
            }
            $row['sum_numeric'] = $this->normalizeDocumentNumber($sumSource);
        }
        unset($row);

        return $rows;
    }

    /**
     * @param int $sizeInCm
     * @return float
     */
    protected static function centimeterSizeToTwips($sizeInCm = 1)
    {
        return ($sizeInCm * 565.217);
    }


    /**
     * @param int $percent
     * @param bool $isAlbum
     * @return float|int
     */
    protected static function percentToTwips($percent = 100, $isAlbum = false)
    {
        if ($percent <= 0) {
            return 0;
        }

        $width = $isAlbum ? self::WIDTH_DOC_ALBUM_TWIP : self::WIDTH_DOC_TWIP;

        if ($percent >= 100) {
            return $width;
        }

        return $width * ($percent / 100);
    }

    /**
     * Определяет фактическую ширину текстовой области из Word-шаблона.
     * Разные шаблоны счета и счета-оферты могут иметь разные поля страницы.
     *
     * @param string $templateDoc Путь к DOCX-шаблону.
     * @return int Ширина в twips.
     */
    protected function getTemplateContentWidthTwips($templateDoc)
    {
        $fallbackWidth = self::WIDTH_DOC_TWIP;

        if (!is_string($templateDoc) || !is_file($templateDoc) || !class_exists('\ZipArchive')) {
            return $fallbackWidth;
        }

        $zip = new \ZipArchive();
        if ($zip->open($templateDoc) !== true) {
            return $fallbackWidth;
        }

        $documentXml = $zip->getFromName('word/document.xml');
        $zip->close();

        if (!is_string($documentXml) || $documentXml === '') {
            return $fallbackWidth;
        }

        // Берём секцию, которая следует за плейсхолдером price_t, если она есть.
        preg_match_all('/<w:sectPr\b[^>]*(?:\/>|>.*?<\/w:sectPr>)/s', $documentXml, $sectionMatches, PREG_OFFSET_CAPTURE);
        $sectionXml = '';
        $placeholderPosition = strpos($documentXml, '${price_t}');

        if (!empty($sectionMatches[0])) {
            foreach ($sectionMatches[0] as $sectionMatch) {
                $sectionXml = $sectionMatch[0];
                if ($placeholderPosition !== false && $sectionMatch[1] > $placeholderPosition) {
                    break;
                }
            }
        }

        if ($sectionXml === '') {
            return $fallbackWidth;
        }

        $pageWidth = 0;
        $leftMargin = null;
        $rightMargin = null;

        if (preg_match('/<w:pgSz\b([^>]*)\/?\s*>/s', $sectionXml, $sizeMatch)
            && preg_match('/\bw:w="(\d+)"/', $sizeMatch[1], $pageWidthMatch)) {
            $pageWidth = (int)$pageWidthMatch[1];
        }

        if (preg_match('/<w:pgMar\b([^>]*)\/?\s*>/s', $sectionXml, $marginMatch)) {
            if (preg_match('/\bw:left="(\d+)"/', $marginMatch[1], $leftMatch)) {
                $leftMargin = (int)$leftMatch[1];
            }
            if (preg_match('/\bw:right="(\d+)"/', $marginMatch[1], $rightMatch)) {
                $rightMargin = (int)$rightMatch[1];
            }
        }

        if ($pageWidth <= 0 || $leftMargin === null || $rightMargin === null) {
            return $fallbackWidth;
        }

        // Небольшой запас защищает от округления ширины в Word/LibreOffice.
        $contentWidth = $pageWidth - $leftMargin - $rightMargin - 40;

        return $contentWidth > 5000 ? $contentWidth : $fallbackWidth;
    }

    /**
     * Карта Unicode-символов, которые визуально являются верхними или нижними
     * индексами. Символы заменяются обычными буквами/цифрами и оформляются
     * средствами Word (w:vertAlign), что надёжнее для PDF-конвертеров.
     *
     * @return array
     */
    protected function getUnicodeIndexCharacterMap()
    {
        return [
            'subscript' => [
                '₀' => '0', '₁' => '1', '₂' => '2', '₃' => '3', '₄' => '4',
                '₅' => '5', '₆' => '6', '₇' => '7', '₈' => '8', '₉' => '9',
                '₊' => '+', '₋' => '−', '₌' => '=', '₍' => '(', '₎' => ')',
                'ₐ' => 'a', 'ₑ' => 'e', 'ₔ' => 'ə', 'ₕ' => 'h', 'ₖ' => 'k',
                'ₗ' => 'l', 'ₘ' => 'm', 'ₙ' => 'n', 'ₒ' => 'o', 'ₚ' => 'p',
                'ₛ' => 's', 'ₜ' => 't', 'ₓ' => 'x',
                'ᵢ' => 'i', 'ᵣ' => 'r', 'ᵤ' => 'u', 'ᵥ' => 'v',
                'ᵦ' => 'β', 'ᵧ' => 'γ', 'ᵨ' => 'ρ', 'ᵩ' => 'φ', 'ᵪ' => 'χ',
            ],
            'superscript' => [
                '⁰' => '0', '¹' => '1', '²' => '2', '³' => '3', '⁴' => '4',
                '⁵' => '5', '⁶' => '6', '⁷' => '7', '⁸' => '8', '⁹' => '9',
                '⁺' => '+', '⁻' => '−', '⁼' => '=', '⁽' => '(', '⁾' => ')',
                'ⁱ' => 'i', 'ⁿ' => 'n',
                'ᵃ' => 'a', 'ᵇ' => 'b', 'ᶜ' => 'c', 'ᵈ' => 'd', 'ᵉ' => 'e',
                'ᶠ' => 'f', 'ᵍ' => 'g', 'ʰ' => 'h', 'ʱ' => 'h', 'ʲ' => 'j',
                'ᵏ' => 'k', 'ˡ' => 'l', 'ᵐ' => 'm', 'ᵒ' => 'o', 'ᵖ' => 'p',
                'ʳ' => 'r', 'ˢ' => 's', 'ᵗ' => 't', 'ᵘ' => 'u', 'ᵛ' => 'v',
                'ʷ' => 'w', 'ˣ' => 'x', 'ʸ' => 'y', 'ᶻ' => 'z',
                'ᵅ' => 'α', 'ᵝ' => 'β', 'ᵞ' => 'γ', 'ᵟ' => 'δ',
                'ᵠ' => 'φ', 'ᵡ' => 'χ', 'ᶿ' => 'θ',
                'ᴬ' => 'A', 'ᴮ' => 'B', 'ᴰ' => 'D', 'ᴱ' => 'E',
                'ᴳ' => 'G', 'ᴴ' => 'H', 'ᴵ' => 'I', 'ᴶ' => 'J',
                'ᴷ' => 'K', 'ᴸ' => 'L', 'ᴹ' => 'M', 'ᴺ' => 'N',
                'ᴼ' => 'O', 'ᴾ' => 'P', 'ᴿ' => 'R', 'ᵀ' => 'T',
                'ᵁ' => 'U', 'ᵂ' => 'W',
                'ᵸ' => 'н',
            ],
        ];
    }

    /**
     * Делит строку на обычный текст и символы индексов.
     *
     * @param string $text
     * @return array
     */
    protected function splitUnicodeIndexText($text)
    {
        $map = $this->getUnicodeIndexCharacterMap();
        $allCharacters = array_merge(
            array_keys($map['subscript']),
            array_keys($map['superscript'])
        );

        $quotedCharacters = array_map(
            static function ($character) {
                return preg_quote($character, '/');
            },
            $allCharacters
        );

        $pattern = '/(' . implode('|', $quotedCharacters) . ')/u';
        $parts = preg_split($pattern, (string)$text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return [['text' => (string)$text, 'verticalAlign' => null]];
        }

        $segments = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (isset($map['subscript'][$part])) {
                $segments[] = [
                    'text' => $map['subscript'][$part],
                    'verticalAlign' => 'subscript',
                ];
            } elseif (isset($map['superscript'][$part])) {
                $segments[] = [
                    'text' => $map['superscript'][$part],
                    'verticalAlign' => 'superscript',
                ];
            } else {
                $segments[] = [
                    'text' => $part,
                    'verticalAlign' => null,
                ];
            }
        }

        return $segments;
    }

    /**
     * Добавляет текст с Unicode-индексами в уже созданный TextRun.
     * Поддерживает также переносы строк и специальный режим, в котором
     * обычные цифры маркировки превращаются в нижние индексы.
     *
     * @param mixed $textRun
     * @param mixed $text
     * @param array $fontStyle
     * @param bool $convertPlainDigitsToSubscript
     * @return mixed
     */
    protected function appendTextWithUnicodeIndices(
        $textRun,
        $text,
        array $fontStyle = [],
        $convertPlainDigitsToSubscript = false
    ) {
        $text = (string)($text ?? '');
        $map = $this->getUnicodeIndexCharacterMap();

        $allCharacters = array_merge(
            array_keys($map['subscript']),
            array_keys($map['superscript'])
        );

        $quotedCharacters = array_map(
            static function ($character) {
                return preg_quote($character, '/');
            },
            $allCharacters
        );

        $alternatives = array_merge(
            ['<w:br\s*\/>', '\r\n', '\r', '\n'],
            $quotedCharacters
        );

        if ($convertPlainDigitsToSubscript) {
            $alternatives[] = '[0-9]';
        }

        $pattern = '/(' . implode('|', $alternatives) . ')/u';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            $textRun->addText($text, $fontStyle);
            return $textRun;
        }

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (preg_match('/^(<w:br\s*\/>|\r\n|\r|\n)$/u', $part)) {
                $textRun->addTextBreak();
            } elseif (isset($map['subscript'][$part])) {
                $textRun->addText(
                    $map['subscript'][$part],
                    array_merge($fontStyle, ['subScript' => true])
                );
            } elseif (isset($map['superscript'][$part])) {
                $textRun->addText(
                    $map['superscript'][$part],
                    array_merge($fontStyle, ['superScript' => true])
                );
            } elseif (
                $convertPlainDigitsToSubscript
                && preg_match('/^[0-9]$/D', $part)
            ) {
                $textRun->addText(
                    $part,
                    array_merge($fontStyle, ['subScript' => true])
                );
            } else {
                $textRun->addText($part, $fontStyle);
            }
        }

        return $textRun;
    }

    /**
     * Выводит Unicode-цифры и буквы-индексы через форматирование Word.
     * Обычный текст передаётся без изменений.
     *
     * @param mixed $cell Ячейка таблицы PhpWord.
     * @param mixed $text Текст для вывода.
     * @param array $fontStyle Стиль шрифта.
     * @param array|null $paragraphStyle Стиль абзаца.
     * @return mixed
     */
    protected function addTextWithUnicodeIndices($cell, $text, array $fontStyle = [], $paragraphStyle = null)
    {
        $text = (string)($text ?? '');
        $map = $this->getUnicodeIndexCharacterMap();

        foreach (array_merge(array_keys($map['subscript']), array_keys($map['superscript'])) as $indexCharacter) {
            if (strpos($text, $indexCharacter) !== false) {
                $textRun = $cell->addTextRun($paragraphStyle ?? []);
                return $this->appendTextWithUnicodeIndices($textRun, $text, $fontStyle);
            }
        }

        return $cell->addText($text, $fontStyle, $paragraphStyle);
    }

    /**
     * Не даёт разрывать шапки таблиц между страницами при конвертации DOCX -> PDF.
     *
     * Что делается в document.xml:
     *  - строки с w:tblHeader получают w:cantSplit (строка шапки не рвётся по страницам);
     *  - все абзацы в строках шапки получают w:keepNext + w:keepLines
     *    (шапка не остаётся одна внизу страницы, а переезжает вместе с первой строкой данных);
     *  - абзац непосредственно перед таблицей («Таблица N») получает w:keepNext
     *    (подпись не отрывается от таблицы).
     *
     * @param string $docxPath
     * @return int Количество изменённых строк/абзацев.
     */
    protected function keepTableHeadersTogetherInDocx($docxPath)
    {
        if (
            !is_string($docxPath)
            || $docxPath === ''
            || !is_file($docxPath)
            || !class_exists('\ZipArchive')
            || !class_exists('\DOMDocument')
            || !class_exists('\DOMXPath')
        ) {
            return 0;
        }

        $zip = new \ZipArchive();
        if ($zip->open($docxPath) !== true) {
            return 0;
        }

        $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $changes = 0;

        try {
            $xml = $zip->getFromName('word/document.xml');
            if (!is_string($xml) || $xml === '') {
                $zip->close();
                return 0;
            }

            $prev = libxml_use_internal_errors(true);
            $dom = new \DOMDocument('1.0', 'UTF-8');
            $dom->preserveWhiteSpace = true;
            $dom->formatOutput = false;
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);

            if (!$loaded) {
                $zip->close();
                return 0;
            }

            $xpath = new \DOMXPath($dom);
            $xpath->registerNamespace('w', $ns);

            // Добавляет в w:pPr элемент keepNext/keepLines в правильном порядке схемы
            // (после w:pStyle, до остальных свойств).
            $setKeep = function (\DOMElement $p) use ($dom, $ns, $xpath, &$changes) {
                $pPr = null;
                foreach ($p->childNodes as $child) {
                    if ($child instanceof \DOMElement && $child->namespaceURI === $ns && $child->localName === 'pPr') {
                        $pPr = $child;
                        break;
                    }
                }
                if ($pPr === null) {
                    $pPr = $dom->createElementNS($ns, 'w:pPr');
                    $p->insertBefore($pPr, $p->firstChild);
                }

                $has = function ($name) use ($pPr, $ns) {
                    foreach ($pPr->childNodes as $c) {
                        if ($c instanceof \DOMElement && $c->namespaceURI === $ns && $c->localName === $name) {
                            return true;
                        }
                    }
                    return false;
                };

                // Точка вставки: сразу после w:pStyle, если он есть, иначе первым.
                $anchor = $pPr->firstChild;
                foreach ($pPr->childNodes as $c) {
                    if ($c instanceof \DOMElement && $c->namespaceURI === $ns && $c->localName === 'pStyle') {
                        $anchor = $c->nextSibling;
                        break;
                    }
                }

                $toAdd = [];
                if (!$has('keepNext')) {
                    $toAdd[] = 'keepNext';
                }
                if (!$has('keepLines')) {
                    $toAdd[] = 'keepLines';
                }
                foreach ($toAdd as $name) {
                    $pPr->insertBefore($dom->createElementNS($ns, 'w:' . $name), $anchor);
                    $changes++;
                }
            };

            // 1. Строки шапки: cantSplit + keepNext для всех абзацев внутри.
            $headerRows = $xpath->query('//w:tr[w:trPr/w:tblHeader]');
            if ($headerRows !== false) {
                foreach ($headerRows as $tr) {
                    $trPr = $xpath->query('w:trPr', $tr)->item(0);
                    if ($trPr instanceof \DOMElement) {
                        if ($xpath->query('w:cantSplit', $trPr)->length === 0) {
                            $trPr->insertBefore($dom->createElementNS($ns, 'w:cantSplit'), $trPr->firstChild);
                            $changes++;
                        }
                    }

                    $paragraphs = $xpath->query('.//w:p', $tr);
                    if ($paragraphs !== false) {
                        foreach ($paragraphs as $p) {
                            $setKeep($p);
                        }
                    }
                }
            }

            // 2. Подпись «Таблица N»: абзац прямо перед таблицей держим вместе с ней.
            $tables = $xpath->query('//w:tbl');
            if ($tables !== false) {
                foreach ($tables as $tbl) {
                    $prevNode = $tbl->previousSibling;
                    while ($prevNode !== null && !($prevNode instanceof \DOMElement)) {
                        $prevNode = $prevNode->previousSibling;
                    }
                    if (
                        $prevNode instanceof \DOMElement
                        && $prevNode->namespaceURI === $ns
                        && $prevNode->localName === 'p'
                    ) {
                        $setKeep($prevNode);
                    }
                }
            }

            if ($changes > 0) {
                $newXml = $dom->saveXML();
                if (is_string($newXml) && $newXml !== '') {
                    $zip->addFromString('word/document.xml', $newXml);
                }
            }
        } finally {
            $zip->close();
        }

        return $changes;
    }

    /**
     * Исправляет Unicode-верхние и нижние индексы непосредственно в DOCX.
     *
     * В отличие от обработки отдельных ячеек, этот проход охватывает весь
     * документ: основной текст, таблицы, колонтитулы, сноски и примечания.
     * Unicode-символы заменяются обычными буквами/цифрами с w:vertAlign,
     * чтобы разные PDF-конвертеры одинаково отображали индексы.
     *
     * @param string $docxPath
     * @return int Количество обработанных текстовых фрагментов.
     */
    protected function normalizeUnicodeIndicesInDocx($docxPath)
    {
        if (
            !is_string($docxPath)
            || $docxPath === ''
            || !is_file($docxPath)
            || !class_exists('\ZipArchive')
            || !class_exists('\DOMDocument')
            || !class_exists('\DOMXPath')
        ) {
            return 0;
        }

        $zip = new \ZipArchive();
        if ($zip->open($docxPath) !== true) {
            return 0;
        }

        $wordNamespace = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $xmlNamespace = 'http://www.w3.org/XML/1998/namespace';
        $processedFragments = 0;

        try {
            $entries = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);

                if (
                    is_string($entryName)
                    && preg_match(
                        '#^word/(?:document|header\d+|footer\d+|footnotes|endnotes|comments)\.xml$#i',
                        $entryName
                    )
                ) {
                    $entries[] = $entryName;
                }
            }

            foreach ($entries as $entryName) {
                $xml = $zip->getFromName($entryName);
                if (!is_string($xml) || $xml === '') {
                    continue;
                }

                $previousLibxmlSetting = libxml_use_internal_errors(true);

                $dom = new \DOMDocument('1.0', 'UTF-8');
                $dom->preserveWhiteSpace = true;
                $dom->formatOutput = false;

                $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
                libxml_clear_errors();
                libxml_use_internal_errors($previousLibxmlSetting);

                if (!$loaded) {
                    continue;
                }

                $xpath = new \DOMXPath($dom);
                $xpath->registerNamespace('w', $wordNamespace);

                $textNodes = $xpath->query('//w:t');
                if ($textNodes === false || $textNodes->length === 0) {
                    continue;
                }

                // Сохраняем список узлов заранее, потому что ниже DOM изменяется.
                $nodes = [];
                foreach ($textNodes as $textNode) {
                    $nodes[] = $textNode;
                }

                $entryChanged = false;

                foreach ($nodes as $textNode) {
                    $text = $textNode->nodeValue;
                    if (!is_string($text) || $text === '') {
                        continue;
                    }

                    $segments = $this->splitUnicodeIndexText($text);
                    $hasIndex = false;

                    foreach ($segments as $segment) {
                        if ($segment['verticalAlign'] !== null) {
                            $hasIndex = true;
                            break;
                        }
                    }

                    if (!$hasIndex) {
                        continue;
                    }

                    $run = $textNode->parentNode;
                    if (
                        !$run instanceof \DOMElement
                        || $run->namespaceURI !== $wordNamespace
                        || $run->localName !== 'r'
                    ) {
                        continue;
                    }

                    // Безопасно делим только обычный текстовый run:
                    // один w:t и, опционально, один w:rPr.
                    $runProperties = null;
                    $textNodeCount = 0;
                    $hasUnsupportedChildren = false;

                    foreach ($run->childNodes as $runChild) {
                        if ($runChild instanceof \DOMElement) {
                            if (
                                $runChild->namespaceURI === $wordNamespace
                                && $runChild->localName === 'rPr'
                            ) {
                                $runProperties = $runChild;
                            } elseif (
                                $runChild->namespaceURI === $wordNamespace
                                && $runChild->localName === 't'
                            ) {
                                $textNodeCount++;
                            } else {
                                $hasUnsupportedChildren = true;
                            }
                        } elseif (
                            $runChild->nodeType === XML_TEXT_NODE
                            && trim($runChild->nodeValue) === ''
                        ) {
                            continue;
                        } else {
                            $hasUnsupportedChildren = true;
                        }
                    }

                    if ($textNodeCount !== 1 || $hasUnsupportedChildren) {
                        continue;
                    }

                    $parent = $run->parentNode;
                    if (!$parent) {
                        continue;
                    }

                    $runAttributes = [];
                    if ($run->hasAttributes()) {
                        foreach ($run->attributes as $attribute) {
                            $runAttributes[] = [
                                'namespace' => $attribute->namespaceURI,
                                'name' => $attribute->nodeName,
                                'value' => $attribute->nodeValue,
                            ];
                        }
                    }

                    $preserveSpace = (
                        $textNode->getAttributeNS($xmlNamespace, 'space') === 'preserve'
                    );

                    foreach ($segments as $segment) {
                        if ($segment['text'] === '') {
                            continue;
                        }

                        $newRun = $dom->createElementNS($wordNamespace, 'w:r');

                        foreach ($runAttributes as $attribute) {
                            if (!empty($attribute['namespace'])) {
                                $newRun->setAttributeNS(
                                    $attribute['namespace'],
                                    $attribute['name'],
                                    $attribute['value']
                                );
                            } else {
                                $newRun->setAttribute($attribute['name'], $attribute['value']);
                            }
                        }

                        $newRunProperties = $runProperties
                            ? $runProperties->cloneNode(true)
                            : null;

                        if ($segment['verticalAlign'] !== null) {
                            if (!$newRunProperties) {
                                $newRunProperties = $dom->createElementNS($wordNamespace, 'w:rPr');
                            }

                            $existingAlignments = $newRunProperties->getElementsByTagNameNS(
                                $wordNamespace,
                                'vertAlign'
                            );

                            while ($existingAlignments->length > 0) {
                                $alignmentNode = $existingAlignments->item(0);
                                $alignmentNode->parentNode->removeChild($alignmentNode);
                            }

                            $verticalAlign = $dom->createElementNS($wordNamespace, 'w:vertAlign');
                            $verticalAlign->setAttributeNS(
                                $wordNamespace,
                                'w:val',
                                $segment['verticalAlign']
                            );

                            // w:vertAlign размещаем перед языковыми настройками, если они есть.
                            $insertBefore = null;
                            foreach ($newRunProperties->childNodes as $propertyChild) {
                                if (
                                    $propertyChild instanceof \DOMElement
                                    && $propertyChild->namespaceURI === $wordNamespace
                                    && in_array($propertyChild->localName, ['rtl', 'cs', 'lang', 'eastAsianLayout', 'specVanish', 'oMath'], true)
                                ) {
                                    $insertBefore = $propertyChild;
                                    break;
                                }
                            }

                            $newRunProperties->insertBefore($verticalAlign, $insertBefore);
                        }

                        if ($newRunProperties) {
                            $newRun->appendChild($newRunProperties);
                        }

                        $newText = $dom->createElementNS($wordNamespace, 'w:t');
                        $needsPreserveSpace = (
                            $preserveSpace
                            || preg_match('/^\s|\s$/u', $segment['text'])
                        );

                        if ($needsPreserveSpace) {
                            $newText->setAttributeNS($xmlNamespace, 'xml:space', 'preserve');
                        }

                        $newText->appendChild($dom->createTextNode($segment['text']));
                        $newRun->appendChild($newText);

                        $parent->insertBefore($newRun, $run);
                    }

                    $parent->removeChild($run);
                    $processedFragments++;
                    $entryChanged = true;
                }

                if ($entryChanged) {
                    $updatedXml = $dom->saveXML();
                    if (is_string($updatedXml) && $updatedXml !== '') {
                        $zip->addFromString($entryName, $updatedXml);
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return $processedFragments;
    }

    /**
     * Создание таблицы итоговых сумм с фиксированным положением двоеточий.
     *
     * @param array $rows Строки в формате [название, сумма, выделить жирным].
     * @param string|null $templateDoc Путь к шаблону для определения ширины.
     * @return Table
     */
    protected function createPriceSummaryTable(array $rows, $templateDoc = null)
    {
        $tableWidth = $this->getTemplateContentWidthTwips($templateDoc);
        $amountWidth = 1050;
        $labelWidth = $tableWidth - $amountWidth;

        $table = new Table([
            'width'             => $tableWidth,
            'unit'              => TblWidth::TWIP,
            'alignment'         => 'right',
            'borderSize'        => 0,
            'borderColor'       => 'FFFFFF',
            'cellMargin'        => 0,
            'cellMarginLeft'    => 0,
            'cellMarginRight'   => 0,
            'layout'            => 'fixed',
        ]);

        $cellStyle = [
            'valign'       => 'center',
            'borderSize'   => 0,
            'borderColor'  => 'FFFFFF',
        ];

        $labelParagraph = [
            'alignment'   => 'right',
            'spaceBefore' => 0,
            'spaceAfter'  => 0,
        ];
        $amountParagraph = [
            'alignment'   => 'right',
            'spaceBefore' => 0,
            'spaceAfter'  => 0,
        ];

        foreach ($rows as $row) {
            $label = trim((string)($row[0] ?? ''));
            $value = (string)($row[1] ?? '');
            $bold = !empty($row[2]);

            // Двоеточие добавляется к названию в той же ячейке:
            // оно касается текста, но правый край всех подписей остаётся ровным.
            $label = rtrim($label, " \t\n\r\0\x0B:") . ':';

            $table->addRow();
            $fontStyle = [
                'name' => 'Times New Roman',
                'size' => 10,
                'bold' => $bold,
            ];

            // Узкая колонка суммы сокращает расстояние между подписью и ценой.
            $table->addCell($labelWidth, $cellStyle)
                ->addText($label, $fontStyle, $labelParagraph);
            $table->addCell($amountWidth, $cellStyle)
                ->addText($value, $fontStyle, $amountParagraph);
        }

        return $table;
    }


    /**
     * * Подготовка данных для коммерческого предложения
     * @param $dealID
     */
    public function commercialOffer($dealID)
    {
        $companyModel = new Company();
        $requestModel = new Request();
        $historyModel = new History();
        $userModel = new User();
        $gostModel = new Gost();

        $companyInformation = $companyModel->getRequisiteByDealId($dealID);

        //        $this->pre(
        //            $companyInformation, true
        //        );

        $dealInformation = $requestModel->getTzByDealId($dealID);
        $ndsRate = $this->getNdsPercent($dealInformation);
        $ndsMultiplier = 1 + ($ndsRate / 100);
        //		$this->pre($dealInformation);

        $TZ_ID = $dealInformation['ID'];

        $res_kp = $this->DB->Query("SELECT * FROM `KP` WHERE `TZ_ID`=" . $TZ_ID)->Fetch();
        $this->DB->Query("UPDATE ba_tz SET not_need_send2 = 1 WHERE ID =" . $TZ_ID);
        $date = date('Y-m-d H:i:s');

        $dateKP = date('d-m-Y_H-i-s', strtotime($date));

        $curdate = "КП_" . $dateKP;
        $curdateEng = "KP_" . $dateKP;

        if ($res_kp) {
            $this->DB->Query("UPDATE `KP` SET `DATE`= NOW(), `ACTUAL_VER` ='" . $curdate . "' WHERE `TZ_ID`=" . $TZ_ID);
            $str_type = 'Обновление комерческого предложения';
        } else {
            $this->DB->Query("INSERT INTO `KP` (`DATE`, `TZ_ID`, `ACTUAL_VER`) VALUES (NOW(), " . $TZ_ID . ", '" . $curdate . "')");
            $str_type = 'Формирование комерческого предложения';
        }

        $currentUser = $userModel->getCurrentUser();

        $history = [
            'DATE' => $date,
            'ASSIGNED' => $currentUser['NAME'] . ' ' . $currentUser['LAST_NAME'],
            'TZ_ID' => $TZ_ID,
            'USER_ID' => $currentUser['ID'],
            'TYPE' => $str_type,
            'REQUEST' => $dealInformation['REQUEST_TITLE'],
        ];

        $historyModel->addHistory($history);

        $str_num_request = !empty($dealInformation['REQUEST_TITLE']) ? explode(' ', $dealInformation['REQUEST_TITLE'])[1] : '';

        $res_kp = $this->DB->Query("SELECT * FROM `KP` WHERE `TZ_ID`=" . $TZ_ID)->Fetch();

        if ($dealInformation['DAY_TO_TEST']) {
            $cur = date('d.m.Y'); //текущая дата
            switch ($dealInformation['type_of_day']) {
                case 'day':
                    $typeDay = StringHelper::num_word($dealInformation['DAY_TO_TEST'], 'календарный день', 'календарных дня', 'календарных дней');
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;
                case 'work_day':
                    $typeDay = StringHelper::num_word($dealInformation['DAY_TO_TEST'], 'рабочий день', 'рабочих дня', 'рабочих дней');
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;
                case 'month':
                    $typeDay = StringHelper::num_word($dealInformation['DAY_TO_TEST'], 'месяц', 'месяца', 'месяцев');
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;
                case 'custom':
                    $typeDay = 'до ' . date('d.m.Y', strtotime($dealInformation['DAY_TO_TEST']));
                    $current_day = $typeDay;
                    break;
                default:
                    $typeDay = '';
            }

            //кол-во пришедших дней

            $day_to_test_text = "Срок проведения испытаний " . $current_day . " с момента поступления проб (образцов) в ИЦ, подписания договора, технической заявки и соблюдения условий оплаты по Договору.";
            $day_to_test_note = 'Срок проведения испытаний является ориентировочным и может быть скорректирован по согласованию сторон.';
        } else {
            $day_to_test_text = '';
            $day_to_test_note = '';
        }
        $discount = '';
        if (!empty($dealInformation['DISCOUNT'])) {
            $discount = "с учетом скидки";
        }

        $stringSum = '';

        if ($ndsRate > 0) {
            $stringSum = ucfirst(StringHelper::num2str($dealInformation['price_discount'] * $ndsMultiplier));
        } else {
            $stringSum = StringHelper::num2str($dealInformation['price_discount']);
        }

        $strSumArr = explode(' ', $stringSum);
        $rubIndex = 999999;

        $strEnd = '';
        $strStart = '';

        foreach ($strSumArr as $key => $value) {
            if ($value == 'рублей' || $value == 'рубля' || $value == 'рубль') {
                $rubIndex = $key;

                $strEnd .= $value;
            }

            if ($key > $rubIndex) {
                $strEnd .= ' ' . $value;
            }

            if ($key < $rubIndex) {
                $strStart .= ' ' . $value;
            }
        }

        $strStart = substr($strStart, 1);

        if ($ndsRate > 0) {
            $sumValue = number_format($dealInformation['price_discount'] * $ndsMultiplier, 2, ',', ' ');
        } else {
            $sumValue = number_format($dealInformation['price_discount'], 2, ',', ' ');
        }

        $CommInformation = [
            'id' => $dealID,
            'num_request' => $str_num_request,
            'date' => $res_kp['DATE'],
            'curDate' => $curdate,
            'curDateEn' => $curdateEng,
            'SUM' => $sumValue,
            'nds' => ($ndsRate > 0),
            'NDS_TYPE' => ($ndsRate > 0 ? $ndsRate . '%' : ''),
            'NUM_KP' => $res_kp['ID'],
            'NUM_DATE' => date('d.m.Y', strtotime($res_kp['DATE'])),
            'NUM_REQUEST' => !empty($str_num_request) ? $str_num_request : '',
            'CLIENT_NAME' => preg_replace('/"([^"]*)"/', "«$1»", $companyInformation['NAME']),
            //'COMMENT_KP' => !empty($dealInformation['COMMENT_KP']) ? $dealInformation['COMMENT_KP'] : '',
            'DAY_TO_TEST_TEXT' => $day_to_test_text,
            'DAY_TO_TEST_NOTE' => $day_to_test_note . (!empty($dealInformation['COMMENT_KP']) ? ("\n<w:br/>" . $dealInformation['COMMENT_KP']) : ''),
            'discount' => $discount,
            'sum_string' => StringHelper::mb_strtoupper_first($strStart),
            'end_str' => $strEnd
        ];


        $arrGost = $gostModel->getGostMaterialByDealID($dealID);
        $this->createCommercialOfferDocument($CommInformation, $arrGost, $dealID, $dealInformation);
    }

    /**
     * Подготовка данных для приложения к договору
     * @param $dealID
     */
    public function technicalSpecification($dealID)
    {
        $companyModel = new Company();
        $requestModel = new Request();
        $historyModel = new History();
        $userModel = new User();
        $gostModel = new Gost();
        $orderModel = new Order();
        $requirementModel = new Requirement();

        $companyInformation = $companyModel->getRequisiteByDealId($dealID);

        $dealInformation = $requestModel->getTzByDealId($dealID);
        $ndsRate = $this->getNdsPercent($dealInformation);
        $ndsRateMultiplier = $ndsRate / 100;
        $ndsMultiplier = 1 + $ndsRateMultiplier;
        $dateStartIsp = $requestModel->getDateStartIsp($dealID);

        $materialsArray = $requestModel->getMaterialsForDeal($dealID);
        $materialsString = implode(', ', $materialsArray);

        $TZ_ID = $dealInformation['ID'];

        $date = date('Y-m-d H:i:s');

        $dateTZ = date('d-m-Y_H-i-s', strtotime($date));
        $dateStart = date('d.m.Y', strtotime($dealInformation['day_start']));

        $curdate = "ТЗ_" . $dealInformation['request_number'] . "_" . $dateTZ;
        $curdateEng = "TZ_" . $dealInformation['request_number'] . "_" . $dateTZ;

        $res_tz = $this->DB->Query("SELECT * FROM `TZ_DOC` WHERE `TZ_ID`=" . $TZ_ID)->Fetch();
        $this->DB->Query("UPDATE ba_tz SET not_need_send2 = 1 WHERE ID =" . $TZ_ID);
        $lastNumber = 1;
        $sqlNumber = $this->DB->Query("SELECT max(`number`) as num FROM `TZ_DOC` WHERE year(`DATE`) = " . date('Y'))->Fetch();
        if (!empty($sqlNumber['num'])) {
            $lastNumber = $sqlNumber['num'] + 1;
        }
        if ($res_tz['ID']) {
            $this->DB->Query("UPDATE `TZ_DOC` SET `DATE`= NOW(), `ACTUAL_VER` ='" . $curdate . "' WHERE `TZ_ID`=" . $TZ_ID);
            $str_type = 'Обновление приложения к договору (ТЗ)';
        } else {
            $this->DB->Query("INSERT INTO `TZ_DOC` (`DATE`, `TZ_ID`, `ACTUAL_VER`, `number`) VALUES (NOW(), " . $TZ_ID . ", '" . $curdate . "', {$dealInformation['request_number']})");
            $str_type = 'Формирование приложения к договору (ТЗ)';
        }

        $currentUser = $userModel->getCurrentUser($dealID);

        $history = [
            'DATE' => $date,
            'ASSIGNED' => $currentUser['NAME'] . ' ' . $currentUser['LAST_NAME'],
            'TZ_ID' => $TZ_ID,
            'USER_ID' => $currentUser['ID'],
            'TYPE' => $str_type,
            'REQUEST' => $dealInformation['REQUEST_TITLE'],
        ];

        $historyModel->addHistory($history);

        if ($dealInformation['DAY_TO_TEST']) {
            $cur = date('d.m.Y'); //текущая дата
            switch ($dealInformation['type_of_day']) {
                case 'day':
                    $typeDay = StringHelper::num_word($dealInformation['DAY_TO_TEST'], 'календарный день', 'календарных дня', 'календарных дней');
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;
                case 'work_day':
                    $typeDay = StringHelper::num_word($dealInformation['DAY_TO_TEST'], 'рабочий день', 'рабочих дня', 'рабочих дней');
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;
                case 'month':
                    $typeDay = StringHelper::num_word($dealInformation['DAY_TO_TEST'], 'месяц', 'месяца', 'месяцев');
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;
                case 'custom':
                    $typeDay = 'до ' . date('d.m.Y', strtotime($dealInformation['DAY_TO_TEST']));
                    $current_day = $typeDay;
                    break;
                default:
                    $typeDay = '';
            }

            //кол-во пришедших дней

            //			$day_to_test_text = "Срок проведения испытаний " . $current_day . " с момента поступления проб (образцов) в ИЦ, подписания договора, технической заявки и оплаты испытаний.";
            $day_to_test_text = "Специалисты готовы приступить к работе с " . $dateStart . " года. Срок проведения испытаний " . $current_day . " при условии поступления проб в Испытательный центр (далее ИЦ), подписания Договора, Технической заявки и оплаты за испытания.";
            $day_to_test_note = 'Срок проведения испытаний является ориентировочным и может быть скорректирован по согласованию сторон.';
        } else {
            $day_to_test_text = '';
            $day_to_test_note = '';
        }

        $monthStart = date('m', strtotime($dateStart));
        $yearStart = date('Y', strtotime($dateStart));
        $dayStart = date('d', strtotime($dateStart));


        $res_tz = $this->DB->Query("SELECT * FROM `TZ_DOC` WHERE `TZ_ID`=" . $TZ_ID)->Fetch();
        $str_num_request = !empty($dealInformation['REQUEST_TITLE']) ? explode(' ', $dealInformation['REQUEST_TITLE'])[1] : '';

        $dogovor_num = $orderModel->getOrderByDealId($dealID);
        $dogovor_num = explode('№', $dogovor_num)[1];

        $actProbe = $requirementModel->getActBase($dealID);

        $placeProbe = !empty($actProbe['PLACE_PROBE']) ? trim($actProbe['PLACE_PROBE']) . ';' : '-';
        $dateProbe = !empty($actProbe['DATE_PROBE']) ? date('d.m.Y', strtotime($actProbe['DATE_PROBE'])) : '';

        $placeDateStr = "{$placeProbe} {$dateProbe}";
        if ($ndsRate > 0) {
            $sumFull = $dealInformation['price_discount'] * $ndsMultiplier;
            $sum_nds = number_format($dealInformation['price_discount'] * $ndsRateMultiplier, 2, ',', ' ') . ' руб.';
            $nds_text = "(НДС {$ndsRate}% " . $sum_nds . ")";
        } else {
            $sumFull = $dealInformation['price_discount'];
            $nds_text = '';
        }

        $sumPrice = !empty($dealInformation['DISCOUNT']) ? 'с учетом скидки:' . $sumFull : $sumFull;
        //блок информации о заявке
        $test_for = '';
        $compliance = '';
        $protocol_as = '';
        //Испытания проводятся:
        if ($dealInformation['tests_for'] == 'own') {
            $test_for = 'для собственных нужд';
        } elseif ($dealInformation['tests_for'] == 'certification') {
            $test_for = 'для предоставления в орган по сертификации (сертификация, декларация продукции)';
        }

        //Указывать соответствие:
        if ($dealInformation['is_indicate_compliance'] == 0) {
            $compliance = 'нет';
        } elseif ($dealInformation['is_indicate_compliance'] == 1) {
            $compliance = 'да. ' . $dealInformation['compliance'];
        }

        //Результаты испытаний (исследований) оформить:
        if ($dealInformation['presented_as'] == 'protocol') {
            $protocol_as = 'протокол испытаний по ГОСТ Р 58973';
        } elseif ($dealInformation['presented_as'] == 'another') {
            $protocol_as = 'протокол испытаний по форме Заказчика';
        }

        //Необходимые сведения и документы для проведения испытаний
        // add_info may be NULL or contain invalid/empty JSON when no checkboxes were selected.
        // Decode as an array and normalize before iteration (PHP 8 requires iterable input).
        $addInfoArr = json_decode((string)($dealInformation['add_info'] ?? ''), true);
        if (!is_array($addInfoArr)) {
            $addInfoArr = [];
        }
        $addInfoParam = [
            'passport' => 'особые сведения о физических, химических характеристиках продукции (состав, направления формования и т.д.)',
            'tu' => 'ТУ на производство продукции',
            'consist' => 'документ о качестве продукции',
            'another' => 'иное',
        ];

        $addInfoParam2 = [];
        foreach ($addInfoArr as $itemInfo) {
            if (is_string($itemInfo) && isset($addInfoParam[$itemInfo])) {
                $addInfoParam2[] = $addInfoParam[$itemInfo];
            }
        }
        $addInfoResult = implode('<w:br/>', $addInfoParam2);

        $currentLocation = $dealInformation['location'] ? $dealInformation['location'] : '-';

        $threeArray = [];
        if ($dealInformation['tests_for'] == 'own') {
            $threeArray =
                [
                    '☒',
                    '☐',
                    '☐',
                    '☐',
                ];
        } else if ($dealInformation['tests_for'] == 'certification') {
            $threeArray =
                [
                    '☐',
                    '☒',
                    '☐',
                    '☐',
                ];
        } else if ($dealInformation['tests_for'] == 'declaration') {
            $threeArray =
                [
                    '☐',
                    '☐',
                    '☒',
                    '☐',
                ];
        } else if ($dealInformation['tests_for'] == 'forensic') {
            $threeArray =
                [
                    '☐',
                    '☐',
                    '☐',
                    '☒',
                ];
        } else {
            $threeArray =
                [
                    '☐',
                    '☐',
                    '☐',
                    '☐',
                ];
        }

        $fourArray = [];
        if (strval($dealInformation['is_indicate_compliance']) == '0') {
            $normativeGost = '__________________________';
            $normativeSTO = '_______________________________________________';
            $fourArray =
                [
                    '☐',
                    '☐',
                    '☒',
                ];
        } else if ($dealInformation['is_indicate_compliance'] == 1) {
            $normativeGost = $dealInformation['compliance'] ? $dealInformation['compliance'] : '-';
            $normativeSTO = '_______________________________________________';
            $fourArray =
                [
                    '☒',
                    '☐',
                    '☐',
                ];
        } else if ($dealInformation['is_indicate_compliance'] == 2) {
            $normativeGost = '__________________________';
            $normativeSTO = $dealInformation['tu_sto'] ? $dealInformation['tu_sto'] : '-';
            $fourArray =
                [
                    '☐',
                    '☒',
                    '☐',
                ];
        } else {
            $normativeGost = '__________________________';
            $normativeSTO = '_______________________________________________';
            $fourArray =
                [
                    '☐',
                    '☐',
                    '☐',
                ];
        }

        $fiveArray = [];
        if ($dealInformation['presented_as'] == 'protocol') {
            $fiveArray =
                [
                    '☒',
                    '☐'
                ];
        } else if ($dealInformation['presented_as'] == 'another') {
            $fiveArray =
                [
                    '☐',
                    '☒'
                ];
        } else {
            $fiveArray =
                [
                    '☐',
                    '☐'
                ];
        }

        $sixArray = [];
        if ($dealInformation['protocol_given'] == 'fact') {
            $sixArray =
                [
                    '☒',
                    '☐'
                ];
        } else if ($dealInformation['protocol_given'] == 'all') {
            $sixArray =
                [
                    '☐',
                    '☒'
                ];
        } else {
            $sixArray =
                [
                    '☐',
                    '☐'
                ];
        }

        $sevenArray = ['', '☐', '☐', '☐'];
        $reqInfo = '_____________________________________________';
        // Empty add_info is valid: treat it as no additional documents selected.
        $addInfoArray = json_decode((string)($dealInformation['add_info'] ?? ''), true);
        if (!is_array($addInfoArray)) {
            $addInfoArray = [];
        }

        if (in_array('passport', $addInfoArray, true)) {
            $sevenArray[1] = '☒';
        }

        if (in_array('consist', $addInfoArray, true)) {
            $sevenArray[2] = '☒';
        }

        if ($dealInformation['req_inf']) {
            $reqInfo = $dealInformation['req_inf'];
            $sevenArray[3] = '☒';
        }
        if ($dealInformation['ID'] > 1) {
            $contactModel = new Contact();
            $marked = $contactModel->getMarkedForDoc(
                (int)$dealID,
                $companyInformation,
                $requestData['addMail'] ?? []
            );

            $lines = [];
            foreach ($marked as $c) {
                $name = trim((string)$c['name']);
                $pos = trim((string)$c['position']);
                $phone = trim((string)$c['phone']);
                $mail = trim((string)$c['mail']);

                $parts = array_values(array_filter([$name, $pos, $phone, $mail], fn($v) => $v !== ''));
                if (!empty($parts)) {
                    $lines[] = htmlspecialchars(implode(', ', $parts));
                }
            }

            if (empty($lines)) {
                $contactsHtml = '-';
            } else {
                // Используем <w:br/> для переноса строк
                $contactsHtml = implode('</w:t><w:br/><w:t>', $lines);
            }

            $TZInformation = [
                'id' => $TZ_ID,
                'num_request' => !empty($str_num_request) ? $str_num_request . ' от ' . date('d.m.Y', strtotime($res_tz['DATE'])) : '-',
                'nDogovor' => $dogovor_num,
                'nZakazchik' => preg_replace('/"([^"]*)"/', "«$1»", $companyInformation['NAME']),
                'innZakazchik' => $companyInformation['RQ_INN'],
                'ogrnZakazchik' => $companyInformation['RQ_OGRN'],
                'aZakazchik' => $companyInformation['RQ_ACCOUNTANT'],
                'Phone' => 'тел: ' . $companyInformation['RQ_PHONE'],
                'Email' => 'E-mail: ' . $companyInformation['RQ_FIRST_NAME'],
                'oStroit' => !empty($dealInformation['OBJECT']) ? $dealInformation['OBJECT'] : '-',
                'DAY_TO_TEST_TEXT' => $day_to_test_text,
                'DAY_TO_TEST_NOTE' => $day_to_test_note,
                'dProbe' => ($dealInformation['DATE_ACT'] ? date("d.m.Y", strtotime($dealInformation['DATE_ACT'])) : '-'),
                'date' => $res_tz['DATE'],
                'curDate' => $curdate,
                'curDateEn' => $curdateEng,
                'SUM' => $sumPrice,
                'nds' => ($ndsRate > 0),
                'NDS_TYPE' => ($ndsRate > 0 ? $ndsRate . '%' : ''),
                'NDS_TEXT' => $nds_text,
                'NUM_REQUEST' => !empty($str_num_request) ? 'ПО ЗАЯВКЕ ' . $str_num_request : '-',
                'CLIENT_NAME' => $companyInformation['NAME'],
                'COMMENT_TZ' => !empty($dealInformation['COMMENT_TZ']) ? $dealInformation['COMMENT_TZ'] : '-',
                'mestoSboraProbe' => $placeDateStr,
                'tests_for' => $test_for,
                'compliance' => $compliance,
                'presented_as' => $protocol_as,
                'add_info' => !empty($addInfoResult) ? $addInfoResult : '-',
                'TZ_CONTACTS_DOC' => $contactsHtml,
                'oIspit' => $materialsString ? $materialsString : '-',
                'location' => $currentLocation,
                'threeOne' => $threeArray[0],
                'threeTwo' => $threeArray[1],
                'threeThree' => $threeArray[2],
                'threeFour' => $threeArray[3],
                'fourOne' => $fourArray[0],
                'fourTwo' => $fourArray[1],
                'fourThree' => $fourArray[2],
                'normativeGost' => $normativeGost,
                'normativeSTO' => $normativeSTO,
                'fiveOne' => $fiveArray[0],
                'fiveTwo' => $fiveArray[1],
                'sixOne' => $sixArray[0],
                'sixTwo' => $sixArray[1],
                'sewenTwo' => $sevenArray[1],
                'sewenThree' => $sevenArray[2],
                'sewenFour' => $sevenArray[3],
                'reqInf' => $reqInfo,
                'icProbe' => $dealInformation['probes_to_ic'] ? $dealInformation['probes_to_ic'] : '-',
                'icAddServices' => $dealInformation['additional_services'] ? $dealInformation['additional_services'] : '-',
                'dayStart' => $dayStart ? $dayStart : '__',
                'monthStart' => $monthStart ? $monthStart : '__',
                'yearStart' => $yearStart ? $yearStart : '__',
                'daysCount' => $current_day ? $current_day : '__'
            ];
        } else {
            $TZInformation = [
                'id' => $TZ_ID,
                'num_request' => !empty($str_num_request) ? $str_num_request . ' от ' . date('d.m.Y', strtotime($res_tz['DATE'])) : '-',
                'nDogovor' => $dogovor_num,
                'nZakazchik' => preg_replace('/"([^"]*)"/', "«$1»", $companyInformation['NAME']),
                'innZakazchik' => $companyInformation['RQ_INN'],
                'ogrnZakazchik' => $companyInformation['RQ_OGRN'],
                'aZakazchik' => $companyInformation['RQ_ACCOUNTANT'],
                'Phone' => 'тел: ' . $companyInformation['RQ_PHONE'],
                'Email' => 'E-mail: ' . $companyInformation['RQ_FIRST_NAME'],
                'oStroit' => !empty($dealInformation['OBJECT']) ? $dealInformation['OBJECT'] : '-',
                'DAY_TO_TEST_TEXT' => $day_to_test_text,
                'DAY_TO_TEST_NOTE' => $day_to_test_note,
                'dProbe' => ($dealInformation['DATE_ACT'] ? date("d.m.Y", strtotime($dealInformation['DATE_ACT'])) : '-'),
                'date' => $res_tz['DATE'],
                'curDate' => $curdate,
                'curDateEn' => $curdateEng,
                'SUM' => $sumPrice,
                'nds' => ($ndsRate > 0),
                'NDS_TYPE' => ($ndsRate > 0 ? $ndsRate . '%' : ''),
                'NDS_TEXT' => $nds_text,
                'NUM_REQUEST' => !empty($str_num_request) ? 'ПО ЗАЯВКЕ ' . $str_num_request : '-',
                'CLIENT_NAME' => $companyInformation['NAME'],
                'COMMENT_TZ' => !empty($dealInformation['COMMENT_TZ']) ? $dealInformation['COMMENT_TZ'] : '-',
                'mestoSboraProbe' => $placeDateStr,
                'tests_for' => $test_for,
                'compliance' => $compliance,
                'presented_as' => $protocol_as,
                'add_info' => !empty($addInfoResult) ? $addInfoResult : '-',
                'contact' => $companyInformation['RQ_NAME'],
                'phone' => $companyInformation['RQ_PHONE'],
                'mail' => $companyInformation['RQ_EMAIL'],
                'oIspit' => $materialsString ? $materialsString : '-',
                'location' => $currentLocation,
                'threeOne' => $threeArray[0],
                'threeTwo' => $threeArray[1],
                'threeThree' => $threeArray[2],
                'threeFour' => $threeArray[3],
                'fourOne' => $fourArray[0],
                'fourTwo' => $fourArray[1],
                'fourThree' => $fourArray[2],
                'normativeGost' => $normativeGost,
                'normativeSTO' => $normativeSTO,
                'fiveOne' => $fiveArray[0],
                'fiveTwo' => $fiveArray[1],
                'sixOne' => $sixArray[0],
                'sixTwo' => $sixArray[1],
                'sewenTwo' => $sevenArray[1],
                'sewenThree' => $sevenArray[2],
                'sewenFour' => $sevenArray[3],
                'reqInf' => $reqInfo,
                'icProbe' => $dealInformation['probes_to_ic'] ? $dealInformation['probes_to_ic'] : '-',
                'icAddServices' => $dealInformation['additional_services'] ? $dealInformation['additional_services'] : '-',
                'dayStart' => $dayStart ? $dayStart : '__',
                'monthStart' => $monthStart ? $monthStart : '__',
                'yearStart' => $yearStart ? $yearStart : '__',
                'daysCount' => $current_day ? $current_day : '__'
            ];
        }

        $TZInformation['sign_verify'] = $dealInformation['TYPE_ID'] == 'COMPLEX' ? 'Шишкина А.С.' : 'Габдрахманова А. А.';

        $arrGost = $gostModel->getGostMaterialByDealID($dealID);


        $this->createTechnicalSpecificationDocument($TZInformation, $arrGost, $dealID, $dealInformation);
    }

    /**
     * Подготовка данных для приложения к договору
     * @param $dealID
     */
    public function invoiceOfferGenerator($dealID)
    {
        $companyModel = new Company();
        $requestModel = new Request();
        $historyModel = new History();
        $userModel = new User();
        $gostModel = new Gost();
        $orderModel = new Order();
        $requirementModel = new Requirement();

        $companyInformation = $companyModel->getRequisiteByDealId($dealID);

        $dealInformation = $requestModel->getTzByDealId($dealID);
        $ndsRate = $this->getNdsPercent($dealInformation);
        $ndsRateMultiplier = $ndsRate / 100;
        $ndsMultiplier = 1 + $ndsRateMultiplier;

        $TZ_ID = $dealInformation['ID'];

        $date = date('Y-m-d H:i:s');
        $dateTZ = date('d-m-Y_H-i-s', strtotime($date));

        $curdate = "СО_" . $TZ_ID . "_" . $dateTZ;
        $curdateEng = "СО_" . $TZ_ID . "_" . $dateTZ;

        $res_deals = $orderModel->getContractDealByDealId($dealID);

        // Изначально получаем ID существующего договора, если он есть.
        $id = (int)($res_deals['ID_CONTRACT'] ?? 0);
        $res_dogovor = null;

        if ($id > 0) {
            $res_dogovor = $this->DB->Query(
                "SELECT * FROM `DOGOVOR` WHERE `ID` = " . $id
            )->Fetch();
        }

        $this->DB->Query("UPDATE ba_tz SET not_need_send2 = 1 WHERE ID = " . (int)$TZ_ID);

        if (!empty($res_dogovor['ID'])) {
            $numberAcc = explode('/', $res_dogovor['NUMBER'])[0];
            $this->DB->Query(
                "UPDATE `DOGOVOR` SET `ACTUAL_VER` = '{$curdateEng}' WHERE `TZ_ID` = " . (int)$TZ_ID
            );

            $numberAcc = $orderModel->getCurrentAccountNumber();

            $dataInv = [
                'DATE' => $this->quoteStr($date),
                'TZ_ID' => $TZ_ID,
                'ACTUAL_VER' => $this->quoteStr($curdateEng),
                'NUMBER' => $this->quoteStr($numberAcc),
            ];

            $this->DB->Insert('INVOICE', $dataInv);

            $ba_tz = [
                'ACCOUNT' => $numberAcc,
            ];

            $this->DB->Update('ba_tz', $ba_tz, "where ID_Z = {$dealID}");

            $str_type = 'Обновление Счета-оферты';
        } else {
            $curYear = date('y');
            $number = $orderModel->getCurrentNumberInvoiceOffer(date("Y")) . '/' . $curYear;
            $numberAcc = $orderModel->getCurrentAccountNumber();
            $curdate = "СО_{$number}_{$dateTZ}";

            $data = [
                'DATE' => $this->quoteStr($date),
                'TZ_ID' => $TZ_ID,
                'CLIENT_ID' => $companyInformation['ID'],
                'ACTUAL_VER' => $this->quoteStr($curdateEng),
                'CONTRACT_TYPE' => $this->quoteStr('Счет-оферта'),
                'NUMBER' => $this->quoteStr($number),
                'DEAL_ID' => $dealID,
                'type_id' => 2,
                'dogovor_type_id' => 2,
            ];

            $dataInv = [
                'DATE' => $this->quoteStr($date),
                'TZ_ID' => $TZ_ID,
                'ACTUAL_VER' => $this->quoteStr($curdateEng),
                'NUMBER' => $this->quoteStr($numberAcc),
            ];

            $id = $this->DB->Insert('DOGOVOR', $data);

            $dataOfferInvoice = [
                'dogovor_id' => $id,
                'client_id' => $companyInformation['ID'],
            ];

            $this->DB->Insert('InvoiceOffer', $dataOfferInvoice);
            $this->DB->Insert('INVOICE', $dataInv);

            $str_type = 'Формирование Счета-Оферты';
            $invoice = "Счет-оферта №{$number} от " . StringHelper::dateRu($date);

            $ba_tz = [
                'DOGOVOR_NUM' => $id,
                'DOGOVOR_TABLE' => $this->quoteStr($invoice),
                'ACCOUNT' => $numberAcc,
            ];

            $this->DB->Update('ba_tz', $ba_tz, "where ID_Z = {$dealID}");

            $orderModel->setContractToRequest($dealID, $id);
        }

        // ВАЖНО: перечитываем договор по актуальному ID.
        // Это работает и для существующего договора, и для только что созданного.
        $res_dogovor = null;
        if (!empty($id)) {
            $res_dogovor = $this->DB->Query(
                "SELECT * FROM `DOGOVOR` WHERE `ID` = " . (int)$id
            )->Fetch();
        }

        // Работа с 1С
        $iin_user_1c = !empty($companyInformation['RQ_INN']) ? $companyInformation['RQ_INN'] : '';
        $company_title = !empty($companyInformation['NAME']) ? $companyInformation['NAME'] : '';

        $number_dogovor_1c = !empty($res_dogovor['NUMBER'])
            ? 'Cчет-оферта ' . $res_dogovor['NUMBER']
            : '';

        $date_dogovor_1c = !empty($res_dogovor['DATE'])
            ? date("d.m.Y", strtotime($res_dogovor['DATE']))
            : '';

        $kpp_1c = !empty($companyInformation['RQ_KPP']) ? $companyInformation['RQ_KPP'] : '';

        $price_account_1c = $dealInformation['price_discount'];
        $nds_1c = '';
        if ($ndsRate > 0) {
            $nds_1c = (string)$ndsRate;
        }

        $arr_data_1c = [
            "fl" => 0,
            "number" => $numberAcc,
            "date" => date('d.m.Y', strtotime($date)),
            "inn" => $iin_user_1c,
            "summ" => $price_account_1c,
            "stavka_nds" => $nds_1c,
            "title" => $company_title,
            "n_dogovor" => $number_dogovor_1c,
            "d_dogovor" => $date_dogovor_1c,
            "kpp" => $kpp_1c,
        ];

        $res_select_requests_for_1c = $this->DB->Query(
            "SELECT * FROM `REQUESTS_FOR_1C` WHERE `ID` = 1"
        )->Fetch();

        if (!empty($res_select_requests_for_1c['REQ'])) {
            $arrReq = unserialize($res_select_requests_for_1c['REQ']);

            $check_true = 1;
            if (isset($arrReq['requests'])) {
                foreach ($arrReq['requests'] as $key_request => $val_request) {
                    if (!empty($val_request['number']) && (string)$numberAcc === (string)$val_request['number']) {
                        $check_true = 0;
                    }
                }
            }

            if (
                isset($arrReq['requests']) &&
                !empty($check_true) &&
                $check_true == 1 &&
                !empty($number_dogovor_1c)
            ) {
                array_push($arrReq['requests'], $arr_data_1c);
                $this->DB->Query(
                    "UPDATE `REQUESTS_FOR_1C` SET `REQ`='" . $this->DB->ForSql(serialize($arrReq)) . "' WHERE `ID` = 1"
                );
            }
        } else {
            $arrReq['requests'] = [];

            if (!empty($number_dogovor_1c)) {
                array_push($arrReq['requests'], $arr_data_1c);
                $this->DB->Query(
                    "UPDATE `REQUESTS_FOR_1C` SET `REQ`='" . $this->DB->ForSql(serialize($arrReq)) . "' WHERE `ID` = 1"
                );
            }
        }

        // Работа с 1С. Конец

        $currentUser = $userModel->getCurrentUser();

        $history = [
            'DATE' => $date,
            'ASSIGNED' => $currentUser['NAME'] . ' ' . $currentUser['LAST_NAME'],
            'TZ_ID' => $TZ_ID,
            'USER_ID' => $currentUser['ID'],
            'TYPE' => $str_type,
            'REQUEST' => $dealInformation['REQUEST_TITLE'],
        ];

        $historyModel->addHistory($history);

        $str_num_request = !empty($dealInformation['REQUEST_TITLE'])
            ? explode(' ', $dealInformation['REQUEST_TITLE'])[1]
            : '';

        $res_tz = $this->DB->Query(
            "SELECT * FROM `DOGOVOR` WHERE `TZ_ID` = " . (int)$TZ_ID
        )->Fetch();

        $dogovor_num = $orderModel->getOrderInvoiceByDealId($dealID, $TZ_ID);

        $actProbe = $requirementModel->getActBase($dealID);

        $placeProbe = !empty($actProbe['PLACE_PROBE']) ? trim($actProbe['PLACE_PROBE']) . ';' : '-';
        $dateProbe = !empty($actProbe['DATE_PROBE'])
            ? date('d.m.Y', strtotime($actProbe['DATE_PROBE']))
            : '';

        $placeDateStr = "{$placeProbe} {$dateProbe}";

        if ($dealInformation['DAY_TO_TEST']) {
            $cur = date('d.m.Y'); // текущая дата

            switch ($dealInformation['type_of_day']) {
                case 'day':
                    $typeDay = StringHelper::num_word(
                        $dealInformation['DAY_TO_TEST'],
                        'календарный день',
                        'календарных дня',
                        'календарных дней'
                    );
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;

                case 'work_day':
                    $typeDay = StringHelper::num_word(
                        $dealInformation['DAY_TO_TEST'],
                        'рабочий день',
                        'рабочих дня',
                        'рабочих дней'
                    );
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;

                case 'month':
                    $typeDay = StringHelper::num_word(
                        $dealInformation['DAY_TO_TEST'],
                        'месяц',
                        'месяца',
                        'месяцев'
                    );
                    $current_day = 'составляет ' . $dealInformation['DAY_TO_TEST'] . ' ' . $typeDay;
                    break;

                case 'custom':
                    $typeDay = 'до ' . date('d.m.Y', strtotime($dealInformation['DAY_TO_TEST']));
                    $current_day = $typeDay;
                    break;

                default:
                    $typeDay = '';
                    $current_day = '';
                    break;
            }

            $day_to_test_text = "Срок проведения испытаний " . $current_day . " с момента поступления проб (образцов) в ИЦ, подписания договора, технической заявки и соблюдения условий оплаты по Договору.";
            $day_to_test_note = 'Срок проведения испытаний является ориентировочным и может быть скорректирован по согласованию сторон.';
        } else {
            $current_day = '';
            $day_to_test_text = '';
            $day_to_test_note = '';
        }

        $price_nds = $dealInformation['price_discount'];
        if ($ndsRate > 0) {
            $price_nds *= $ndsMultiplier;
        }

        $str = StringHelper::num2str($price_nds);

        $first = mb_substr($str, 0, 1, 'UTF-8'); // первая буква
        $last = mb_substr($str, 1); // все кроме первой буквы
        $first = mb_strtoupper($first, 'UTF-8');
        $last = mb_strtolower($last, 'UTF-8');
        $name1 = $first . $last;

        $stringSum = '';
        if ($ndsRate > 0) {
            $stringSum = ucfirst(StringHelper::num2str($dealInformation['price_discount'] * $ndsMultiplier));
        } else {
            $stringSum = StringHelper::num2str($dealInformation['price_discount']);
        }

        $strSumArr = explode(' ', $stringSum);
        $rubIndex = 999999;

        $strEnd = '';
        $strStart = '';

        foreach ($strSumArr as $key => $value) {
            if ($value == 'рублей' || $value == 'рубля' || $value == 'рубль') {
                $rubIndex = $key;
                $strEnd .= $value;
            }

            if ($key > $rubIndex) {
                $strEnd .= ' ' . $value;
            }

            if ($key < $rubIndex) {
                $strStart .= ' ' . $value;
            }
        }

        $strStart = substr($strStart, 1);

        $currentDate = date("Y-m-d H:i:s");
        $this->DB->Query(
            "UPDATE DOGOVOR SET DATE = '{$currentDate}' WHERE ID = '{$dealInformation['DOGOVOR_NUM']}'"
        );

        if ($ndsRate > 0) {
            $end_sum = number_format($dealInformation['price_discount'] * $ndsMultiplier, 2, ',', ' ');
            $nds_t = $ndsRate . '%';
        } else {
            $end_sum = number_format($dealInformation['price_discount'], 2, ',', ' ');
            $nds_t = '';
        }

        $TZInformation = [
            'id' => $id,
            'tz_id' => $TZ_ID,
            'order_id' => $res_tz['ID'],
            'num_request' => !empty($str_num_request) ? $str_num_request : '',
            'nDogovor' => $dogovor_num,
            'nZakazchik' => preg_replace('/"([^"]*)"/', '«$1»', $companyInformation['NAME']),
            'innZakazchik' => $companyInformation['RQ_INN'],
            'ogrnZakazchik' => $companyInformation['RQ_OGRN'],
            'aZakazchik' => $companyInformation['RQ_ACCOUNTANT'],
            'Phone' => 'тел: ' . $companyInformation['RQ_PHONE'],
            'Email' => 'E-mail: ' . $companyInformation['RQ_FIRST_NAME'],
            'oStroit' => $dealInformation['OBJECT'],
            'dTest' => $current_day,
            'dStart' => date('d.m.Y', strtotime($dealInformation['day_start'])),
            'DAY_TO_TEST_TEXT' => $day_to_test_text,
            'DAY_TO_TEST_NOTE' => $day_to_test_note,
            'dProbe' => ($dealInformation['DATE_ACT'] ? date("d.m.Y", strtotime($dealInformation['DATE_ACT'])) : '-'),
            'date' => $res_tz['DATE'],
            'curDate' => $curdate,
            'curDateEn' => $curdateEng,
            'SUM' => number_format($dealInformation['price_discount'], 2, ',', ' '),
            'SUMr' => $dealInformation['price_ru'],
            'nds' => ($ndsRate > 0),
            'NDS_TYPE' => $nds_t,
            'NUM_REQUEST' => !empty($str_num_request) ? 'ПО ЗАЯВКЕ ' . $str_num_request : '',
            'CLIENT_NAME' => $companyInformation['NAME'],
            'COMMENT_TZ' => !empty($dealInformation['COMMENT_TZ']) ? $dealInformation['COMMENT_TZ'] : '',
            'mestoSboraProbe' => $placeDateStr,
            'SumAllWord' => $name1,
            'end_sum' => $end_sum,
            'str_sum_start' => StringHelper::mb_strtoupper_first($strStart),
            'str_sum_end' => $strEnd,
        ];

        if ($ndsRate > 0) {
            $nds_amount = $dealInformation['price_discount'] * $ndsRateMultiplier;
        } else {
            $nds_amount = 0;
        }

        $TZInformation['NDS'] = number_format($nds_amount, 2, ',', ' ');

        if ($ndsRate > 0) {
            $sum_with_nds = $dealInformation['price_discount'] * $ndsMultiplier;
        } else {
            $sum_with_nds = $dealInformation['price_discount'];
        }

        // Request::getTzByDealId() formats PRICE as a string like "1234,56 руб.".
        // PHP 8 requires number_format() to receive int|float, so normalize the
        // Russian decimal separator and remove the currency suffix first.
        $priceValue = (string)($dealInformation['PRICE'] ?? '0');
        $priceValue = str_replace(['руб.', ' ', "\xC2\xA0"], '', trim($priceValue));
        $priceValue = str_replace(',', '.', $priceValue);
        $priceValue = is_numeric($priceValue) ? (float)$priceValue : 0.0;
        $dealInformation['PRICE'] = number_format($priceValue, 2, ',', ' ');
        $TZInformation['SUM_NDS'] = number_format($sum_with_nds, 2, ',', ' ');
        $TZInformation['RES_SUM'] = $TZInformation['SUM_NDS'];
        $TZInformation['NDS_TYPE'] = $nds_t;

        $priceRows = [
            ['Итого', $dealInformation['PRICE'], false],
            ['НДС ' . $ndsRate . '%', $TZInformation['NDS'], false],
        ];

        // Не выводим строку скидки, если её значение равно нулю.
        $discountPercent = (float)str_replace(',', '.', (string)($dealInformation['DISCOUNT'] ?? 0));
        if ($discountPercent > 0) {
            $priceRows[] = [
                "Итого с учетом скидки {$dealInformation['DISCOUNT']} %",
                number_format((float)($dealInformation['price_discount'] ?? 0), 2, ',', ' '),
                false,
            ];
        }

        $priceRows[] = [
            ($ndsRate > 0 ? 'Всего к оплате с НДС ' . $ndsRate . '%' : 'Всего к оплате'),
            $TZInformation['SUM_NDS'],
            true,
        ];

        // Таблица будет создана по ширине фактического Word-шаблона.
        $arrGost = $gostModel->getGostMaterialByDealID($dealID);

        $this->invoiceOfferDocument($TZInformation, $arrGost, $dealID, $dealInformation, $priceRows);
    }

    /**
     * Подготовка данных для счета
     * @param $dealID
     */
    public function invoiceGenerator($dealID)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(300);
        $companyModel = new Company();
        $requestModel = new Request();
        $historyModel = new History();
        $userModel = new User();
        $gostModel = new Gost();
        $orderModel = new Order();

        $invNum = $this->DB->Query("SELECT MAX(NUMBER) as num FROM INVOICE WHERE `DATE` >= '2026-01-01' LIMIT 1")->Fetch()['num'] + 1;

        $companyInformation = $companyModel->getRequisiteByDealId($dealID);

        $dealInformation = $requestModel->getTzByDealId($dealID);
        $ndsRate = $this->getNdsPercent($dealInformation);
        $ndsRateMultiplier = $ndsRate / 100;
        $ndsMultiplier = 1 + $ndsRateMultiplier;

        $TZ_ID = $dealInformation['ID'];

        $res_deals = $orderModel->getContractDealByDealId($dealID);

        $id = $res_deals['ID_CONTRACT'];

        //        $numberAcc = $requestModel->getNextInvoiceNumber();

        $arrGost = $gostModel->getGostMaterialByDealID($dealID);

        $res_acc = $this->DB->Query("SELECT * FROM `INVOICE` WHERE `TZ_ID`=" . $TZ_ID)->Fetch();

        $date = date('Y-m-d H:i:s');

        $dateAcc = date('d-m-Y_H-i-s', strtotime($date));

        $curdate = '';
        $curdateEng = '';

        if ($res_acc) {
            $curdate = "Счет_" . $invNum . '_' . $dateAcc;

            $curdateEng = "Account_" . $invNum . '_' . $dateAcc;
            //$accountNum = $resInv['ID'];
        }
        $str_type = '';

        if ($res_acc) {

            $res_acc = $this->DB->Query("UPDATE `INVOICE` SET `ACTUAL_VER` ='" . $curdate . "', `DATE` = NOW() WHERE `TZ_ID`=" . $TZ_ID);
            $str_type = 'Обновление счета';
        } else {

            $res_acc = $this->DB->Query("INSERT INTO `INVOICE` (`DATE`, `TZ_ID`) VALUES (NOW(), " . $TZ_ID . ")");
            $str_type = 'Формирование счета';

            $result_select_invoice = $this->DB->Query("SELECT * FROM `INVOICE` ORDER BY ID DESC LIMIT 1")->Fetch();
            $invNumber = (int)$result_select_invoice['ID'] - 2450;
            if (date("Y", strtotime($result_select_invoice['DATE'])) == '2020') $invNumber = (int)$result_select_invoice['ID'];

            $id_invoice = !empty($result_select_invoice['ID']) ? $invNum : '';

            $curdate = "Счет_" . $id_invoice . '_' . $dateAcc;
            $curdateEng = "Account_" . $id_invoice . '_' . $dateAcc;

            $idInvoice = !empty($result_select_invoice['ID']) ? (int)$result_select_invoice['ID'] : '';

            if (!empty($idInvoice)) {

                $this->DB->Query("UPDATE `INVOICE` SET `ACTUAL_VER` ='" . $curdate . "' WHERE `ID`=" . $idInvoice);
            }
        }

        //работа с 1С

        $iin_user_1c = !empty($companyInformation['RQ_INN']) ? $companyInformation['RQ_INN'] : '';

        $company_title = !empty($companyInformation['NAME']) ? $companyInformation['NAME'] : '';

        $res_gogovor = $this->DB->Query("SELECT * FROM `DOGOVOR` WHERE `ID`= {$id}")->Fetch();

        $number_dogovor_1c = !empty($res_gogovor['NUMBER']) ? $res_gogovor['NUMBER'] : '';

        $date_dogovor_1c = !empty($res_gogovor['DATE']) ? date("d.m.Y", strtotime($res_gogovor['DATE'])) : '';

        $kpp_1c = !empty($companyInformation['RQ_KPP']) ? $companyInformation['RQ_KPP'] : '';

        $price_account_1c = $dealInformation['price_discount'];

        $nds_1c = $ndsRate > 0 ? (string)$ndsRate : '';

        $resInv = $this->DB->Query("SELECT * FROM `INVOICE` WHERE `TZ_ID`=" . $TZ_ID)->Fetch();

        $nember_account_1c = (!empty($resInv['ID']) ?  $invNum : '');

        $date_account_1c = (!empty($resInv['DATE']) ?  date("d.m.Y", strtotime($resInv['DATE'])) : '');

        $arr_data_1c = [
            "fl" => 0,
            "number" => $nember_account_1c,
            "date" => $date_account_1c,
            "inn" => $iin_user_1c,
            "summ" => $price_account_1c,
            "stavka_nds" => $nds_1c,
            "title" => $company_title,
            "n_dogovor" => $number_dogovor_1c,
            "d_dogovor" => $date_dogovor_1c,
            "kpp" => $kpp_1c,
        ];

        $res_select_requests_for_1c = $this->DB->Query("SELECT * FROM `REQUESTS_FOR_1C` WHERE `ID` = 1")->Fetch();

        if (!empty($res_select_requests_for_1c['REQ'])) {
            $res2_select_requests_for_1c = $this->DB->Query("SELECT * FROM `REQUESTS_FOR_1C` WHERE `ID` = 1")->Fetch();
            $arrReq = !empty($res2_select_requests_for_1c['REQ']) ? unserialize($res2_select_requests_for_1c['REQ']) : '';

            $check_true = 1;
            if (isset($arrReq['requests'])) {
                foreach ($arrReq['requests'] as $key_request => $val_request) {

                    if (!empty($val_request['number']) && $nember_account_1c == $val_request['number']) {
                        $check_true = 0;
                    }
                }
            }

            if (isset($arrReq['requests']) && !empty($check_true) && $check_true == 1 && !empty($nember_account_1c)) {

                array_push($arrReq['requests'], $arr_data_1c);

                $res2_update_requests_for_1c = $this->DB->Query("UPDATE `REQUESTS_FOR_1C` SET `REQ`='" . $this->DB->ForSql(serialize($arrReq)) . "' WHERE `ID` = 1");
            }
        } else {
            $arrReq['requests'] = [];

            if (!empty($nember_account_1c)) {
                array_push($arrReq['requests'], $arr_data_1c);

                $res_update_requests_for_1c = $this->DB->Query("UPDATE `REQUESTS_FOR_1C` SET `REQ`='" . $this->DB->ForSql(serialize($arrReq)) . "' WHERE `ID` = 1");
            }
        }

        //работа с 1С. Конец

        $this->DB->Query("UPDATE `ba_tz` SET `ACCOUNT` = " . (int)$nember_account_1c . " WHERE `ID`=" . (int)$TZ_ID);

        $this->DB->Query("UPDATE `INVOICE` SET `NUMBER` = " . (int)$nember_account_1c . " WHERE `TZ_ID`=" . (int)$TZ_ID);

        $currentUser = $userModel->getCurrentUser();

        $history = [
            'DATE' => $date,
            'ASSIGNED' => $currentUser['NAME'] . ' ' . $currentUser['LAST_NAME'],
            'TZ_ID' => $TZ_ID,
            'USER_ID' => $currentUser['ID'],
            'TYPE' => $str_type,
            'REQUEST' => $dealInformation['REQUEST_TITLE'],
        ];

        $historyModel->addHistory($history);

        $price_nds = $dealInformation['price_discount'] * $ndsMultiplier;

        $price_discount = $dealInformation['price_discount'];

        $resCount = count($arrGost);
        if ($ndsRate > 0) {
            $sum_for_format = $price_discount * $ndsMultiplier;
        } else {
            $sum_for_format = $price_discount;
        }

        $resSum = number_format($sum_for_format, 2, ',', ' ');

        // Расчет суммы для преобразования в строку
        if ($ndsRate > 0) {
            $sum_for_string = $dealInformation['price_discount'] * $ndsMultiplier;
            $stringSum = ucfirst(StringHelper::num2str($sum_for_string));
        } else {
            $stringSum = StringHelper::num2str($dealInformation['price_discount']);
        }

        $strSumArr = explode(' ', $stringSum);

        $strEnd = '';

        foreach ($strSumArr as $key => $value) {
            if ($value == 'рублей' || $value == 'рубля' || $value == 'рубль') {
                $strEnd .= $value;
            }
        }

        if ($ndsRate > 0) {
            $nds_amount = $price_discount * $ndsRateMultiplier;
            $sum_with_nds = $price_discount * $ndsMultiplier;
            $nds_t = $ndsRate . '%';
        } else {
            $nds_amount = 0;
            $sum_with_nds = $price_discount;
            $nds_t = '';
        }


        $priceRows = [];

        // Итого
        $priceRows[] = [
            'Итого',
            number_format((float)($dealInformation['PRICE_FL'] ?? $dealInformation['price_discount'] ?? 0), 2, ',', ' '),
            false,
        ];

        // Сумма со скидкой
        if ((float) str_replace(',', '.', (string)($dealInformation['DISCOUNT'] ?? 0)) > 0) {
            $discountedPrice = (float) str_replace(
                ',',
                '.',
                preg_replace(
                    '/[^\d,.-]/u',
                    '',
                    (string)$dealInformation['price_ru']
                )
            );

            $priceRows[] = [
                "Итого с учетом скидки {$dealInformation['DISCOUNT']} %",
                number_format($discountedPrice, 2, ',', ' '),
                false,
            ];
        }

        // НДС
        if ($ndsRate > 0) {
            $priceRows[] = [
                'НДС ' . $ndsRate . '%',
                number_format((float)$nds_amount, 2, ',', ' '),
                false,
            ];
        }

        // Всего к оплате
        if ($ndsRate > 0) {
            $totalLabel = 'Всего к оплате с НДС ' . $ndsRate . '%';
            $totalValue = (float)$sum_with_nds;
        } else {
            $totalLabel = 'Всего к оплате';
            $totalValue = !empty($dealInformation['DISCOUNT'])
                ? $discountedPrice
                : (float)$dealInformation['PRICE'];
        }

        $priceRows[] = [
            $totalLabel,
            number_format($totalValue, 2, ',', ' '),
            true,
        ];

        $TZInformation = [
            'NUM_ACC' => $invNum,
            'NDS_TYPE' => $nds_t,
            'DATE_ACC' => date("d.m.Y", strtotime($resInv['DATE'])),
            'nZakazchik' => preg_replace('/"([^"]*)"/', '«$1»', str_replace('&quot;', '"', $dealInformation['COMPANY_TITLE'])),
            'innZakazchik' => $companyInformation['RQ_INN'],
            'ogrnZakazchik' => $companyInformation['RQ_OGRN'],
            'aZakazchik' => $companyInformation['RQ_ACCOUNTANT'],
            'nRequest' => (!empty($deal['TITLE']) ? ' Заявка ' . $deal['TITLE'] : ''),
            //'Sum' => number_format($price_discount, 2, ',', ' '),
            //'Nds' => $ndss,
            //'Sum_nds' => number_format($sum_with_nds, 2, ',', ' '),
            //'price_t' => $price_t,
            'countName' => "Всего наименований {$resCount}, на сумму {$resSum} {$strEnd}",
            'SumAllWord' => StringHelper::mb_strtoupper_first(StringHelper::num2str($sum_with_nds))
        ];

        $TZInformation['curdate'] = $curdate;
        $TZInformation['curdateEng'] = $curdateEng;
        $TZInformation['invNum'] = $invNum;

        $this->invoiceDocument($TZInformation, $arrGost, $dealID, $dealInformation, $priceRows);
    }

    public function invoiceDocument($tz, $arrGost, $dealID, $dealInfo, $priceTable = null)
    {
        $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/Account_updated.docx';
        $template_doc2 = $_SERVER["DOCUMENT_ROOT"] . '/Account_updated2.docx';

        $t = 1;

        $ndsRate = $this->getNdsPercent($dealInfo);
        $ndsRateMultiplier = $ndsRate / 100;
        $ndsMultiplier = 1 + $ndsRateMultiplier;
        $hasNds = $ndsRate > 0;
        $nds_t = $hasNds ? $ndsRate . '%' : '';
        $nds_p = $ndsMultiplier;
        $arrGost = $this->normalizeGostNumericRows($arrGost);
        foreach ($arrGost as $key => $val) {
            if ($dealInfo['group_type'] == 1 || !$dealInfo['group_type']) {
                if (strpos($val['material_name'], 'Песок') !== false || strpos($val['material_name'], 'Щебень') !== false) {
                    $result[$val['material_id']]['material_name'] = $val['original_material_name'];
                } else {
                    $result[$val['material_id']]['material_name'] = $val['material_name'];
                }
                $result[$val['material_id']]['material_id'] = $val['material_id'];
                $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];

                if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['material_id']]['gosts'] ?? [])) {
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Obiem'] += $val['amount'];
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Sum'] += $val['sum_numeric'];
                    $t -= $val['amount'];
                } else {
                    if ($hasNds) {
                        $nds_value = number_format($val['price_numeric'] * $ndsRateMultiplier, 2, ',', ' ');
                        $sum_nds = number_format($val['price_numeric'] * $ndsMultiplier, 2, ',', ' ');
                        $end_sum = number_format($val['price_numeric'] * $val['amount'] * $ndsMultiplier, 2, ',', ' ');
                    } else {
                        $nds_value = '--';
                        $sum_nds = '--';
                        $end_sum = number_format($val['price_numeric'] * $val['amount'], 2, ',', '');
                    }
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                        'Specification' => $val['method_name'] . " " . $val['gost_name'],
                        'Price' => $val['price'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'Sum' => $val['sum_numeric'],
                        'Obiem' => $val['amount'],
                        'NUM' => $t,
                        'Nds' => $nds_value,
                        'SumNds' => $sum_nds,
                        'EndSum' => $end_sum
                    ];
                }

                $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 2) {
                $result[$val['name_for_protocol']]['material_name'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol']]['material_id'] = $val['material_id'];
                $result[$val['name_for_protocol']]['nfp'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol']]['is_only_name_for_protocol'] = 1;

                if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['name_for_protocol']]['gosts'] ?? [])) {
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price']]['Obiem'] += $val['amount'];
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price']]['Sum'] += $val['sum_numeric'];
                    $t -= $val['amount'];
                } else {
                    if ($hasNds) {
                        $nds_value = number_format($val['price_numeric'] * $ndsRateMultiplier, 2, ',', ' ');
                        $sum_nds = number_format($val['price_numeric'] * $ndsMultiplier, 2, ',', ' ');
                        $end_sum = number_format($val['price_numeric'] * $val['amount'] * $ndsMultiplier, 2, ',', ' ');
                    } else {
                        $nds_value = '--';
                        $sum_nds = '--';
                        $end_sum = number_format($val['price_numeric'] * $val['amount'], 2, ',', '');
                    }
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                        'Specification' => $val['method_name'] . " " . $val['gost_name'],
                        'Price' => $val['price'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'Sum' => $val['sum_numeric'],
                        'Obiem' => $val['amount'],
                        'NUM' => $t,
                        'Nds' => $nds_value,
                        'SumNds' => $sum_nds,
                        'EndSum' => $end_sum
                    ];
                }

                $result[$val['name_for_protocol']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 3) {
                $result[$val['name_for_protocol'] . $val['material_id']]['material_name'] = $val['material_name'] . " ({$val['name_for_protocol']})";
                $result[$val['name_for_protocol'] . $val['material_id']]['material_id'] = $val['material_id'];
                $result[$val['name_for_protocol'] . $val['material_id']]['nfp'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = 1;

                if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['name_for_protocol'] . $val['material_id']]['gosts'] ?? [])) {
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Obiem'] += $val['amount'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Sum'] += $val['sum_numeric'];
                    $t -= $val['amount'];
                } else {
                    if ($hasNds) {
                        $nds_value = number_format($val['price_numeric'] * $ndsRateMultiplier, 2, ',', ' ');
                        $sum_nds = number_format($val['price_numeric'] * $ndsMultiplier, 2, ',', ' ');
                        $end_sum = number_format($val['price_numeric'] * $val['amount'] * $ndsMultiplier, 2, ',', ' ');
                    } else {
                        $nds_value = '--';
                        $sum_nds = '--';
                        $end_sum = number_format($val['price_numeric'] * $val['amount'], 2, ',', '');
                    }
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                        'Specification' => $val['method_name'] . " " . $val['gost_name'],
                        'Price' => $val['price'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'Sum' => $val['sum_numeric'],
                        'Obiem' => $val['amount'],
                        'NUM' => $t,
                        'Nds' => $nds_value,
                        'SumNds' => $sum_nds,
                        'EndSum' => $end_sum
                    ];
                }

                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 4) {
                if (!$val['group_id']) {
                    $result[$val['material_id']]['material_name'] = $val['material_name'];
                    $result[$val['material_id']]['material_id'] = $val['material_id'];
                    $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['material_id']]['gosts'] ?? [])) {
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Obiem'] += $val['amount'];
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Sum'] += $val['sum_numeric'];
                        $t -= $val['amount'];
                    } else {
                        if ($hasNds) {
                            $nds_value = number_format($val['price_numeric'] * $ndsRateMultiplier, 2, ',', ' ');
                            $sum_nds = number_format($val['price_numeric'] * $ndsMultiplier, 2, ',', ' ');
                            $end_sum = number_format($val['price_numeric'] * $val['amount'] * $ndsMultiplier, 2, ',', ' ');
                        } else {
                            $nds_value = '--';
                            $sum_nds = '--';
                            $end_sum = number_format($val['price_numeric'] * $val['amount'], 2, ',', '');
                        }
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                            'Specification' => $val['method_name'] . " " . $val['gost_name'],
                            'Price' => $val['price'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'Sum' => $val['sum_numeric'],
                            'Obiem' => $val['amount'],
                            'NUM' => $t,
                            'Nds' => $nds_value,
                            'SumNds' => $sum_nds,
                            'EndSum' => $end_sum
                        ];
                    }

                    $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                } else {
                    $result[$val['group_id']]['material_name'] = $val['material_name']; //  . " ({$val['group']})"
                    $result[$val['group_id']]['material_id'] = $val['material_id'];
                    $result[$val['group_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['group_id']]['group'] = $val['group_id'];
                    $result[$val['group_id']]['group_name'] = $val['group'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['group_id']]['gosts'] ?? [])) {
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Obiem'] += $val['amount'];
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Sum'] += $val['sum_numeric'];
                        $t -= $val['amount'];
                    } else {
                        if ($hasNds) {
                            $nds_value = number_format($val['price_numeric'] * $ndsRateMultiplier, 2, ',', ' ');
                            $sum_nds = number_format($val['price_numeric'] * $ndsMultiplier, 2, ',', ' ');
                            $end_sum = number_format($val['price_numeric'] * $val['amount'] * $ndsMultiplier, 2, ',', ' ');
                        } else {
                            $nds_value = '--';
                            $sum_nds = '--';
                            $end_sum = number_format($val['price_numeric'] * $val['amount'], 2, ',', '');
                        }
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                            'Specification' => $val['method_name'] . " " . $val['gost_name'],
                            'Price' => $val['price'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'Sum' => $val['sum_numeric'],
                            'Obiem' => $val['amount'],
                            'NUM' => $t,
                            'Nds' => $nds_value,
                            'SumNds' => $sum_nds,
                            'EndSum' => $end_sum
                        ];
                    }

                    $result[$val['group_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                }
            } else {
                if (!$val['group_id']) {
                    $result[$val['name_for_protocol'] . $val['material_id']]['material_name'] = $val['material_name'] . ($val['name_for_protocol'] ? " ({$val['name_for_protocol']})" : "");
                    $result[$val['name_for_protocol'] . $val['material_id']]['material_id'] = $val['material_id'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = 1;

                    if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['name_for_protocol'] . $val['material_id']]['gosts'] ?? [])) {
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Obiem'] += $val['amount'];
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Sum'] += $val['sum_numeric'];
                        $t -= $val['amount'];
                    } else {
                        if ($hasNds) {
                            $nds_value = number_format($val['price_numeric'] * $ndsRateMultiplier, 2, ',', ' ');
                            $sum_nds = number_format($val['price_numeric'] * $ndsMultiplier, 2, ',', ' ');
                            $end_sum = number_format($val['price_numeric'] * $val['amount'] * $ndsMultiplier, 2, ',', ' ');
                        } else {
                            $nds_value = '--';
                            $sum_nds = '--';
                            $end_sum = number_format($val['price_numeric'] * $val['amount'], 2, ',', '');
                        }
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                            'Specification' => $val['method_name'] . " " . $val['gost_name'],
                            'Price' => $val['price'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'Sum' => $val['sum_numeric'],
                            'Obiem' => $val['amount'],
                            'NUM' => $t,
                            'Nds' => $nds_value,
                            'SumNds' => $sum_nds,
                            'EndSum' => $end_sum
                        ];
                    }

                    $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                } else {
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['material_name'] = $val['material_name'] . ($val['name_for_protocol'] ? " ({$val['name_for_protocol']})" : ""); //  . " ({$val['group']})"
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['material_id'] = $val['material_id'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['group'] = $val['group_id'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['group_name'] = $val['group'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'] ?? [])) {
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Obiem'] += $val['amount'];
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['Sum'] += $val['sum_numeric'];
                        $t -= $val['amount'];
                    } else {
                        if ($hasNds) {
                            $nds_value = number_format($val['price_numeric'] * $ndsRateMultiplier, 2, ',', ' ');
                            $sum_nds = number_format($val['price_numeric'] * $ndsMultiplier, 2, ',', ' ');
                            $end_sum = number_format($val['price_numeric'] * $val['amount'] * $ndsMultiplier, 2, ',', ' ');
                        } else {
                            $nds_value = '--';
                            $sum_nds = '--';
                            $end_sum = number_format($val['price_numeric'] * $val['amount'], 2, ',', '');
                        }
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                            'Specification' => $val['method_name'] . " " . $val['gost_name'],
                            'Price' => $val['price'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'Sum' => $val['sum_numeric'],
                            'Obiem' => $val['amount'],
                            'NUM' => $t,
                            'Nds' => $nds_value,
                            'SumNds' => $sum_nds,
                            'EndSum' => $end_sum
                        ];
                    }

                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                }
            }
            $countM[] = $val['method_id'];
            ++$t;
        }

        $phpWord = new \PhpOffice\PhpWord\PhpWord();

        $styleTable = array('borderSize' => 3, 'cellMarginLeft' => self::centimeterSizeToTwips(0.1), 'cellMarginRight' => 0, 'borderColor' => '000000', 'cellMarginTop' => self::centimeterSizeToTwips(0.2));
        $cellRowSpan = array('vMerge' => 'restart', 'valign' => 'center');
        $cellVerticalAlign = array('valign' => 'center');

        $cellHCentered = array('align' => 'center');
        $cellHLeft = array('align' => 'left');

        $section = $phpWord->addSection();

        $table = $section->addTable($styleTable);

        $table->addRow(null, array('tblHeader' => true));

        $table->addCell(self::percentToTwips(5, false), $cellRowSpan)->addText('№', array('size' => 9, 'bold' => true, 'name' => 'Arial'), $cellHCentered);
        $table->addCell(self::percentToTwips(33, false), $cellRowSpan)->addText('Товары (работы, услуги)', array('size' => 9, 'bold' => true, 'name' => 'Arial'), $cellHCentered);
        $table->addCell(self::percentToTwips(10, false), $cellRowSpan)->addText('Кол-во', array('size' => 9, 'bold' => true, 'name' => 'Arial'), $cellHCentered);
        $table->addCell(self::percentToTwips(7, false), $cellRowSpan)->addText('Ед. изм.', array('size' => 9, 'bold' => true, 'name' => 'Arial'), $cellHCentered);
        $table->addCell(self::percentToTwips(15, false), $cellRowSpan)->addText('Цена за пробу (образец), руб.', array('size' => 9, 'bold' => true, 'name' => 'Arial'), $cellHCentered);
        $table->addCell(self::percentToTwips(18, false), $cellRowSpan)->addText("Стоимость с НДС {$nds_t}, руб.", array('size' => 9, 'bold' => true, 'name' => 'Arial'), $cellHCentered);
        $table->addCell(self::percentToTwips(20, false), $cellRowSpan)->addText("Стоимость за испытание с НДС {$nds_t}, руб.", array('size' => 9, 'bold' => true, 'name' => 'Arial'), $cellHCentered);
        foreach ($result as $itemMater) {
            //$this->pre($result);
            $table->addRow(600);
            $table->addCell('auto', array('gridSpan' => 7, 'valign' => 'center'))->addText(strtoupper($itemMater['material_name']), array('size' => 10, 5, 'bold' => true), $cellHCentered);

            foreach ($itemMater['gosts'] as $k => $value) {
                $table->addRow();

                $table->addCell(null, $cellVerticalAlign)->addText($value['NUM'], array('size' => 9, 'name' => 'Arial'), $cellHCentered);
                $textCell = $table->addCell(null, $cellVerticalAlign);
                $this->addTextWithUnicodeIndices($textCell, $value['Specification'], array('size' => 9, 'name' => 'Arial'), $cellHLeft);
                $table->addCell(null, $cellVerticalAlign)->addText($value['Obiem'], array('size' => 9, 'name' => 'Arial'), $cellHCentered);
                $table->addCell(null, $cellVerticalAlign)->addText('--', array('size' => 9, 'name' => 'Arial'), $cellHCentered);
                $table->addCell(null, $cellVerticalAlign)->addText($value['Price'], array('size' => 9, 'name' => 'Arial'), $cellHCentered);
                $table->addCell(null, $cellVerticalAlign)->addText($value['SumNds'], array('size' => 9, 'name' => 'Arial'), $cellHCentered);
                $table->addCell(null, $cellVerticalAlign)->addText(number_format($value['Sum'] * $nds_p, 2, ',', ' '), array('size' => 9, 'name' => 'Arial'), $cellHCentered);
            }
        }
        $template = new \PhpOffice\PhpWord\TemplateProcessor($template_doc);
        $template2 = new \PhpOffice\PhpWord\TemplateProcessor($template_doc2);

        $interimPath = "interim_archive_acc/" . $dealID . "/" . $tz['curdateEng'] . "wrd.docx";
        $interimPath2 = "interim_archive_acc/" . $dealID . "/" . $tz['curdateEng'] . ".docx";
        $outputFile = $tz['curdate'] . ".pdf";
        $outputPath = "archive_acc/" . $dealID . "/";

        $fullPathDocx = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $interimPath2;
        $fullPathPDF = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $outputPath;

        $file = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $interimPath;
        $file2 = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $interimPath2;

        $newDirectory = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive_acc/" . $dealID;
        $newDirectory2 = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/interim_archive_acc/" . $dealID;

        if (!is_dir($newDirectory)) {
            mkdir($newDirectory, 0777, true);
        }

        if (!is_dir($newDirectory2)) {
            mkdir($newDirectory2, 0777, true);
        }

        $template->setValues($tz);
        $template2->setValues($tz);

        $template->setComplexBlock('table_result', $table);
        $template2->setComplexBlock('table_result', $table);

        if (is_array($priceTable)) {
            // У обоих шаблонов счета может отличаться ширина текстовой области.
            $template->setComplexBlock('price_t', $this->createPriceSummaryTable($priceTable, $template_doc));
            $template2->setComplexBlock('price_t', $this->createPriceSummaryTable($priceTable, $template_doc2));
        } elseif ($priceTable instanceof Table) {
            $template->setComplexBlock('price_t', $priceTable);
            $template2->setComplexBlock('price_t', $priceTable);
        }

        $template->saveAs($file);
        $template2->saveAs($file2);

        // Нормализуем Unicode-индексы до скачивания и PDF-конвертации.
        $this->normalizeUnicodeIndicesInDocx($file);
        $this->keepTableHeadersTogetherInDocx($file);
        $this->normalizeUnicodeIndicesInDocx($file2);
        $this->keepTableHeadersTogetherInDocx($file2);

        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment;filename="Счет № ' . $tz['invNum'] . ' от ' . date("d.m.Y") . '.docx"');
        readfile($file);
        $converter = new OfficeConverter($fullPathDocx, $fullPathPDF);
        $converter->convertTo($outputFile);
    }

    /**
     * Формирование таблицы phpword для Счет-оферты
     * @param $info
     * @param $arrGost
     * @throws \NcJoes\OfficeConverter\OfficeConverterException
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function invoiceOfferDocument($info, $arrGost, $dealId, $dealInfo, $priceTable = null)
    {
        $ndsRate = $this->getNdsPercent($dealInfo);
        $ndsRateMultiplier = $ndsRate / 100;
        $ndsMultiplier = 1 + $ndsRateMultiplier;
        $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/OfferInvoice.docx';

        $type = 'dog';
        $countM = [];
        $result = [];
        //        $this->pre($arrGost);
        $arrGost = $this->normalizeGostNumericRows($arrGost);
        foreach ($arrGost as $key => $val) {
            if ($dealInfo['group_type'] == 1 || !$dealInfo['group_type']) {
                $result[$val['material_id']]['material_name'] = $val['material_name'];
                $result[$val['material_id']]['material_id'] = $val['material_id'];
                $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];

                if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['material_id']]['gosts'] ?? [])) {
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['amount'] += $val['amount'];
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 2) {
                $result[$val['name_for_protocol']]['material_name'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol']]['material_id'] = $val['material_id'];
                $result[$val['name_for_protocol']]['nfp'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol']]['is_only_name_for_protocol'] = 1;

                if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['name_for_protocol']]['gosts'] ?? [])) {
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price']]['amount'] += $val['amount'];
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['name_for_protocol']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 3) {
                $result[$val['name_for_protocol'] . $val['material_id']]['material_name'] = $val['material_name'] . " ({$val['name_for_protocol']})";
                $result[$val['name_for_protocol'] . $val['material_id']]['material_id'] = $val['material_id'];
                $result[$val['name_for_protocol'] . $val['material_id']]['nfp'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = 1;

                if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['name_for_protocol'] . $val['material_id']]['gosts'] ?? [])) {
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['amount'] += $val['amount'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 4) {
                if (!$val['group_id']) {
                    $result[$val['material_id']]['material_name'] = $val['material_name'];
                    $result[$val['material_id']]['material_id'] = $val['material_id'];
                    $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['material_id']]['gosts'] ?? [])) {
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['amount'] += $val['amount'];
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                } else {
                    $result[$val['group_id']]['material_name'] = $val['material_name']; //  . " ({$val['group']})"
                    $result[$val['group_id']]['material_id'] = $val['material_id'];
                    $result[$val['group_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['group_id']]['group'] = $val['group_id'];
                    $result[$val['group_id']]['group_name'] = $val['group'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['group_id']]['gosts'] ?? [])) {
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['amount'] += $val['amount'];
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['group_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                }
            } else {
                // Группировка ID 5+: отдельная позиция для каждой комбинации
                // «маркировка + материал + группа». Не склеиваем значения простым
                // конкатенированием: разные комбинации могут дать одинаковый ключ.
                $marking = trim((string)($val['name_for_protocol'] ?? ''));
                $materialId = (string)($val['material_id'] ?? '');
                $groupId = !empty($val['group_id']) ? (string)$val['group_id'] : '';
                $resultKey = serialize([$marking, $materialId, $groupId]);

                $result[$resultKey]['material_name'] = trim((string)($val['material_name'] ?? ''));
                $result[$resultKey]['material_id'] = $val['material_id'] ?? '';
                $result[$resultKey]['nfp'] = $marking;
                $result[$resultKey]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'] ?? 0;

                if ($groupId !== '') {
                    $result[$resultKey]['group'] = $groupId;
                    $result[$resultKey]['group_name'] = $val['group'] ?? '';
                }

                $methodPriceKey = (string)($val['method_id'] ?? '') . '|' . (string)($val['price'] ?? '');
                if (array_key_exists($methodPriceKey, $result[$resultKey]['gosts'] ?? [])) {
                    $result[$resultKey]['gosts'][$methodPriceKey]['amount'] += $val['amount'];
                    $result[$resultKey]['gosts'][$methodPriceKey]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$resultKey]['gosts'][$methodPriceKey] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => !empty($val['tech_condition']) ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }
            }
            $countM[] = $val['method_id'];
        }

        $info['countM'] = count($countM);

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $template = new \PhpOffice\PhpWord\TemplateProcessor($template_doc);

        $styleTable = array('alignment' => 'center', 'cellMarginLeft' => 0, 'cellMarginRight' => 0, 'borderSize' => 5, 'borderColor' => '000000');
        // Явно задаём чёрные границы каждой ячейке таблицы приложения.
        // Это предотвращает исчезновение сетки при вставке безрамочной таблицы price_t
        // и последующей конвертации DOCX в PDF.
        $cellBorder = array('borderSize' => 5, 'borderColor' => '000000');
        $cellRowSpan = array_merge($cellBorder, array('vMerge' => 'restart', 'valign' => 'center'));
        $cellRowContinue = array_merge($cellBorder, array('vMerge' => 'continue'));
        $cellColSpan2 = array_merge($cellBorder, array('gridSpan' => 2, 'valign' => 'center'));
        $cellColSpan3 = array_merge($cellBorder, array('gridSpan' => 3, 'valign' => 'center'));
        $cellColSpan4 = array_merge($cellBorder, array('gridSpan' => 4, 'valign' => 'center'));
        $cellColSpan6 = array_merge($cellBorder, array('gridSpan' => 6, 'valign' => 'center'));
        $cellColSpan7 = array_merge($cellBorder, array('gridSpan' => 7, 'valign' => 'center'));
        $cellColSpan8 = array_merge($cellBorder, array('gridSpan' => 8, 'valign' => 'center'));

        $cellHCentered = array('align' => 'center');
        $cellAllCentered = array('align' => 'center', 'spaceAfter' => 0);
        $cellAll1Centered = array('align' => 'center', 'valign' => 'center', 'spaceAfter' => 0);
        $cellVCentered = array('valign' => 'center');

        //		$width = 9250;
        $width = 10250;
        $width1 = '100%';

        if ($info['nds']) {
            $count = 7;
            $spanCount = 7;
        } else {
            $count = 6;
            $spanCount = 6;
        }

        $columnWidth = $width / $count;

        //        $width = 10250;
        $width1 = '100%';
        $section = $phpWord->addSection();
        $table = $section->addTable($styleTable);
        $table->addRow(null, array('tblHeader' => true));
        //        $table->addCell($width / $count, $cellRowSpan)->addText('Наименование объекта испытаний (пробы/образца)', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(5.24), $cellRowSpan)->addText('Определяемые характеристики', array('size' => 10, 5, 'bold' => true, 'name' => 'Times New Roman'), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(2.5), $cellRowSpan)->addText('НД на метод испытания', array('size' => 10, 5, 'bold' => true, 'name' => 'Times New Roman'), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(2), $cellRowSpan)->addText('НД на требования к объекту испытаний', array('size' => 10, 5, 'bold' => true, 'name' => 'Times New Roman'), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(2), $cellRowSpan)->addText('Цена за пробу (образец), руб.', array('size' => 10, 5, 'bold' => true, 'name' => 'Times New Roman'), $cellHCentered);
        // if($info['nds']) {
        //if($info['nds_7']) {
        $table->addCell(self::centimeterSizeToTwips(2.27), $cellRowSpan)->addText(($ndsRate > 0 ? 'Цена за пробу (образец) с НДС (' . $ndsRate . '%), руб.' : 'Цена за пробу (образец) без НДС, руб.'), array('size' => 10, 5, 'bold' => true, 'name' => 'Times New Roman'), $cellHCentered);
        // } else {
        //$table->addCell(self::centimeterSizeToTwips(2.27), $cellRowSpan)->addText('Цена за пробу (образец) с НДС (5%), руб.', array('size' => 10, 5, 'bold' => true, 'name' => 'Times New Roman'), $cellHCentered);
        // }
        // }

        $table->addCell(self::centimeterSizeToTwips(2), $cellRowSpan)->addText('Количество проб (образцов), шт.', array('size' => 10, 5, 'bold' => true, 'name' => 'Times New Roman'), $cellHCentered);

        $lastCellText = 'Стоимость за испытание';
        // if($info['nds']) {
        // if($info['nds_7']) {
        $lastCellText .= ($ndsRate > 0 ? ' с учетом НДС (' . $ndsRate . '%)' : '');
        // } else {
        //$lastCellText .= ' с учетом НДС (5%)';
        //}
        //}
        $lastCellText .= ', руб.';

        $table->addCell(self::centimeterSizeToTwips(1.74), $cellRowSpan)->addText($lastCellText, array('size' => 10, 5, 'bold' => true, 'name' => 'Times New Roman'), $cellHCentered);
        $i = 1;
        $sumTotal = 0;
        $mat_id = '';
        $group_id = '';
        $nfp_id = '';
        $isThreeParameterGrouping = (int)($dealInfo['group_type'] ?? 0) >= 5;
        //		$this->pre($result, true);
        foreach ($result as $itemMater) {
            if ($isThreeParameterGrouping) {
                // В режиме ID 5 каждая комбинация «материал + маркировка + группа»
                // является самостоятельной позицией. Не подавляем заголовки по одному
                // только group_id или nfp: из-за этого терялись соседние маркировки.
                $materialLabel = trim((string)($itemMater['material_name'] ?? ''));
                $markingLabel = trim((string)($itemMater['nfp'] ?? ''));

                if ($materialLabel !== '' && $markingLabel !== '') {
                    $obj = $materialLabel . ' (' . $markingLabel . ')';
                } else {
                    $obj = $materialLabel !== '' ? $materialLabel : $markingLabel;
                }
                if ($obj === '') {
                    $obj = '-';
                }

                $table->addRow(400);
                $table->addCell($columnWidth, $info['nds'] ? $cellColSpan7 : $cellColSpan6)
                    ->addText(strtoupper($obj), array('size' => 10, 'bold' => true, 'name' => 'Times New Roman'), $cellAll1Centered);
            } elseif ($itemMater['group']) {
                if ($group_id != $itemMater['group']) {
                    if ($itemMater['is_only_name_for_protocol'] == 1) {
                        $obj = $itemMater['nfp'];
                    } else {
                        $obj = $itemMater['material_name'];
                    }
                    $table->addRow(400);
                    $table->addCell($columnWidth, $info['nds'] ? $cellColSpan7 : $cellColSpan6)->addText(strtoupper($obj), array('size' => 10, 'bold' => true, 'name' => 'Times New Roman'), $cellAll1Centered);
                    $group_id = $itemMater['group'];
                }
            } elseif ($itemMater['nfp']) {
                if ($nfp_id != $itemMater['nfp']) {
                    if ($itemMater['is_only_name_for_protocol'] == 1) {
                        $obj = $itemMater['nfp'];
                    } else {
                        $obj = $itemMater['material_name'];
                    }
                    $table->addRow(400);
                    $table->addCell($columnWidth, $info['nds'] ? $cellColSpan7 : $cellColSpan6)->addText(strtoupper($obj), array('size' => 10, 'bold' => true, 'name' => 'Times New Roman'), $cellAll1Centered);
                    $nfp_id = $itemMater['nfp'];
                }
            } else {
                if ($mat_id != $itemMater['material_id']) {
                    if ($itemMater['is_only_name_for_protocol'] == 1) {
                        $obj = $itemMater['nfp'];
                    } else {
                        $obj = $itemMater['material_name'];
                    }
                    $table->addRow(400);
                    $table->addCell($columnWidth, $info['nds'] ? $cellColSpan7 : $cellColSpan6)->addText(strtoupper($obj), array('size' => 10, 'bold' => true, 'name' => 'Times New Roman'), $cellAll1Centered);
                    $mat_id = $itemMater['material_id'];
                }
            }
            foreach ($itemMater['gosts'] as $k => $value) {
                // Values may come from either the PHP 8.3 model or a legacy localized row.
                $priceNumber = $this->normalizeDocumentNumber($value['price'] ?? 0);
                $sumNumber = $this->normalizeDocumentNumber($value['sum'] ?? 0);
                $priceNds = $ndsRate > 0 ? $priceNumber * $ndsRateMultiplier : 0.0;

                $table->addRow();
                //    if ($k == 0) {
                //        $obj = $itemMater['material_name'] . (!empty($itemMater['nfp']) ? '<w:br/>(' . $itemMater['nfp'] . ')' : '');
                //
                //        $table->addCell(null, $cellRowSpan)->addText($obj, array('size' => 9), $cellHCentered);
                //    } else {
                //        $table->addCell(null, $cellRowContinue);
                //    }
                $textCell = $table->addCell(self::centimeterSizeToTwips(5.24), $cellBorder);
                $this->addTextWithUnicodeIndices($textCell, $value['method_name'], array('size' => 10, 'name' => 'Times New Roman'), $cellAllCentered);
                $table->addCell(self::centimeterSizeToTwips(2.5), $cellBorder)->addText($value['gost_name'], array('size' => 10, 'name' => 'Times New Roman'), $cellAllCentered);
                $table->addCell(self::centimeterSizeToTwips(2), $cellBorder)->addText($value['tech_condition'], array('size' => 10, 'name' => 'Times New Roman'), $cellAllCentered);
                $table->addCell(self::centimeterSizeToTwips(2), $cellBorder)->addText(number_format($priceNumber, 2, ',', ' '), array('size' => 10, 'name' => 'Times New Roman'), $cellAllCentered);

                //if ($info['nds']) {
                $table->addCell(self::centimeterSizeToTwips(2.27), $cellBorder)->addText(number_format($priceNumber + $priceNds, 2, ',', ' '), array('size' => 10, 'name' => 'Times New Roman'), $cellAllCentered);
                //}

                $table->addCell(self::centimeterSizeToTwips(2), $cellBorder)->addText($value['amount'], array('size' => 10, 'name' => 'Times New Roman'), $cellHCentered);
                $table->addCell(self::centimeterSizeToTwips(1.74), $cellBorder)->addText(number_format($sumNumber * $ndsMultiplier, 2, ',', ' '), array('size' => 10, 'name' => 'Times New Roman'), $cellAllCentered);
            }
        }
        //		$this->pre(1);

        $this->generateDocumentWithTable($table, $info, $template_doc, $type, $priceTable);
    }

    /**
     * @param $protocolID
     */
    public function protocolGenerator($protocolID)
    {

        $companyModel = new Company();
        $requestModel = new Request();
        $historyModel = new History();
        $userModel = new User();
        $orderModel = new Order();
        $ProtocolModel = new Protocol();
        $ResultModel = new Result();
        $oborudModel = new Oborud();
        $materialModel = new Material();
        $methodModel = new Methods();
        $gostModel = new Gost();
        $labModel = new Lab();
        $requirementModel = new Requirement();
        $probeModel = new Probe();
        $nkModel = new Nk;
        $generatorController = new GeneratorController();

        $protocol = $ProtocolModel->getProtocolById($protocolID);
        $order = $orderModel->getOrderByDealId($protocol['DEAL_ID']);
        $dealInformation = $requestModel->getTzByDealId($protocol['DEAL_ID']);
        $companyInformation = $companyModel->getRequisiteByDealId($protocol['DEAL_ID']);
        $probeResults = $ProtocolModel->getDataForDoc((int)$protocolID);
        //$this->pre($probeResults);
        //Данные для сохранения протокола
        $curdate = "Протокол_" . ($protocol['NUMBER'] ? $protocol['NUMBER'] : '') . "_" . date("d-m-Y_H-i-s");

        $this->DB->Query("UPDATE `PROTOCOLS` SET `ACTUAL_VERSION`= '" . $curdate . "' WHERE `ID`=" . $protocolID);

        //Дата начала и окончания испытаний
        $dateBegin = !empty($protocol['DATE_BEGIN']) ? date('d.m.Y', strtotime($protocol['DATE_BEGIN'])) : '';
        $dateEnd = !empty($protocol['DATE_END']) ? date('d.m.Y', strtotime($protocol['DATE_END'])) : '';

        //Номер заявки
        $requestNum = explode('№', $dealInformation['REQUEST_TITLE'])[1];

        //Дата заявки
        $requestDate = $dealInformation['DATE_CREATE'];

        //Заявка в поле основание
        $requestFor = " (Заявка №{$requestNum} от {$requestDate})";

        //Данные о заказчике
        $nInfo = $companyInformation['RQ_ACCOUNTANT'] . ' / ' . $companyInformation['address'][1]['ADDRESS_1'];

        if (in_array($protocol['PROTOCOL_TYPE'], [3, 4, 5])) {
            $header = $userModel->getUserData(60); //  А. В. Лапков
            $name = trim($header['NAME']);
            $lastName = trim($header['LAST_NAME']);
            $secondName = trim($header['SECOND_NAME']);

            $header['short_name'] = StringHelper::getInitials($name)
                . ' '
                . StringHelper::getInitials($secondName)
                . ' '
                . $lastName;
            $header['work_position'] = $header['WORK_POSITION'];
        } else {
            //Руководитель на подпись
            if (!empty($protocol['user_appr_protocol'])) {
                if ($protocol['user_appr_protocol'] == '-1') {
                    $header = $userModel->getUserData($protocol['number_user']);
                } else {
                    $header = $userModel->getUserData($protocol['user_appr_protocol']);
                }
                $name = trim($header['NAME']);
                $lastName = trim($header['LAST_NAME']);
                $secondName = trim($header['SECOND_NAME']);
    
                $header['short_name'] = StringHelper::getInitials($name)
                    . ' '
                    . StringHelper::getInitials($secondName)
                    . ' '
                    . $lastName;
                $header['work_position'] = $header['WORK_POSITION'];
            } else {
                $header = $userModel->checkHeader(53);
            }
        }


        //Получаем пробы в протоколе
        $count_probe_str = (count($probeResults) > 1 ? count($probeResults) . " " . StringHelper::numDeclension(count($probeResults), ['проба', 'пробы/образца', 'проб/образцов']) . ": " : "");

        //информация об объекте
        $material_probe = [];
        $gostsInProtocol = [];
        $condititionsInProtocol = [];
        $test = [];

        ksort($probeResults, SORT_NUMERIC);
        foreach ($probeResults as $k => $itt) {
            $test[$k] = explode('/', explode('.', $itt['cipher'])[1])[0];
        }
        asort($test, SORT_NUMERIC);
        $ArrayThree = [];
        foreach ($test as $key => $value) {
            $ArrayThree[$key] = $probeResults[$key];
        }

        $probeResults = $ArrayThree;

        $namesForProtocol = implode(', ', array_column($probeResults, 'name_for_protocol'));

        $cipherArray = [];

        $quarryArray = [];
        $needOneQuarry = true;

        foreach ($probeResults as $item) {
            $material_probe[] = $item['material_name'] . ($item['name_for_protocol'] ? ' ' . $item['name_for_protocol'] . ' (' . $item['cipher'] . ')' : ' (' . $item['cipher'] . ')');
            $cipherArray[$item['material_name']][] = $item['cipher'];

            if ($item['quarry']) {
                $quarryArray[$item['quarry']][] = $item['cipher'];
            } else {
                $needOneQuarry = false;
            }

            foreach ($item['gosts']['method'] as $key => $value) {
                if ($value['is_selection'] == 0) {
                    $gostsInProtocol[] = trim($value['reg_doc']) . (!empty($value['year']) ? '-' . trim($value['year']) : '') . ' ' . trim($value['description']);
                }

                //Документ, устанавливающий правила и методы исследований (испытаний) и измерений и ТУ
                // берём все условия метода (conditions_list), а не только одно condition
                $condListInProtocol = $item['gosts']['conditions_list'][$key] ?? [];
                if (empty($condListInProtocol) && !empty($item['gosts']['condition'][$key])) {
                    $condListInProtocol = [$item['gosts']['condition'][$key]];
                }

                foreach ($condListInProtocol as $condititionInProtocol) {
                    if (!isset($condititionInProtocol['reg_doc']) || in_array($condititionInProtocol['reg_doc'], ['-', '--', ''], true)) {
                        continue;
                    }
                    $condititionsInProtocol[] = trim($condititionInProtocol['reg_doc']) . (!empty($condititionInProtocol['year']) ? '-' . trim($condititionInProtocol['year']) : '') . ' ' . trim($condititionInProtocol['name'] ?? '');
                }
            }
        }

        $gostsInProtocolView = ucfirst(implode(', ', array_diff(array_unique($gostsInProtocol), [' '])));

        //		if (!$protocol['NO_COMPLIANCE']) {
        $condititionsInProtocolView = implode(', ', array_diff(array_unique($condititionsInProtocol), [' ']));
        //		} else {
        //			$condititionsInProtocolView = '';
        //		}

        // Вывод всех объектов с шифрами проб

        $allProbeInProtocol = '';

        $resultQuarryArray = [];

        foreach ($quarryArray as $key => $value) {
            if (count($quarryArray) == 1 && $needOneQuarry) {
                $resultQuarryArray[] = $key;
            } else {
                $resultQuarryArray[] = $key . " - " . implode(", ", $value);
            }
        }

        foreach ($cipherArray as $key => $value) {
            for ($i = 0; $i < count($material_probe); $i++) {

                $allProbeInProtocol .= $material_probe[$i] . ((count($value) - (int)$i) == 1 ? "" : ", ");
            }
            $superProbe = implode(', ', $material_probe);
            //            $number_probe = $count_probe_str . $allProbeInProtocol;
            $number_probe = $count_probe_str . $superProbe;
        }


        //Дата протокола
        $protocolDate = !empty($protocol['DATE']) ? date('d.m.Y', strtotime($protocol['DATE'])) : '';

        //Подпись в протоколе
        $verify = !empty($protocol['VERIFY']) ? array_unique(unserialize($protocol['VERIFY'])) : '';

        //Пробы отобраны не заказчиком
        if (in_array($protocol['PROTOCOL_TYPE'], [3, 4, 5])) {
            $selectionType = '';
        } else {
            $selectionType = $dealInformation['SELECTION_TYPE'] ? '' : '– пробы отобраны и доставлены в ИЦ заказчиком;';
        }


        //Продпись в протоколе
        $verifyArr = [];

        $verify = $protocol['VERIFY'] ?? '';

        $arrVerify = [];

        if (is_string($verify) && $verify !== '') {
            $unserialized = @unserialize($verify, ['allowed_classes' => false]);

            if (is_array($unserialized)) {
                $arrVerify = array_unique($unserialized);
            }
        }

        foreach ($arrVerify as $userVerify) {
            $user = $userModel->getUserShortById($userVerify);

            //            $this->pre($user);

            $verifyArr[] = [
                'WorkPos' => $user['work_position'],
                'Ispolnitel' => $user['short_name'],
                'Ispolnitel2' => 'подписано ' . $user['short_name'],
                'IC' => ($user['department'] == 58 ? '' : ' ИЦ')
            ];
        }

        $createProtocolUser = $userModel->getUserShortById($protocol['user_create_protocol']);
        $createProtocolUserArr = [
            'WorkPos' => $createProtocolUser['work_position'],
            'Ispolnitel' => $createProtocolUser['short_name'],
            'IC' => ($createProtocolUser['department'] == 58 ? '' : ' ИЦ')
        ];

        $createProtocolUserStr = "";

        if (!empty($createProtocolUserArr['Ispolnitel'])) {
            if ($protocol['PROTOCOL_TYPE'] == 1 || $protocol['PROTOCOL_TYPE'] == 33 || $protocol['PROTOCOL_TYPE'] == 44 || $protocol['PROTOCOL_TYPE'] == 60) {
                $createProtocolUserStr = "Протокол оформил(-а):<w:br/>{$createProtocolUserArr['WorkPos']} ИЦ ООО «УралНИИстром» {$createProtocolUserArr['Ispolnitel']}";
            } elseif ($protocol['PROTOCOL_TYPE'] == 0) {
                $createProtocolUserStr = "Протокол оформил(-а):<w:br/>{$createProtocolUserArr['WorkPos']} ИЦ ООО «УралНИИстром»____________________{$createProtocolUserArr['Ispolnitel']}";
            } elseif ($protocol['PROTOCOL_TYPE'] == 55 || $protocol['PROTOCOL_TYPE'] == 56) {
                $createProtocolUserStr = "\n<w:br/>Протокол оформил(-а):<w:br/>{$createProtocolUserArr['WorkPos']} ООО «УралНИИстром»__________{$createProtocolUserArr['Ispolnitel']}";
            } elseif ($protocol['PROTOCOL_TYPE'] == 57 || $protocol['PROTOCOL_TYPE'] == 58 || $protocol['PROTOCOL_TYPE'] == 70 || $protocol['PROTOCOL_TYPE'] == 71) {
                $createProtocolUserStr = "\n<w:br/>Протокол оформил(-а):<w:br/>{$createProtocolUserArr['WorkPos']} ООО «УралНИИстром» {$createProtocolUserArr['Ispolnitel']}";
            } elseif ($protocol['PROTOCOL_TYPE'] == 73) {
                $createProtocolUserStr = "\n<w:br/>Протокол оформил:<w:br/>{$createProtocolUserArr['WorkPos']} ООО «УралНИИстром» {$createProtocolUserArr['Ispolnitel']}";
            } else {
                $createProtocolUserStr = "Протокол оформил(-а):<w:br/>{$createProtocolUserArr['WorkPos']} ИЦ ООО «УралНИИстром»__________{$createProtocolUserArr['Ispolnitel']}";
            }
        }

        if ($protocol['PROTOCOL_TYPE'] == 0 || $protocol['PROTOCOL_TYPE'] == 43) {
            $createNormProtocolUser = $userModel->getUserShortById($protocol['user_norm_protocol']);
            if (empty($createNormProtocolUser)) {
                $createNormProtocolUserStr = '';
            } else {
                $createNormProtocolUserArr = [
                    'WorkPos' => $createNormProtocolUser['work_position'],
                    'Ispolnitel' => $createNormProtocolUser['short_name'],
                    'IC' => ($createNormProtocolUser['department'] == 58 ? '' : ' ИЦ')
                ];
                $createNormProtocolUserStr = "Нормоконтроль:<w:br/>{$createNormProtocolUserArr['WorkPos']} ООО «УралНИИстром»__________{$createNormProtocolUserArr['Ispolnitel']}";
            }
        } else {
            $createNormProtocolUserStr = '';
        }

        $pressureStart = $labModel->getPressureByDate(date('Y-m-d', strtotime($dateBegin)))[0]['pressure'];
        $pressureEnd = $labModel->getPressureByDate(date('Y-m-d', strtotime($dateEnd)))[0]['pressure'];

        $conditionsArray = $labModel->getConditionByProtocol($protocolID);
        //number_format($pressureStart, 1, ',', '')
        $temperatureProtocol = number_format((($conditionsArray['max_temp'] + $conditionsArray['min_temp']) / 2), 2, ',', '');
        $humidityProtocol = number_format((($conditionsArray['max_humidity'] + $conditionsArray['min_humidity']) / 2), 2, ',', '');
        $pressureProtocol = number_format((($pressureStart + $pressureEnd) / 2), 2, ',', '');

        //		$this->pre($number_probe);
        $order111 = array("\r\n", "\n", "\r");
        $replace111 = '<w:br/>';
        //Таблица информации в протокол
        $comp = !$protocol['NO_COMPLIANCE'] ? "– заключение о соответствии принято на основании документа «Правила принятия решений в ИЦ ООО «УралНИИстром»;" : '';
        //		$this->pre($protocol['NO_COMPLIANCE']);

        $verifyText = '';

        if (empty($verify) || !is_array($verify) && !$verify instanceof Countable) {
            $verifyText = '';
        } else {
            $verifyText = count($verify) > 1
                ? 'Исследования и испытания проводили'
                : 'Исследования и испытания проводил';
        }

        $getActData = $requestModel->getActDataByDealID($protocol['DEAL_ID']);
        $clientTaken = (!$getActData['SELECTION_TYPE'] || $getActData['SELECTION_TYPE'] == 0) ? true : false;

        $determinedCharacteristics = $requestModel->getDeterminedCharacteristicsFromProtocolId($protocolID);
        $determinedCharacteristicsStr = implode(', ', $determinedCharacteristics);

        //        if ($_SESSION['SESS_AUTH']['USER_ID'] == 61) {
        //            $protocol['DESCRIPTION'] = str_replace("\n", '<w:br/>', htmlspecialchars($protocol['DESCRIPTION']));
        //        }


        //if ($_SESSION['SESS_AUTH']['USER_ID'] == 61) {
        $text = html_entity_decode($protocol['DESCRIPTION']);
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));

        $styles = '<w:i/><w:sz w:val="20"/>';

        $protocolDesc = $lines[0];

        for ($i = 1; $i < count($lines); $i++) {
            if (trim($lines[$i]) !== '') {
                // Заменяем неразрывные пробелы на обычные
                $lineText = str_replace("\xC2\xA0", ' ', $lines[$i]); // для UTF-8
                // или можно использовать: str_replace('&nbsp;', ' ', $lines[$i])

                $protocolDesc .= '<w:br/><w:r><w:rPr>' . $styles . '</w:rPr><w:tab/></w:r><w:r><w:rPr>' . $styles . '</w:rPr><w:t>' . $lineText . '</w:t></w:r>';
            } else {
                $protocolDesc .= '<w:br/>';
            }
        }
        //            $pdArray = explode("\n", $protocolDesc);
        //
        //            $protocolDesc = '';
        //
        //            foreach ($pdArray as $value) {
        //                $protocolDesc .= $value . '<w:br/>' . "\n";
        //            }
        //        } else {
        //            $protocolDesc = trim(str_replace(["\r\n", "\n", "\r"], '<w:br/>', html_entity_decode($protocol['DESCRIPTION'])));
        //        }
        //$this->pre($protocolDesc);
        $lines = [];
        $dates = [];

        foreach ($probeResults as $item) {
            $dateRaw = !empty($item['date_probe_ic'])
                ? $item['date_probe_ic']
                : $dealInformation['DATE_ACT'];

            $dates[] = date('d.m.Y', strtotime($dateRaw));
        }

        $allDatesSame = count(array_unique($dates)) === 1;

        if ($allDatesSame) {
            $commonDate = $dates[0];
            $acts = [];

            foreach ($probeResults as $item) {
                $cipherRaw = (string)$item['cipher'];

                $rangeParts = explode('-', $cipherRaw);

                foreach ($rangeParts as $p) {
                    $p = trim($p);

                    // 835.1/26 -> 835/26
                    $p = preg_replace('/\.\d+(?=\/)/', '', $p);

                    $acts[] = $p;
                }
            }

            // Убираем повторы
            $acts = array_unique($acts);

            $finalText = $commonDate . ' (' . implode(', ', $acts) . ')';

        } else {
            foreach ($probeResults as $index => $item) {
                $cipherRaw = (string)$item['cipher'];

                $rangeParts = explode('-', $cipherRaw);
                $cleanParts = [];

                foreach ($rangeParts as $p) {
                    $p = trim($p);

                    // 835.1/26 -> 835/26
                    $p = preg_replace('/\.\d+(?=\/)/', '', $p);

                    $cleanParts[] = $p;
                }

                $cipherOut = implode('-', $cleanParts);

                $lines[] = $dates[$index] . ' (' . $cipherOut . ')';
            }

            $finalText = implode("\n<w:br/>", $lines);
        }
        // Старая логика для всех протоколов
        $dateProbeDisplay = !empty($protocol['DATE_PROBE']) && $protocol['DATE_PROBE'] !== '0000-00-00'
            ? date('d.m.Y', strtotime($protocol['DATE_PROBE']))
            : '-';

// Новая логика только для протокола 17233
        if ((int)$protocolID > 30544) {
            $dateProbeStart = !empty($protocol['DATE_PROBE_START']) && $protocol['DATE_PROBE_START'] !== '0000-00-00'
                ? date('d.m.Y', strtotime($protocol['DATE_PROBE_START']))
                : '';

            $dateProbeEnd = !empty($protocol['DATE_PROBE_END']) && $protocol['DATE_PROBE_END'] !== '0000-00-00'
                ? date('d.m.Y', strtotime($protocol['DATE_PROBE_END']))
                : '';

            $dateProbeDisplay = ($dateProbeStart && $dateProbeEnd)
                ? ($dateProbeStart === $dateProbeEnd ? $dateProbeStart : $dateProbeStart . ' - ' . $dateProbeEnd)
                : ($dateProbeStart ?: ($dateProbeEnd ?: '-'));
        }
        $protocolInformation = [
            'protocol_type' => htmlspecialchars($protocol['PROTOCOL_TYPE']),
            'deal_id' => htmlspecialchars($protocol['DEAL_ID']),
            'tz_id' => htmlspecialchars($protocol['ID_TZ']),
            'protocolYear' => htmlspecialchars(date('Y', strtotime($protocol['DATE']))),
            'id' => htmlspecialchars($protocolID),
            'curdate' => htmlspecialchars($curdate),
            'comp' => htmlspecialchars($comp),
            'number' => htmlspecialchars($protocol['NUMBER']),
            'nProtocol' => htmlspecialchars($protocol['NUMBER_AND_YEAR']),
            'A' => ($protocol['IN_ATTESTAT_DIAPASON'] ? 'A' : ''),
            'Attestat' => ($protocol['ATTESTAT_IN_PROTOCOL'] ? ' Уникальный номер записи об аккредитации в реестре аккредитованных лиц RA.RU.21ЧЦ49' : ''),
            'Attestat2' => ($protocol['ATTESTAT_IN_PROTOCOL'] ? '' : ''),
            'dProtocol' => ($protocolDate ? date("d.m.Y", strtotime($protocolDate)) : date("d.m.Y")),
            'nDogovor' => htmlspecialchars($order) . htmlspecialchars($requestFor),
            'nZakazchik' => htmlspecialchars($companyInformation['NAME']),
            'nZakazchikFull' => htmlspecialchars($companyInformation['RQ_COMPANY_FULL_NAME']),
            'innZakazchik' => htmlspecialchars($companyInformation['RQ_INN']),
            'ogrnZakazchik' => htmlspecialchars($companyInformation['RQ_OGRN']),
            'dealNum' => htmlspecialchars($requestNum),
            'aZakazchik' => htmlspecialchars($nInfo),
            'header' => htmlspecialchars($header['short_name']),
            'work_position' => htmlspecialchars($header['work_position']),
            //			'date_sign' => '111',
            'date_sign' => date("d.m.Y", strtotime($protocol['DATE'])),
            'dProbe' => $dealInformation['DATE_ACT'] ? date("d.m.Y", strtotime($dealInformation['DATE_ACT'])) : '',
            'dProbe2' => $finalText,
            'nProbe_reg' => htmlspecialchars($dealInformation['NUM_ACT_TABLE']),
            'oStroit' => !empty($protocol['OBJECT']) ? htmlspecialchars($protocol['OBJECT']) : '',
            'oIspit' => htmlspecialchars($number_probe),
            'namesForProtocol' => htmlspecialchars($namesForProtocol),
            'metodIspit' => htmlspecialchars($gostsInProtocolView),
            'normDoc' => !empty($condititionsInProtocolView) ? htmlspecialchars($condititionsInProtocolView) : '-',
            'mIspit' => '',
            'celIspit' => '',
            'd1Ispit' => htmlspecialchars($dateBegin),
            'd2Ispit' => strtotime($dateEnd) == strtotime($dateBegin) ? '' : '-' . date('d.m.Y', strtotime($dateEnd)),
            'tIspit' => $protocol['TEMP_O'] == $protocol['TEMP_TO_O'] ? number_format($protocol['TEMP_O'], 1, ',', '') . " " : number_format($protocol['TEMP_O'], 1, ',', '') . " - " . number_format($protocol['TEMP_TO_O'], 1, ',', ''),
            'vIspit' => $protocol['VLAG_O'] == $protocol['VLAG_TO_O'] ? number_format($protocol['VLAG_O'], 1, ',', '') : number_format($protocol['VLAG_O'], 1, ',', '') . " - " . number_format($protocol['VLAG_TO_O'], 1, ',', ''),
            'pIspit' => $pressureEnd == $pressureStart ? number_format($pressureStart, 1, ',', '') : number_format($pressureStart, 1, ',', '') . " - " . number_format($pressureEnd, 1, ',', ''),
            //			'dopInfo' => trim(html_entity_decode($protocol['DOP_INFO'])),
            //			'dopInfo' => trim(html_entity_decode(str_replace(["\r\n", "\n", "\r"], '<w:br/>', $protocol['DOP_INFO']))),
            'dopInfo1' => html_entity_decode(trim($protocol['DOP_INFO'])),
            'dopInfo2' => html_entity_decode(trim($protocol['DOP_INFO2'])),
            //			'dopInfo' => trim(str_replace(["\r\n", "\n", "\r"], '<w:br/>'. "\n", htmlspecialchars($protocol['DOP_INFO']))),
            'dopInfo' => trim(str_replace(["\r\n", "\n", "\r"], '<w:br/>' . "\n", html_entity_decode($protocol['DOP_INFO']))),
            //			'dopInfo' => trim(html_entity_decode(str_replace(["\r\n", "\n", "\r"], "'&#182;'", $protocol['DOP_INFO']))),
            'Description' => $protocolDesc,
            'Description2' => $protocol['DESCRIPTION'],
            'metodOtbor' => '',
            'ISP' => htmlspecialchars($verifyText),
            'Point' => '',
            'OtborProb' => htmlspecialchars($selectionType),
            'table_verify' => $verifyArr['WorkPos'] . ' ' . $verifyArr['IC'] . ' ООО "УралНИИстром __________' . htmlspecialchars($verifyArr['Ispolnitel']),
            'verify_arr' => array_map(
                static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                $verifyArr
            ),
            'mestoSboraProbe' => (!empty($protocol['PLACE_PROBE']) ? htmlspecialchars(trim($protocol['PLACE_PROBE'])) : '-') . '; ' . $dateProbeDisplay,
            'mestoSboraProbe2' => (!empty($protocol['PLACE_PROBE']) ? htmlspecialchars(trim($protocol['PLACE_PROBE'])) : '-'),
            'dateOtborProbe' => (!empty($protocol['DATE_PROBE']) && $protocol['DATE_PROBE'] != '0000-00-00' ? date('d.m.Y', strtotime($protocol['DATE_PROBE'])) : '-'),
            'dateArrivalProbe' => (function () use ($protocol, $protocolID) {
                // новые протоколы - от даты начала отбора (DATE_PROBE_START), старые - от DATE_PROBE
                $base = ((int)$protocolID > 30544) ? ($protocol['DATE_PROBE_START'] ?? '') : ($protocol['DATE_PROBE'] ?? '');
                return (!empty($base) && $base !== '0000-00-00') ? date('d.m.Y', strtotime($base . ' +1 day')) : '-';
            })(),
            'inputInProtocol' => htmlspecialchars($protocol['OUTPUT_IN_PROTOCOL']),
            'dealTypeId' => htmlspecialchars($dealInformation['TYPE_ID']),
            'automatic_comments' => htmlspecialchars($protocol['automatic_comments']),
            'career' => htmlspecialchars(implode("; ", $resultQuarryArray)),
            'clientTaken' => $clientTaken,
            'determined_characteristics' => $protocol['determined_characteristics'],
            'determined_characteristics_list' => $determinedCharacteristicsStr,
            'temp' => $temperatureProtocol,
            'hum' => $humidityProtocol,
            'press' => $pressureProtocol,
            'create_protocol' => $createProtocolUserStr,
            'norm_protocol' => $createNormProtocolUserStr,
            'osk_1_name' => $protocol['osk_1_name'],
            'osk_1_norm' => $protocol['osk_1_norm'],
            'osk_2_norm' => $protocol['osk_2_norm'],
            'osk_2_fact' => $protocol['osk_2_fact'],
            'osk_1_place' => $protocol['osk_1_place'],
            'osk_3_norm' => $protocol['osk_3_norm'],
            'osk_3_fact' => $protocol['osk_3_fact'],
            'osk_4_norm' => $protocol['osk_4_norm'],
            'osk_4_fact' => $protocol['osk_4_fact'],
            'user_appr_protocol' => $protocol['user_appr_protocol'],
            'user_appr_to_protocol' => $protocol['user_appr_to_protocol'],
            'number_command' => $protocol['number_command'],
            'number_date' => $protocol['number_date'],
            'number_user' => $protocol['number_user'],
        ];
        //$this->pre($protocolInformation);
        //Таблица оборудования
        $oborudData = $oborudModel->getTzObConnectByProtocolId2($protocolID);

        foreach ($oborudData as &$equipment) {
            if (isset($equipment['certificates']) && is_array($equipment['certificates'])) {
                $equipment['certificates'] = array_filter(
                    $equipment['certificates'],
                    function ($certificate) {
                        return isset($certificate['in_protocol']) && $certificate['in_protocol'] == 1;
                    }
                );

                // Переиндексируем массив
                $equipment['certificates'] = array_values($equipment['certificates']);

                // Если массив certificates пуст - удаляем его
                if (empty($equipment['certificates'])) {
                    unset($equipment['certificates']);
                }
            }
        }
        unset($equipment);

        //Выбор скртификата поверки
        //		foreach ($oborudData as $k => $ob) {
        ////			$certificateOborud = $oborudModel->getCertificateByOborudId($k);
        //			$certificateOborud = $oborudModel->getCertificateByOborud($k);
        //			$oborudData[$k]['certificate'] = $certificateOborud;
        //		}

        //Результаты испытаний
        $results = [];
        $frost = [];
        $deformation = [];
        $tableData = [];

        $needBiggest = false;
        $needSmaller = false;
        $tableZern = [];
        $tableResults = [];

        foreach ($probeResults as $k => $val) {
            $object = $val['material_name'] . ' ' . $val['name_for_protocol'] . ' (' . $val['cipher'] . ')';
            if ($protocolID == 6179) {
                $object = $val['name_for_protocol'] . ' (' . $val['cipher'] . ')';
            } elseif ($protocol['DEAL_ID'] == 14830) {
                $object = $val['material_name'] . ' (' . $val['cipher'] . ')';
            }
            $count_val = 0;
            foreach ($val['gosts']['method'] as $key => $method) {

                if (!$method['is_confirm'] && $method['name'] != 'Подготовка проб') {
                    $_SESSION['message_danger'] = "{$method['name']} вне области, невозможно сформировать протокол!";
                    header("Location: /ulab/result/card_oati/{$protocol['DEAL_ID']}?protocol_id={$protocolID}");
                    exit();
                }

                if ($method['is_selection']) {
                    continue;
                }

                $condition = $val['gosts']['condition'][$key];
                $condList = $val['gosts']['conditions_list'][$key] ?? [];
                if (empty($condList) && !empty($condition)) {
                    $condList = [$condition];
                }
                $resultValue = $val['gosts']['result'][$key];

                // В ГОСТе Методике "Факт. значения текстом" И есть ТУ и И ТУ НЕ Ручное управление "соотв/не соотв",
                // то Параметр М-ки(ф/значение текстом) не соотв. параметру в ТУ (управление не вручную), не должно попадать в протокол
                if ($protocol['DEAL_ID'] >= 1) {
                    if (!empty($method['is_text_fact']) && !empty($condition['id']) && empty($condition['is_manual'])) {
                        continue;
                    }
                }


                $measuringSheet = $protocol['DEAL_ID'] >= 1 ?
                    json_decode($val['measuring_sheet'][$key], true) : json_decode($resultValue['measuring_sheet'], true);

                // Если в ТУ "Текст нормативного значения по ГОСТу" выводиться в протокол, то берем нормативное значение "Текст нормативного значения по ГОСТу"
                if (/*$protocol['DEAL_ID'] >= 1 && */!empty($condition['is_output'])) {

                    $normval = $condition['norm_comment'];
                } else {
                    $normativeValue = !empty($resultValue['normative_value']) ? trim(htmlspecialchars_decode($resultValue['normative_value'])) : '-';
                    $normval = $protocol['DEAL_ID'] >= 1 ? $val['normative_val'][$key] : $normativeValue;
                }

                $match_value = [
                    '0' => 'Не соответствует',
                    '1' => 'Соответствует',
                    '2' => '-',
                    '3' => 'Не нормируется',
                ];
                $matchValue = $protocol['DEAL_ID'] >= 1 ?
                    $match_value[$val['match'][$key]] : $match_value[$resultValue['match']];

                $actualValue = $protocol['DEAL_ID'] >= 1 ?
                    $val['actual_value'][$key] : json_decode($resultValue['actual_value'], true)[0];

                $singleValue2 = $protocol['DEAL_ID'] >= 1 ?
                    $val['single_value'][$key] : json_decode($resultValue['single_value'], true)[0];

                $ugtpDesc = $val['ugtp_desc'][$key];
                $ugtpDesc2 = [];
                foreach ($val['is_single_values'] as $descKey => $isSingle) {
                    if ($isSingle == 1 && !empty($val['ugtp_desc'][$descKey])) {
                        $ugtpDesc2[] = $val['ugtp_desc'][$descKey];
                    }
                }
                foreach ($val['is_only_single_values'] as $descKey => $isOnlySingle) {
                    if ($isOnlySingle == 1 && !empty($val['ugtp_desc'][$descKey])) {
                        $ugtpDesc2[] = $val['ugtp_desc'][$descKey];
                    }
                }
                $ugtpDesc2 = !empty($ugtpDesc2) ? implode("\n<w:br/>", $ugtpDesc2) : '';

                if (
                    empty($method['is_text_fact']) &&
                    !empty($method['is_range_text']) &&
                    is_numeric($actualValue)
                ) {
                    // Внутренний диапазон
                    if ($method['definition_range_type'] == 1) {
                        if ($actualValue < $method['definition_range_1']) {
                            $method['definition_range_1'] = str_replace('.', ',', $method['definition_range_1']);
                            $actualValue = "{$method['range_text_in']} {$method['definition_range_1']}";
                            $needSmaller = true;
                        } elseif ($actualValue > $method['definition_range_2']) {
                            $method['definition_range_2'] = str_replace('.', ',', $method['definition_range_2']);
                            $actualValue = "{$method['range_text_out']} {$method['definition_range_2']}";
                            $needBiggest = true;
                        }
                    } else if ($method['definition_range_type'] == 2) { // Внешний диапазон
                        if ($actualValue > $method['definition_range_1']) {
                            $method['definition_range_1'] = str_replace('.', ',', $method['definition_range_1']);
                            $actualValue = "{$method['range_text_out']} {$method['definition_range_1']}";
                            $needBiggest = true;
                        } elseif ($actualValue < $method['definition_range_2']) {
                            $method['definition_range_2'] = str_replace('.', ',', $method['definition_range_2']);
                            $actualValue = "{$method['range_text_in']} {$method['definition_range_2']}";
                            $needSmaller = true;
                        }
                    }
                }
                $actualValue = is_numeric($actualValue) ? str_replace('.', ',', $actualValue) : $actualValue;
                $actualValue = htmlentities($actualValue);

                // если есть лист измерений
                $oneOrMany = static function ($v, $default = '-') {
                    if ($v === null || $v === '') return $default;

                    if (!is_array($v)) return $v;

                    $v = array_values(array_filter($v, static fn($x) => $x !== null && $x !== ''));
                    if (count($v) === 0) return $default;
                    return (count($v) === 1) ? $v[0] : $v;
                };

                if (isset($measuringSheet)) {
                    if ($measuringSheet['type'] == 'grain' && $measuringSheet['checkbox'] != 1) {
                        //                        $this->pre(111);
                        $methodInfo = $methodModel->get($measuringSheet['method_id']);
                        $materialInfo = $gostModel->getMaterialByUgtpId($measuringSheet['ugtp_id']);

                        if ($measuringSheet['fineness_module'] != '') {
                            $results[] = [
                                'Object'         => $object,
                                'cipher'         => $val['cipher'],
                                'custom_cipher'  => $val['name_for_protocol'],

                                'Specification'  => 'Модуль крупности',
                                'SpecificationTU'=> !empty($measuringSheet['spec_fineness_module']) ? $measuringSheet['spec_fineness_module'] : '-',
                                'Ed'             => '-',

                                // ВОТ ТУТ
                                'Normdoc'        => $oneOrMany($measuringSheet['tech_fineness_module'] ?? '-'),
                                'Normval'        => $oneOrMany($measuringSheet['norm_fineness_module'] ?? '-'),
                                'Normdocmet'     => $oneOrMany($method['view_gost_for_protocol'] ?? '-'),

                                'Normdoc_desc'   => '',
                                'Values'         => str_replace('.', ',', $measuringSheet['fineness_module']),
                                'Value'          => (in_array($condition['type'], ["TU_sred","TU_sred2","TU_sred3","TU_sred4","TU_sred5"], true))
                                    ? $resultValue['average_value']
                                    : "-",
                                'Result'         => !empty($measuringSheet['match_fineness_module'])
                                    ? (($measuringSheet['match_fineness_module'] == 1) ? 'Соответствует' : (($measuringSheet['match_fineness_module'] == 2) ? 'Не соответствует' : '-'))
                                    : '-',
                                'id'             => $k,
                                'selection_type' => $val['selection_type'],
                                'ugtp_desc'      => $ugtpDesc,
                                'method_id' => $method['id'],
                                'ugtp_desc2'     => $ugtpDesc2
                            ];
                        }


                        if ($measuringSheet['p063'] != '') {
                            $condition_sand = $gostModel->getCondition(1356);
                            $results[] = [
                                'Object' => $object,
                                'cipher' => $val['cipher'],
                                'custom_cipher' => $val['name_for_protocol'],
                                //'Specification' => $method['name'],
                                'Specification' => 'Полный остаток на сите',
                                'SpecificationTU' => !empty($measuringSheet['spec_p063']) ? $measuringSheet['spec_p063'] : '-',
                                'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                'Normdoc'    => $oneOrMany($measuringSheet['tech_p063'] ?? '-'),
                                'Normval'    => $oneOrMany($measuringSheet['norm_p063'] ?? '-'),
                                'Normdocmet' => $oneOrMany($method['view_gost_for_protocol'] ?? '-'),
                                'Normdoc_desc' => '',
                                'Values' => str_replace('.', ',', $measuringSheet['p063']),
                                'Value' => ($condition['type'] == "TU_sred" || $condition['type'] == "TU_sred3" || $condition['type'] == "TU_sred2" || $condition['type'] == "TU_sred4" || $condition['type'] == "TU_sred5") ? $resultValue['average_value'] : "-",
                                'Result' => !empty($measuringSheet['match_p063']) ? (($measuringSheet['match_p063'] == 1) ? 'Соответствует' : (($measuringSheet['match_p063'] == 2) ? 'Не соответствует' : '-')) : '-',
                                'id' => $k,
                                'selection_type' => $val['selection_type'],
                                'ugtp_desc' => $ugtpDesc,
                                'method_id' => $method['id'],
                                'ugtp_desc2' => $ugtpDesc2
                            ];
                        }

                        if ($measuringSheet['z10'] != '') {
                            $condition_sand = $gostModel->getCondition(1357);
                            $results[] = [
                                'Object' => $object,
                                'cipher' => $val['cipher'],
                                'custom_cipher' => $val['name_for_protocol'],
                                'Specification' => $method['name'],
                                'SpecificationTU' => !empty($measuringSheet['spec_z10']) ? $measuringSheet['spec_z10'] : '-',
                                'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                'Normdoc'    => $oneOrMany($measuringSheet['tech_z10'] ?? '-'),
                                'Normval'    => $oneOrMany($measuringSheet['norm_z10'] ?? '-'),
                                'Normdocmet' => $oneOrMany($method['view_gost_for_protocol'] ?? '-'),
                                'Normdoc_desc' => '',
                                'Values' => str_replace('.', ',', $measuringSheet['z10']),
                                'Value' => ($condition['type'] == "TU_sred" || $condition['type'] == "TU_sred3" || $condition['type'] == "TU_sred2" || $condition['type'] == "TU_sred4" || $condition['type'] == "TU_sred5") ? $resultValue['average_value'] : "-",
                                'Result' => !empty($measuringSheet['match_z10']) ? (($measuringSheet['match_z10'] == 1) ? 'Соответствует' : (($measuringSheet['match_z10'] == 2) ? 'Не соответствует' : '-')) : '-',
                                'id' => $k,
                                'selection_type' => $val['selection_type'],
                                'ugtp_desc' => $ugtpDesc,
                                'method_id' => $method['id'],
                                'ugtp_desc2' => $ugtpDesc2
                            ];
                        }

                        if ($measuringSheet['z5'] != '') {
                            $condition_sand = $gostModel->getCondition(1437);
                            $results[] = [
                                'Object' => $object,
                                'cipher' => $val['cipher'],
                                'custom_cipher' => $val['name_for_protocol'],
                                'Specification' => $method['name'],
                                'SpecificationTU' => !empty($measuringSheet['spec_z5']) ? $measuringSheet['spec_z5'] : '-',
                                'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                'Normdoc'    => $oneOrMany($measuringSheet['tech_z5'] ?? '-'),
                                'Normval'    => $oneOrMany($measuringSheet['norm_z5'] ?? '-'),
                                'Normdocmet' => $oneOrMany($method['view_gost_for_protocol'] ?? '-'),
                                'Normdoc_desc' => '',
                                'Values' => str_replace('.', ',', $measuringSheet['z5']),
                                'Value' => ($condition['type'] == "TU_sred" || $condition['type'] == "TU_sred3" || $condition['type'] == "TU_sred2" || $condition['type'] == "TU_sred4" || $condition['type'] == "TU_sred5") ? $resultValue['average_value'] : "-",
                                'Result' => !empty($measuringSheet['match_z5']) ? (($measuringSheet['match_z5'] == 1) ? 'Соответствует' : (($measuringSheet['match_z5'] == 2) ? 'Не соответствует' : '-')) : '-',
                                'id' => $k,
                                'selection_type' => $val['selection_type'],
                                'ugtp_desc' => $ugtpDesc,
                                'method_id' => $method['id'],
                                'ugtp_desc2' => $ugtpDesc2
                            ];
                        }

                        if ($measuringSheet['z016'] != '') {
                            $condition_sand = $gostModel->getCondition(1438);
                            $results[] = [
                                'Object' => $object,
                                'cipher' => $val['cipher'],
                                'custom_cipher' => $val['name_for_protocol'],
                                'Specification' => $method['name'],
                                'SpecificationTU' => !empty($measuringSheet['spec_z016']) ? $measuringSheet['spec_z016'] : '-',
                                'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                'Normdoc'    => $oneOrMany($measuringSheet['tech_z016'] ?? '-'),
                                'Normval'    => $oneOrMany($measuringSheet['norm_z016'] ?? '-'),
                                'Normdocmet' => $oneOrMany($method['view_gost_for_protocol'] ?? '-'),
                                'Normdoc_desc' => '',
                                'Values' => str_replace('.', ',', $measuringSheet['z016']),
                                'Value' => ($condition['type'] == "TU_sred" || $condition['type'] == "TU_sred3" || $condition['type'] == "TU_sred2" || $condition['type'] == "TU_sred4" || $condition['type'] == "TU_sred5") ? $resultValue['average_value'] : "-",
                                'Result' => !empty($measuringSheet['match_z016']) ? (($measuringSheet['match_z016'] == 1) ? 'Соответствует' : (($measuringSheet['match_z016'] == 2) ? 'Не соответствует' : '-')) : '-',
                                'id' => $k,
                                'selection_type' => $val['selection_type'],
                                'ugtp_desc' => $ugtpDesc,
                                'method_id' => $method['id'],
                                'ugtp_desc2' => $ugtpDesc2
                            ];
                        }

                        //$this->pre($measuringSheet['in_protocol']);
                        $table = [];
                        foreach ($measuringSheet['in_protocol'] as $key) {
                            if ($measuringSheet['p063'] != '' && in_array($key, [0, 1])) {
                                continue;
                            }
                            $zern = $materialModel->getSieveAndNorm($measuringSheet['zern']);
                            $table = [
                                'id' => $k,
                                'name_table'      => '${table_zern}',
                                'num_table'       => 2,
                                'a'               => [],
                                'p'               => [],
                                'norm'            => [],
                                'title'           => [],
                                'name'            => $zern['NAME'],
                                'a_in_protocol'   => $measuringSheet['a_in_protocol'],
                                'p_in_protocol'   => $measuringSheet['p_in_protocol'],
                                'req_in_protocol' => $measuringSheet['req_in_protocol'],
                                'initial_mass'    => $measuringSheet['initial_mass'],
                                'name_material'   => $object,
                                'cipher'          => $materialInfo['cipher'],
                                'method'          => [
                                    'view' => $methodInfo['view_gost_for_protocol'],
                                    'name' => $methodInfo['mp_name'],
                                    'unit' => $methodInfo['unit_rus']
                                ],
                            ];
                            foreach ($measuringSheet['in_protocol'] as $key) {
                                if ($measuringSheet['p063'] != '' && in_array($key, [0, 1])) {
                                    continue;
                                }
                                $table['a'][]     = str_replace('.', ',', $measuringSheet['a'][$key]);
                                $table['p'][]     = str_replace('.', ',', $measuringSheet['p'][$key]);
                                $table['norm'][]  = $measuringSheet['norm'][$key];
                                $table['title'][] = $measuringSheet['title'][$key];
                            }
                        }
                        $tableZern[] = $table;

                        //						$this->pre($tableZern);
                    } elseif ($measuringSheet['type'] == 'sred') {
                        $eol = '<w:br/>';
                        //						$this->pre($measuringSheet);
                        // Если фактическое значение пустое, то невыводим в протокол
                        if ($actualValue === '' || !isset($actualValue)) {
                            continue;
                        }

                        //                        $this->pre($measuringSheet['actual_value']);

                        if ($measuringSheet['is_only_single_values']) {
                            $tableData['sred_only']['name_table'] = '${table_sred}';

                            $tableData['sred_only'][] = [
                                'Object' => $object,
                                'cipher' => $val['cipher'],
                                'custom_cipher' => $val['name_for_protocol'],
                                'Specification' => $method['name'],
                                'SpecificationTU' => $this->buildSpecTuValue($condList, $condition),
                                'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                'Normdoc' => $this->buildNormDocValue($condList, $condition),
                                'Normval' => $this->buildNormValValue($condList, $val, $key, $protocol, $resultValue, $normval),
                                'Normdocmet' => $method['view_gost_for_protocol'],
                                'Normdoc_desc' => '',
                                'SingleValues' => $this->joinDocumentValues(str_replace('.', ',', $measuringSheet['actual_value'] ?? ''), $eol),
                                'Value' => "-",
                                'Values' => "-",
                                'Result' => $matchValue,
                                'id' => $k,
                                'selection_type' => $val['selection_type'],
                                'ugtp_desc' => $ugtpDesc,
                                'method_id' => $method['id'],
                                'ugtp_desc2' => $ugtpDesc2
                            ];

                            // Данные для упрощённого протокола с единичными и без единичных значений
                            $protocolShort = $protocolInformation['protocol_type'] == 34 || $protocolInformation['protocol_type'] == 33;
                            if ($protocolShort) {
                                $results[] = [
                                    'Object' => $object,
                                    'cipher' => $val['cipher'],
                                    'custom_cipher' => $val['name_for_protocol'],
                                    'Specification' => $method['name'],
                                    'SpecificationTU' => $this->buildSpecTuValue($condList, $condition),
                                    'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                    'Normdoc' => $this->buildNormDocValue($condList, $condition),
                                    'Normval' => $this->buildNormValValue($condList, $val, $key, $protocol, $resultValue, $normval),
                                    'Normdocmet' => $method['view_gost_for_protocol'],
                                    'Normdoc_desc' => '',
                                    //                                    'SingleValues' => $this->joinDocumentValues(str_replace('.', ',', $measuringSheet['actual_value'] ?? ''), $eol),
                                    'SingleValues' => $this->joinDocumentValues(str_replace('.', ',', $measuringSheet['actual_value'] ?? ''), '  <w:br/>  '),
                                    'Value' => "-",
                                    'Values' => "-",
                                    'Result' => $matchValue,
                                    'id' => $k,
                                    'method_id' => $method['id'],
                                    'selection_type' => $val['selection_type'],
                                    'ugtp_desc' => $ugtpDesc,
                                    'ugtp_desc2' => $ugtpDesc2
                                ];
                            }
                        }
                        // Данные для отдельной таблицы с единичными значениями, если отмечен checkbox "Выводить единичные значения в протокол?"
                        else if ($measuringSheet['is_single_values']) {
                            $tableData['sred']['name_table'] = '${table_sred}';

                            $tableData['sred'][] = [
                                'Object' => $object,
                                'cipher' => $val['cipher'],
                                'custom_cipher' => $val['name_for_protocol'],
                                'Specification' => $method['name'],
                                'SpecificationTU' => $this->buildSpecTuValue($condList, $condition),
                                'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                'Normdoc' => $this->buildNormDocValue($condList, $condition),
                                'Normval' => $this->buildNormValValue($condList, $val, $key, $protocol, $resultValue, $normval),
                                'Normdocmet' => $method['view_gost_for_protocol'],
                                'Normdoc_desc' => '',
                                'SingleValues' => $this->joinDocumentValues(str_replace('.', ',', $measuringSheet['actual_value'] ?? ''), $eol),
                                'Value' => ($condition['type'] == "TU_sred"
                                    || $condition['type'] == "TU_sred3"
                                    || $condition['type'] == "TU_sred2"
                                    || $condition['type'] == "TU_sred4"
                                    || $condition['type'] == "TU_sred5"
                                ) ?
                                    number_format($resultValue['average_value'], $measuringSheet['decimal_places'], ',', '') : "-",
                                'Values' => $actualValue,
                                'Result' => $matchValue,
                                'id' => $k,
                                'selection_type' => $val['selection_type'],
                                'ugtp_desc' => $ugtpDesc,
                                'method_id' => $method['id'],
                                'ugtp_desc2' => $ugtpDesc2
                            ];

                            // Данные для упрощённого протокола с единичными и без единичных значений
                            $protocolShort = $protocolInformation['protocol_type'] == 34 || $protocolInformation['protocol_type'] == 33;
                            if ($protocolShort) {
                                $results[] = [
                                    'Object' => $object,
                                    'cipher' => $val['cipher'],
                                    'custom_cipher' => $val['name_for_protocol'],
                                    'Specification' => $method['name'],
                                    'SpecificationTU' => $this->buildSpecTuValue($condList, $condition),
                                    'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                    'Normdoc' => $this->buildNormDocValue($condList, $condition),
                                    'Normval' => $this->buildNormValValue($condList, $val, $key, $protocol, $resultValue, $normval),
                                    'Normdocmet' => $method['view_gost_for_protocol'],
                                    'Normdoc_desc' => '',
                                    //                                    'SingleValues' => $this->joinDocumentValues(str_replace('.', ',', $measuringSheet['actual_value'] ?? ''), $eol),
                                    'SingleValues' => $this->joinDocumentValues(str_replace('.', ',', $measuringSheet['actual_value'] ?? ''), '  <w:br/>  '),
                                    'Value' => ($condition['type'] == "TU_sred"
                                        || $condition['type'] == "TU_sred3"
                                        || $condition['type'] == "TU_sred2"
                                        || $condition['type'] == "TU_sred4"
                                        || $condition['type'] == "TU_sred5"
                                    ) ?
                                        number_format($resultValue['average_value'], $measuringSheet['decimal_places'], ',', '') : "-",
                                    'Values' => $actualValue,
                                    'Result' => $matchValue,
                                    'id' => $k,
                                    'selection_type' => $val['selection_type'],
                                    'ugtp_desc' => $ugtpDesc,
                                    'method_id' => $method['id'],
                                    'ugtp_desc2' => $ugtpDesc2
                                ];
                            }
                            //                            $this->pre($results);
                        } else { // если не отмечен checkbox "Выводить единичные значения в протокол?", данные без единичных значений для вывода в таблицу результатов
                            $condition = $val['gosts']['condition'][$key] ?? [];
                            $condList  = $val['gosts']['conditions_list'][$key] ?? [];
                            if (empty($condList) && !empty($condition)) {
                                $condList = [$condition];
                            }

// "дефолт" как раньше (если не подменяем на norm_comment)
                            $normativeValue = !empty($resultValue['normative_value'])
                                ? trim(htmlspecialchars_decode($resultValue['normative_value']))
                                : '-';

                            $defaultNormval = ($protocol['DEAL_ID'] >= 1)
                                ? ($val['normative_val'][$key] ?? '-')
                                : $normativeValue;

                            if (is_array($defaultNormval)) {
                                $defaultNormval = $defaultNormval[0] ?? '-';
                            }

// normative_val_list -> плоский массив строк
                            $rawNormValList = $val['normative_val_list'][$key] ?? [];
                            if (empty($rawNormValList) && !empty($val['normative_val'][$key])) {
                                $rawNormValList = $val['normative_val'][$key];
                            }
                            if (is_array($rawNormValList) && count($rawNormValList) === 1 && is_array($rawNormValList[0])) {
                                $rawNormValList = $rawNormValList[0]; // [[a,b]] -> [a,b]
                            }
                            if (is_string($rawNormValList)) {
                                $rawNormValList = [$rawNormValList];
                            }
                            if (!is_array($rawNormValList)) {
                                $rawNormValList = [];
                            }

// собираем Normdoc[] и Normval[] синхронно (с norm_comment)
                            $normDocList = [];
                            $normValList = [];

                            foreach ($condList as $i => $c) {

                                // Normdoc[]
                                if (empty($c['reg_doc'])) {
                                    $normDocList[] = '-';
                                } else {
                                    $normDocList[] = $c['reg_doc']
                                        . (!empty($c['year'])   ? '-' . $c['year']   : '')
                                        . (!empty($c['clause']) ? ' ' . $c['clause'] : '');
                                }

                                // Normval[] — учитываем norm_comment
                                if (empty($c['is_manual']) && !empty($c['is_output'])) {
                                    $nv = !empty($c['norm_comment']) ? $c['norm_comment'] : '-';
                                } else {
                                    $nv = $rawNormValList[$i] ?? $defaultNormval;
                                    $nv = ($nv === null || $nv === '') ? '-' : $nv;
                                }

                                $normValList[] = $nv;
                            }

// если условий нет вообще
                            if (empty($normDocList)) {
                                $normDocList = ['-'];
                                $normValList = ['-'];
                            }

// выравниваем длины (на всякий случай)
                            $cnt = max(count($normDocList), count($normValList), 1);
                            $normDocList = array_pad($normDocList, $cnt, '-');
                            $normValList = array_pad($normValList, $cnt, '-');

                            $normDocMetList = array_fill(0, $cnt, $method['view_gost_for_protocol'] ?? '-');
                            $results[] = [
                                'Object' => $object,
                                'cipher' => $val['cipher'],
                                'custom_cipher' => $val['name_for_protocol'],
                                'Specification' => $method['name'],
                                'SpecificationTU' => $this->buildSpecTuValue($condList, $condition),
                                'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                                'Normdoc'    => $normDocList,
                                'Normval'    => $normValList,
                                'Normdocmet' => $normDocMetList,
                                'Normdoc_desc' => '',
                                //'SingleValues' => '-',
                                'Values' => $actualValue,
                                'method_id' => $method['id'],
                                'Value' => ($condition['type'] == "TU_sred" || $condition['type'] == "TU_sred3" || $condition['type'] == "TU_sred2" || $condition['type'] == "TU_sred4" || $condition['type'] == "TU_sred5") ? $resultValue['average_value'] : "-",
                                'Result' => $matchValue,
                                'id' => $k,
                                'selection_type' => $val['selection_type'],
                                'ugtp_desc' => $ugtpDesc,
                                'ugtp_desc2' => $ugtpDesc2
                            ];
                        }
                    } elseif ($measuringSheet['type'] == 'frost') { // Морозостойкость
                        $sheet = $ResultModel->getMeasurement($method['measurement_id']);

                        $frost['name_table'] = '${table_frost}';
                        $eol = '<w:br/>';
                        $isIntermediate = isset($measuringSheet['ratio1']) && $measuringSheet['ratio1'] === '0';

                        //Убераем пустые поля, чтобы не выводить в протокол
                        $controlStrength1 = array_diff($measuringSheet['control_strength1'], ['']);
                        $controlStrength2 = array_diff($measuringSheet['control_strength2'], ['']);
                        $mainStrength1 = array_diff($measuringSheet['main_strength1'], ['']);
                        $mainStrength2 = array_diff($measuringSheet['main_strength2'], ['']);

                        $cycle = $isIntermediate ? $measuringSheet['cycle_intermediate'] : $measuringSheet['cycle_control'];
                        $normdocmet = $method['view_gost_for_protocol'] . $eol . $cycle . " циклов";
                        $ed = $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'];
                        $controlDamage = $isIntermediate ? $measuringSheet['control_damage1'] : $measuringSheet['control_damage2'];
                        $mainDamage = $isIntermediate ? $measuringSheet['main_damage1'] : $measuringSheet['main_damage2'];
                        $controlMass = $isIntermediate ? $measuringSheet['control_mass1'] : $measuringSheet['control_mass2'];
                        $mainMass = $isIntermediate ? $measuringSheet['main_mass1'] : $measuringSheet['main_mass2'];
                        //                        $controlStrength = $isIntermediate ? implode($eol, $measuringSheet['control_strength1']) :
                        //                            implode($eol, $measuringSheet['control_strength2']);
                        //                        $mainStrength = $isIntermediate ? implode($eol, $measuringSheet['main_strength1']) :
                        //                            implode($eol, $measuringSheet['main_strength2']);
                        $controlStrength = $isIntermediate ? implode($eol, $controlStrength1) :
                            implode($eol, $controlStrength2);
                        $mainStrength = $isIntermediate ? implode($eol, $mainStrength1) :
                            implode($eol, $mainStrength2);
                        $controlMedium = $isIntermediate ? $measuringSheet['control_medium1'] : $measuringSheet['control_medium2'];
                        $mainMedium = $isIntermediate ? $measuringSheet['main_medium1'] : $measuringSheet['main_medium2'];
                        $controlBottomLine = $isIntermediate ? $measuringSheet['control_bottom_line1'] : $measuringSheet['control_bottom_line2'];
                        $mainBottomLine = $isIntermediate ? $measuringSheet['main_bottom_line1'] : $measuringSheet['main_bottom_line2'];
                        $ratio = $isIntermediate ? $measuringSheet['ratio1'] : $measuringSheet['ratio2'];
                        $com = $measuringSheet['com'];

                        $markName = $sheet['initial_data'][$measuringSheet['mark']]['mark'] ?? '';

                        if ($ratio === '1') {
                            $tested = 'выдержали';
                            $match = 'соответствуют';
                            $ratioName = 'соблюдается';
                        } else {
                            $tested = 'не выдержали';
                            $match = 'не соответствуют';
                            $ratioName = 'не соблюдается';
                        }

                        $frost['Object'] = $object;
                        $frost['Normdocmet'] = $normdocmet;
                        $frost['Ed'] = $ed;
                        $frost['ControlDamage'] = $controlDamage;
                        $frost['MainDamage'] = $mainDamage;
                        $frost['ControlMass'] = $controlMass;
                        $frost['MainMass'] = $mainMass;
                        $frost['ControlStrength'] = $controlStrength;
                        $frost['MainStrength'] = $mainStrength;
                        $frost['ControlMedium'] = $controlMedium;
                        $frost['MainMedium'] = $mainMedium;
                        $frost['ControlBottomLine'] = $controlBottomLine;
                        $frost['MainBottomLine'] = $mainBottomLine;
                        $frost['Ratio'] = $ratioName;
                        $frost['Tested'] = $tested;
                        $frost['Match'] = $match;
                        $frost['Mark'] = $markName;
                        $frost['umtr_id'] = $k;
                        $frost['com'] = $com;
                    } elseif ($measuringSheet['type'] == 'deformation') { // Морозостойкость
                        $deformationValues = $measuringSheet['deformation_values'];
                        $materialInfo = $gostModel->getMaterialByUgtpId($measuringSheet['ugtp_id']);
                        $table = [
                            'id'              => $k,
                            'name_table'      => '${table_deformation}',
                            'Object'          => $object,
                            'Specification'   => $method['name'],
                            'SpecificationTU' => $this->buildSpecTuValue($condList, $condition),
                            'Ed'              => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                            'Normdoc'         => $this->buildNormDocValue($condList, $condition),
                            'Normval'         => $this->buildNormValValue($condList, $val, $key, $protocol, $resultValue, $normval),
                            'Normdocmet'      => $method['view_gost_for_protocol'],
                            'value'           => [],
                            'difference'      => [],
                            'com'             => $measuringSheet['com'] ?? '',
                            'cipher'             => $materialInfo['cipher'] ?? '',
                        ];

                        for ($i = 1; $i <= 11; $i++) {
                            $table['value'][] = $deformationValues[$i]['value'] ?? '';
                            $table['difference'][] = $deformationValues[$i]['difference'] ?? '';
                        }
                        $deformation[] = $table;
                    } elseif ($measuringSheet['type'] == 'asphalt') {
                        //$this->pre($measuringSheet);
                        //$tableZern = [];
                        $methodInfo = $methodModel->get($measuringSheet['method_id']);
                        $materialInfo = $gostModel->getMaterialByUgtpId($measuringSheet['ugtp_id']);
                        $table = [];
                        foreach ($measuringSheet['in_protocol'] as $key) {
                            $zern = $materialModel->getSieveAndNorm($measuringSheet['zern']);
                            $table = [
                                'id' => $k,
                                'name_table'      => '${table_zern}',
                                'type'            => 'asphalt',
                                'num_table'       => 2,
                                'fp'              => [],
                                'a'               => [],
                                'p'               => [],
                                'req'             => [],
                                'norm'            => [],
                                'title'           => [],
                                'name'            => $zern['NAME'],
                                'a_in_protocol'   => $measuringSheet['a_in_protocol'],
                                'p_in_protocol'   => $measuringSheet['p_in_protocol'],
                                'fp_in_protocol'   => $measuringSheet['fp_in_protocol'],
                                'recept_in_protocol' => $measuringSheet['recept_in_protocol'],
                                'r'                => [],
                                'req_in_protocol' => $measuringSheet['req_in_protocol'],
                                'initial_mass'    => $measuringSheet['initial_mass'],
                                'name_material'   => $materialInfo['NAME'],
                                'group_material'   => $materialInfo['group_name'],
                                'cipher'          => $materialInfo['cipher'],
                                'method'          => [
                                    'view' => $methodInfo['view_gost_for_protocol'],
                                    'name' => $methodInfo['mp_name'],
                                    'unit' => $methodInfo['unit_rus']
                                ],
                            ];
                            foreach ($measuringSheet['in_protocol'] as $key) {
                                $table['fp'][]     = str_replace('.', ',', $measuringSheet['fp'][$key]);
                                $table['a'][]     = str_replace('.', ',', $measuringSheet['a'][$key]);
                                $table['p'][]     = str_replace('.', ',', $measuringSheet['p'][$key]);
                                $table['req'][]     = str_replace('.', ',', $measuringSheet['norm'][$key]);
                                $table['r'][]     = str_replace('.', ',', $measuringSheet['r'][$key]);
                                $table['norm'][]  = $measuringSheet['norm'][$key];
                                $table['title'][] = $measuringSheet['title'][$key];
                            }
                            //                            $tableZern['name_table'] = '${table_zern}';
                            //                            $tableZern['type'] = 'asphalt';
                            //                            $tableZern['num_table'] = 2;
                            //                            $tableZern['fp'][] = str_replace('.', ',', $measuringSheet['fp'][$key]);
                            //                            $tableZern['p'][] = str_replace('.', ',', $measuringSheet['p'][$key]);
                            //                            $tableZern['a'][] = str_replace('.', ',', $measuringSheet['a'][$key]);
                            //                            $tableZern['req'][] = str_replace('.', ',', $measuringSheet['norm'][$key]);
                            //                            $tableZern['a_in_protocol'] = $measuringSheet['a_in_protocol'];
                            //                            $tableZern['p_in_protocol'] = $measuringSheet['p_in_protocol'];
                            //                            $tableZern['fp_in_protocol'] = $measuringSheet['fp_in_protocol'];
                            //                            $tableZern['recept_in_protocol'] = $measuringSheet['recept_in_protocol'];
                            //                            $tableZern['req_in_protocol'] = $measuringSheet['req_in_protocol'];
                            //                            $tableZern['r'][] = str_replace('.', ',', $measuringSheet['r'][$key]);
                            //                            $tableZern['norm'][] = $measuringSheet['norm'][$key];
                            //                            $tableZern['title'][] = $measuringSheet['title'][$key];
                            //                            $tableZern['name'] = $zern['NAME'];
                            //                            $tableZern['initial_mass'] = $measuringSheet['initial_mass'];
                            //                            $tableZern['name_material'] = $materialInfo['NAME'];
                            //                            $tableZern['group_material'] = $materialInfo['group_name'];
                            //                            $tableZern['cipher'] = $materialInfo['cipher'];
                            //                            $tableZern['method'] = [
                            //                                'view' => $methodInfo['view_gost_for_protocol'],
                            //                                'name' => $methodInfo['mp_name'],
                            //                                'unit' => $methodInfo['unit_rus']
                            //                            ];
                        }
                        $tableZern[] = $table;
                    } elseif (in_array($measuringSheet['type'], ['concrete_strength_17624_7', 'actual_class_18105_8_4_1'])) {
                        // Проверяем, выбрана ли расчетная документация
                        // (для фактического класса бетона может быть выбрана прочность бетона)
                        $hasDesignCalculation  = !empty($measuringSheet['design_calculation']);
                        if ($hasDesignCalculation) {
                            $measuringSheet = $requirementModel->getGostToProbe($measuringSheet['design_calculation'])['measuring_sheet'];
                        }

                        $twentyEight = 28;
                        $scheme = $measuringSheet['scheme'] ?? '';
                        $measurementId = $measuringSheet['measurement_id'] ?? '';
                        $eol = '<w:br/>';

                        if ($scheme === 'v') {
                            $measurement = $nkModel->getGraduation($measurementId);
                            //							$this->pre($measurement);
                            $dir = UPLOAD_DIR . "/plot/{$measurementId}";
                            $files = $requestModel->getFilesFromDir($dir);
                            $chartName = end($files);

                            $tableData['gradation'][$measurementId] = [
                                'table_name' => '${gradation_' . $measurementId . '}',
                                'plot_name' => '${plot_' . $measurementId . '}',
                                'Names' => implode('; ', array_filter($measurement['data']['name'])),
                                'Mean' => $this->formatNumber($measurement['data']['mean']),
                                'ShearStrength' => $this->formatNumber($measurement['data']['shear_strength']),
                                'GradationStrength' => $this->formatNumber($measurement['data']['gradation_strength']),
                                'Condition' => $this->formatNumber($measurement['data']['condition']),
                                'MeasuringDevice' => $measurement['data']['measuring_device'],
                                'Comment' => str_replace(PHP_EOL, $eol, $measurement['data']['comment']),
                                'Note' => $measurement['data']['note'],
                                'Description' => str_replace(PHP_EOL, $eol, $measurement['data']['description']),
                                'PlotPath' => $dir . '/' . $chartName,
                                //'name_plot' => '${chart_'.$measurementId.'}',
                                //'Chart' => $dir .'/'. $chartName
                            ];
                        } elseif ($scheme === 'g') {
                            $tableData['gradation'][$measurementId] = [
                                'table_name' => '${gradation_' . $measurementId . '}',
                                'plot_name' => '',
                                'NameForProtocol' => $measuringSheet['name_for_protocol'],
                                'DirectMethod' => $this->formatNumber($measuringSheet['direct_method']),
                                'IndirectMethod' => $this->formatNumber($measuringSheet['indirect_method']),
                                'RatioValue' => $this->formatNumber($measuringSheet['ratio_value']),
                                'Description' => str_replace(PHP_EOL, $eol, $measuringSheet['description']),
                                'PlotPath' => '',
                                //'name_plot' => '',
                                //'Chart' => ''
                            ];
                        }

                        if (!$hasDesignCalculation) {
                            $ugtpId = $measuringSheet['ugtp_id'];
                            // Обозначение "Отрыв со скалыванием"
                            $protocolInformation['Designation2'] = $measuringSheet['designation_2'] ?? '';
                            $protocolInformation['Decoding2'] = $measuringSheet['decoding_2'] ?? '';
                            // Обозначение "Косвенный метод"
                            $protocolInformation['Designation1'] = $measuringSheet['designation_1'];
                            $protocolInformation['Decoding1'] = $measuringSheet['decoding_1'];

                            // Схема участков
                            $tableData['drawing'][$ugtpId] = [
                                'table_name' => '${table_drawing_' . $ugtpId . '}',
                                'path' => UPLOAD_DIR . "/result/measurement/{$ugtpId}/{$measuringSheet['drawing']}",
                            ];


                            // Дата бетонирования*
                            $protocolInformation['сoncretingDate'] = date('d.m.Y', strtotime($measuringSheet['сoncreting_date']));
                            // Нормативный документ, устанавливающий требования к объекту испытаний
                            $protocolInformation['normDoc'] = $measuringSheet['cipher'] . '*.';
                            // Адрес места осуществления деятельности
                            $protocolInformation['address'] = $measuringSheet['address'];
                            $protocolInformation['address'] = str_replace('  ', ' ', $protocolInformation['address']);
                            // Условия проведения испытаний: температура воздуха
                            $protocolInformation['tIspit'] = $protocol['TEMP_O'] == $protocol['TEMP_TO_O'] ?
                                $this->formatTemperature(number_format($protocol['TEMP_O'], 1, ',', '')) . " " :
                                $this->formatTemperature(number_format($protocol['TEMP_O'], 1, ',', '')) . " - " . $this->formatTemperature(number_format($protocol['TEMP_TO_O'], 1, ',', ''));
                        }

                        // Нормативная(проектная) документация
                        if ($hasDesignCalculation) {
                            $normdoc = $measuringSheet['cipher'];
                        } else {
                            $normdoc = !empty($condition['reg_doc']) ? $condition['reg_doc'] . (!empty($condition['year']) ? '-' . $condition['year'] : '') : '-';
                        }

                        // Нормативное значение
                        if ($hasDesignCalculation) { // Если есть "Класс бетона", то выводим его иначе нормативное значение
                            $normval = 'B' . $measuringSheet['class'];
                        }

                        // Фактическое значение характеристики конструкции
                        $value = $hasDesignCalculation
                            ? 'B' . abs($measuringSheet['concrete_class'])
                            : $measuringSheet['result_value'];

                        // Соответствие
                        if ($hasDesignCalculation) {
                            $textMatch = (int)$measuringSheet['percent'] > (int)$measuringSheet['class'] ? 'Соответствует ' : 'Не нормируется';
                            $match = (int)$measuringSheet['day_to_test'] < $twentyEight ? "{$measuringSheet['percent']}%" : $textMatch;
                        } else {
                            $match = '-';
                        }

                        $tableData['nk'][$k]['name_table'] = '${table_nk_' . $k . '}';

                        if ($scheme === 'g') {
                            $singleValues = $hasDesignCalculation ? '-' :
                                $this->joinDocumentValues($this->formatNumber($measuringSheet['adjusted_value'] ?? ''), $eol);
                        } else {
                            $singleValues = $hasDesignCalculation ? '-' :
                                $this->joinDocumentValues($this->formatNumber($measuringSheet['single_values'] ?? ''), $eol);
                        }

                        $tableData['nk'][$k][] = [
                            'Object' => $val['name_for_protocol'],
                            'Date' => !empty($measuringSheet['сoncreting_date']) ? date('d.m.Y', strtotime($measuringSheet['сoncreting_date'])) : '',
                            'Specification' => $method['name'],
                            'SpecificationTU' => !empty($condition['measured_properties_name']) ? $condition['measured_properties_name'] : '-',
                            'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                            'Normdoc' => $normdoc,
                            'Normval' => $normval,
                            'Normdocmet' => $method['view_gost_for_protocol'],
                            'Normdoc_desc' => '',
                            'SingleValues' => $singleValues,
                            'Values' => $this->formatNumber($value),
                            'Result' => $match,
                            'Comment' => $measuringSheet['comment'],
                            'id' => $k,
                            'Meas' => $measuringSheet,
                        ];

                        // Не выводим фактический класс бетона
                        //if ($hasDesignCalculation && $scheme === 'g') {
                        //    array_pop($tableData['nk'][$k]);
                        //}

                    } else {
                        $condition = $val['gosts']['condition'][$key] ?? [];

                        $condList = $val['gosts']['conditions_list'][$key] ?? [];
                        if (empty($condList) && !empty($condition)) {
                            $condList = [$condition];
                        }

// --- "дефолтный" normval как раньше (если не текст из norm_comment) ---
                        $normativeValue = !empty($resultValue['normative_value'])
                            ? trim(htmlspecialchars_decode($resultValue['normative_value']))
                            : '-';

                        $defaultNormval = ($protocol['DEAL_ID'] >= 1)
                            ? ($val['normative_val'][$key] ?? '-')
                            : $normativeValue;

// на всякий случай, если вдруг прилетит массив
                        if (is_array($defaultNormval)) {
                            $defaultNormval = $defaultNormval[0] ?? '-';
                        }

// --- нормализуем normative_val_list к виду: [0 => '...', 1 => '...'] ---
                        $rawNormValList = $val['normative_val_list'][$key] ?? [];
                        if (is_array($rawNormValList) && count($rawNormValList) === 1 && is_array($rawNormValList[0])) {
                            $rawNormValList = $rawNormValList[0]; // расплющили [[a,b]] -> [a,b]
                        }
                        if (is_string($rawNormValList)) {
                            $rawNormValList = [$rawNormValList];
                        }
                        if (!is_array($rawNormValList)) {
                            $rawNormValList = [];
                        }

// --- собираем списки ---
                        $normDocList = [];
                        $normValList = [];

                        foreach ($condList as $i => $c) {

                            // Normdoc[]
                            if (empty($c['reg_doc'])) {
                                $normDocList[] = '-';
                            } else {
                                $normDocList[] = $c['reg_doc']
                                    . (!empty($c['year'])   ? '-' . $c['year']   : '')
                                    . (!empty($c['clause']) ? ' ' . $c['clause'] : '');
                            }

                            // Normval[] — ВАША СТАРАЯ ЛОГИКА, но для каждого condition
                            if (empty($c['is_manual']) && !empty($c['is_output'])) {
                                // "Текст нормативного значения по ГОСТу" -> norm_comment
                                $nv = !empty($c['norm_comment']) ? $c['norm_comment'] : '-';
                            } else {
                                // иначе берём из normative_val_list (если есть для этого i), иначе как раньше default
                                $nv = $rawNormValList[$i] ?? $defaultNormval;
                                $nv = ($nv === null || $nv === '') ? '-' : $nv;
                            }

                            $normValList[] = $nv;
                        }

// если вообще нет условий
                        if (empty($normDocList)) {
                            $normDocList = ['-'];
                            $normValList = ['-'];
                        }

// выравниваем длины
                        $cnt = max(count($normDocList), count($normValList), 1);
                        $normDocList = array_pad($normDocList, $cnt, '-');
                        $normValList = array_pad($normValList, $cnt, '-');

// Normdocmet[] той же длины
                        $normDocMetList = array_fill(0, $cnt, $method['view_gost_for_protocol'] ?? '-');
                        $results[] = [
                            'Object' => $object,
                            'cipher' => $val['cipher'],
                            'custom_cipher' => $val['material_name'],
                            'Specification' => $method['name'],
                            'SpecificationTU' => $this->buildSpecTuValue($condList, $condition),
                            'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                            'Normdoc'    => $normDocList,
                            'Normval'    => $normValList,
                            'Normdocmet' => $normDocMetList,
                            'Normdoc_desc' => '',
                            'Values' => is_numeric($actualValue) ? round(str_replace(',', '.', $actualValue), $method['decimal_places'], PHP_ROUND_HALF_UP) : $actualValue,
                            'Value' => ($condition['type'] == "TU_sred" || $condition['type'] == "TU_sred3" || $condition['type'] == "TU_sred2" || $condition['type'] == "TU_sred4" || $condition['type'] == "TU_sred5") ? $resultValue['average_value'] : "-",
                            'Result' => $matchValue,
                            'id' => $k,
                            'selection_type' => $val['selection_type'],
                            'ugtp_desc' => $ugtpDesc,
                            'method_id' => $method['id'],
                            'ugtp_desc2' => $ugtpDesc2
                        ];
                    }
                } else {
                    $condition = $val['gosts']['condition'][$key] ?? [];

                    $condList = $val['gosts']['conditions_list'][$key] ?? [];
                    if (empty($condList) && !empty($condition)) {
                        $condList = [$condition];
                    }

// --- "дефолтный" normval как раньше (если не текст из norm_comment) ---
                    $normativeValue = !empty($resultValue['normative_value'])
                        ? trim(htmlspecialchars_decode($resultValue['normative_value']))
                        : '-';

                    $defaultNormval = ($protocol['DEAL_ID'] >= 1)
                        ? ($val['normative_val'][$key] ?? '-')
                        : $normativeValue;

// на всякий случай, если вдруг прилетит массив
                    if (is_array($defaultNormval)) {
                        $defaultNormval = $defaultNormval[0] ?? '-';
                    }

// --- нормализуем normative_val_list к виду: [0 => '...', 1 => '...'] ---
                    $rawNormValList = $val['normative_val_list'][$key] ?? [];
                    if (is_array($rawNormValList) && count($rawNormValList) === 1 && is_array($rawNormValList[0])) {
                        $rawNormValList = $rawNormValList[0]; // расплющили [[a,b]] -> [a,b]
                    }
                    if (is_string($rawNormValList)) {
                        $rawNormValList = [$rawNormValList];
                    }
                    if (!is_array($rawNormValList)) {
                        $rawNormValList = [];
                    }

// --- собираем списки ---
                    $normDocList = [];
                    $normValList = [];

                    foreach ($condList as $i => $c) {

                        // Normdoc[]
                        if (empty($c['reg_doc'])) {
                            $normDocList[] = '-';
                        } else {
                            $normDocList[] = $c['reg_doc']
                                . (!empty($c['year'])   ? '-' . $c['year']   : '')
                                . (!empty($c['clause']) ? ' ' . $c['clause'] : '');
                        }

                        // Normval[] — ВАША СТАРАЯ ЛОГИКА, но для каждого condition
                        if (empty($c['is_manual']) && !empty($c['is_output'])) {
                            // "Текст нормативного значения по ГОСТу" -> norm_comment
                            $nv = !empty($c['norm_comment']) ? $c['norm_comment'] : '-';
                        } else {
                            // иначе берём из normative_val_list (если есть для этого i), иначе как раньше default
                            $nv = $rawNormValList[$i] ?? $defaultNormval;
                            $nv = ($nv === null || $nv === '') ? '-' : $nv;
                        }

                        $normValList[] = $nv;
                    }

// если вообще нет условий
                    if (empty($normDocList)) {
                        $normDocList = ['-'];
                        $normValList = ['-'];
                    }

// выравниваем длины
                    $cnt = max(count($normDocList), count($normValList), 1);
                    $normDocList = array_pad($normDocList, $cnt, '-');
                    $normValList = array_pad($normValList, $cnt, '-');

// Normdocmet[] той же длины
                    $normDocMetList = array_fill(0, $cnt, $method['view_gost_for_protocol'] ?? '-');
                    if ($actualValue || strval($actualValue) == "0") {
                        $count_val++;
                        if (!empty($val['name_for_protocol'])) {
                            $val['material_name'] = $val['name_for_protocol'];
                        }
                        $results[] = [
                            'Object' => $object,
                            'cipher' => $val['cipher'],
                            'custom_cipher' => $val['material_name'],
                            'Specification' => $method['name'],
                            'SpecificationTU' => $this->buildSpecTuValue($condList, $condition),
                            'Ed' => $method['unit_fsa_id'] == 804 ? '-' : $method['unit_rus'],
                            'Normdoc'    => $normDocList,
                            'Normval'    => $normValList,
                            'Normdocmet' => $normDocMetList,
                            'method_id' => $method['id'],
                            'Normdoc_desc' => '',
                            'Values' => $actualValue,
                            'SingleValues2' => $singleValue2,
                            'Value' => ($condition['type'] == "TU_sred"
                                || $condition['type'] == "TU_sred3"
                                || $condition['type'] == "TU_sred2"
                                || $condition['type'] == "TU_sred4"
                                || $condition['type'] == "TU_sred5") ?
                                $resultValue['average_value'] : "-",
                            'Result' => $matchValue,
                            'id' => $k,
                            'selection_type' => $val['selection_type'],
                            'ugtp_desc' => $ugtpDesc,
                            'ugtp_desc2' => $ugtpDesc2
                        ];
                    }
                }
            }

            if ($protocol['NO_COMPLIANCE']) {
                $results['no_compliance'] = 1;
            } else {
                $results['no_compliance'] = 0;
            }
            $results['count'][$k] = $count_val;
            $results['name_table'] = '${table_result}';

            $groupedByCipher = [];

            foreach ($results as $key => $item) {
                if (!is_array($item)) {
                    continue;
                }

                $cipher = $item['cipher'];
                if (!isset($groupedByCipher[$cipher])) {
                    $groupedByCipher[$cipher] = [];
                }

                $groupedByCipher[$cipher][] = $item;
            }

            $tableResults = array_values($groupedByCipher);
        }
        //$this->pre($tableZern);
        if (!$protocolInformation['automatic_comments']) {
            if ($needBiggest && $needSmaller) {
                $protocolInformation['dopInfo'] = "- < - менее нижнего предела обнаружения.\n- > - более верхнего предела обнаружения.\n" . $protocolInformation['dopInfo'];
                $protocolInformation['dopInfo1'] = "- < - менее нижнего предела обнаружения.\n- > - более верхнего предела обнаружения.\n" . $protocolInformation['dopInfo1'];
            } else if ($needBiggest && !$needSmaller) {
                $protocolInformation['dopInfo'] = "- > - более верхнего предела обнаружения.\n" . $protocolInformation['dopInfo'];
                $protocolInformation['dopInfo1'] = "- > - более верхнего предела обнаружения.\n" . $protocolInformation['dopInfo1'];
            } else if (!$needBiggest && $needSmaller) {
                $protocolInformation['dopInfo'] = "- < - менее нижнего предела обнаружения.\n" . $protocolInformation['dopInfo'];
                $protocolInformation['dopInfo1'] = "- < - менее нижнего предела обнаружения.\n" . $protocolInformation['dopInfo1'];
            }
        }

        //        $this->pre($protocolInformation['dopInfo1']);
        $mainCiphers = [];
        foreach ($results as $resKey => $resItem) {
            if (
                !is_array($resItem)
                || in_array($resKey, ['count', 'name_table', 'no_compliance'], true)
                || !isset($resItem['cipher'])
            ) {
                continue;
            }
            $mainCiphers[$resItem['cipher']] = true; // уникальные шифры в порядке вывода
        }
        $mainCiphers = array_keys($mainCiphers);

        if (count($mainCiphers) > 1 && count($tableZern) === 1) {
            $firstKey = array_key_first($tableZern);
            $tableZern[$firstKey]['cipher'] = $mainCiphers[0];
        }

        $this->createProtocolDocument($protocolInformation, $verifyArr, $oborudData, $results, $tableData, $tableZern, $frost, $deformation, $createProtocolUserStr, $createNormProtocolUserStr, $tableResults);

        //Добавляем историю
        $date = date('Y-m-d H:i:s');
        $currentUser = $userModel->getCurrentUser();

        $history = [
            'DATE' => $date,
            'ASSIGNED' => $currentUser['NAME'] . ' ' . $currentUser['LAST_NAME'],
            'TZ_ID' => $dealInformation['ID'],
            'USER_ID' => $currentUser['ID'],
            'TYPE' => 'Формирование протокола',
            'REQUEST' => $dealInformation['REQUEST_TITLE'],
        ];

        $historyModel->addHistory($history);
    }

    /**
     * Генератор протокола
     * @param $protocolInformation
     * @param $varify
     * @param $oborud
     * @param $results
     * @param $tableData
     * @param $tableZern
     * @param $frost
     */
    public function createProtocolDocument($protocolInformation, $varify, $oborud, $results, $tableData, $tableZern, $frost, $deformation, $createProtocolUserStr, $createNormProtocolUserStr, $tableResults)
    {
        $dealModel = new Request();
        //$this->pre($tableResults);
        //        $this->pre($results, false);
        //        $this->pre($protocolInformation);
        $tableAllResult = [];
        $protocolShort = $protocolInformation['protocol_type'] == 34 || $protocolInformation['protocol_type'] == 33;

        $yearProtocol = substr($protocolInformation['protocolYear'], -2);
        $numDeal = str_replace('/', '.', $protocolInformation['dealNum']);
        $att = !empty($protocolInformation['Attestat']) ? ' С' : '';
        $nameProtocol = "ПИ {$protocolInformation['number']}.{$yearProtocol}{$att} {$numDeal}";

        if ($protocolInformation['protocol_type'] == 33) { // упрощенный
            // шаблон упрощенного протокола
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolShort.docx';

            $file = new Bitrix\Main\IO\File($template_doc);

            $document = new Bitrix\DocumentGenerator\Body\Docx($file->getContents());

            $document->normalizeContent();

            //            $document->setValues([
            //                'Verify' => new Bitrix\DocumentGenerator\DataProvider\ArrayDataProvider(
            //                    $protocolInformation['verify_arr'],
            //                    [
            //                        'ITEM_NAME' => 'Item',
            //                        'ITEM_PROVIDER' => Bitrix\DocumentGenerator\DataProvider\HashDataProvider::class,
            //                    ]
            //                ),
            //                'VerifyItemWorkPos' => 'Verify.Item.WorkPos',
            //                'VerifyItemIspolnitel' => 'Verify.Item.Ispolnitel',
            //                'VerifyItemIspolnitel2' => 'Verify.Item.Ispolnitel2',
            //                'VerifyItemIC' => 'Verify.Item.IC',
            //            ]);

            $result = $document->process();
            $content = $document->getContent();
        } elseif ($protocolInformation['protocol_type'] == 34) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolShort2.docx';


        } elseif ($protocolInformation['protocol_type'] == 1) { // стандартный с ЭЦП
            // шаблон протокола с эцп
            if ($protocolInformation['tz_id'] == 15514) {
                $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandartECP1.docx';
            } else {
                $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandartECP.docx';
            }

            //            $file = new Bitrix\Main\IO\File($template_doc);
            //
            //            $document = new Bitrix\DocumentGenerator\Body\Docx($file->getContents());
            //
            //            $document->normalizeContent();
            //
            //            $document->setValues([
            //                'Verify' => new Bitrix\DocumentGenerator\DataProvider\ArrayDataProvider(
            //                    $protocolInformation['verify_arr'],
            //                    [
            //                        'ITEM_NAME' => 'Item',
            //                        'ITEM_PROVIDER' => Bitrix\DocumentGenerator\DataProvider\HashDataProvider::class,
            //                    ]
            //                ),
            //                'VerifyItemWorkPos' => 'Verify.Item.WorkPos',
            //                'VerifyItemIspolnitel' => 'Verify.Item.Ispolnitel',
            //                'VerifyItemIspolnitel2' => 'Verify.Item.Ispolnitel2',
            //                'VerifyItemIC' => 'Verify.Item.IC',
            //            ]);
            //
            //            $result = $document->process();
            //            $content = $document->getContent();
            //временно
        } elseif ($protocolInformation['protocol_type'] == 2) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandart1.docx';
        } elseif ($protocolInformation['protocol_type'] == 3) {
            // шаблон протокола НК схема "B"
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandartNk2.docx';
        } elseif ($protocolInformation['protocol_type'] == 4) {
            // шаблон протокола НК "B" без схемы участков
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandartNk4.docx';
        } elseif ($protocolInformation['protocol_type'] == 5) {
            // шаблон протокола НК схема "Г"
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandartNk5.docx';
        } elseif ($protocolInformation['protocol_type'] == 44) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandartZak.docx';
        } elseif ($protocolInformation['protocol_type'] == 55) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolOSK1.docx';
        } elseif ($protocolInformation['protocol_type'] == 56) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolOSK2.docx';
        } elseif ($protocolInformation['protocol_type'] == 57) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolECPOSK1.docx';
        } elseif ($protocolInformation['protocol_type'] == 58) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolECPOSK2.docx';
        } elseif ($protocolInformation['protocol_type'] == 60) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandartNk2ECP.docx';
        } elseif ($protocolInformation['protocol_type'] == 70) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolECPOSK3.docx';
        } elseif ($protocolInformation['protocol_type'] == 71) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolECPOSK4.docx';
        } elseif ($protocolInformation['protocol_type'] == 72) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandartNk21.docx';
        } elseif ($protocolInformation['protocol_type'] == 73) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolECPOSK5.docx';
        } else {
            // стандартный шаблон
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolStandart1.docx';
        }

        if ($protocolInformation['id'] == 17313) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/ProtocolShortTest.docx';
        }

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $template = new \PhpOffice\PhpWord\TemplateProcessor($template_doc);

        $newpath = "archive/{$protocolInformation['tz_id']}{$protocolInformation['protocolYear']}/{$protocolInformation['id']}/{$protocolInformation['curdate']}.docx";
        $newpath2 = "archive/{$protocolInformation['tz_id']}{$protocolInformation['protocolYear']}/{$protocolInformation['id']}/forsign.docx";
        $interimPath = "interim_archive_prot/{$protocolInformation['tz_id']}{$protocolInformation['protocolYear']}/{$protocolInformation['id']}/{$protocolInformation['curdate']}.docx";
        $outputFile = "p №" . $protocolInformation['number'] . " от " . date("d.m.Y", strtotime($protocolInformation['dProtocol'])) . ".pdf";
        $outputPath = "archive/{$protocolInformation['tz_id']}{$protocolInformation['protocolYear']}/{$protocolInformation['id']}/";

        $fullPathDocx = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $interimPath;
        $fullPathPDF = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $outputPath;

        $newDirectory = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $outputPath;

        if (!is_dir($newDirectory)) {
            mkdir($newDirectory, 0777, true);
        }

        //TODO: Посмотреть по формату протокола
        $pathDocCurdate = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $newpath;
        $forSign = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $newpath2;

        //Таблица оборудования
        foreach ($oborud as $ob) {
            $strCertOborud = [];
            if (!empty($ob['certificates'])) {
                foreach ($ob['certificates'] as $cert) {
                    $strCertOborud[] = $cert['cert_name'] . ' до ' . date("d.m.Y", strtotime($cert['date_end']));
                }
            } else {
                foreach ($ob['actual_certificate'] as $cert) {
                    $strCertOborud[] = $cert['name'] . ' до ' . date("d.m.Y", strtotime($cert['date_end']));
                }
            }


            $table_ob[] = [
                'Name' => $ob['OBJECT'] . ' ' . $ob['TYPE_OBORUD'] . ', ' . $ob['FACTORY_NUMBER'] . ', '
                    . $ob['REG_NUM'],

                'Poverka' => implode(', ', $strCertOborud),
            ];
        }

        //        $this->pre($table_ob);

        $styleTable = array('borderSize' => 3, 'cellMarginLeft' => 0, 'cellMarginRight' => 0, 'borderColor' => '000000', 'leftFromText' => 0, 'rightFromText' => 0, 'bottomFromText' => 0);
        $cellRowSpan = array('vMerge' => 'restart', 'valign' => 'center');
        $cellRowBoth = array('vMerge' => 'restart', 'valign' => 'center');
        $cellRowContinue = array('vMerge' => 'continue');
        $cellColSpan2 = array('gridSpan' => 2, 'valign' => 'center');
        $cellColSpan3 = array('gridSpan' => 3, 'valign' => 'center');
        $cellColSpan4 = array('gridSpan' => 4, 'valign' => 'center');
        $cellColSpan6 = array('gridSpan' => 6, 'valign' => 'center');
        $cellColSpan5 = array('gridSpan' => 5, 'valign' => 'center');
        $cellColSpan8 = array('gridSpan' => 8, 'valign' => 'center');
        $cellColSpan9 = array('gridSpan' => 9, 'valign' => 'center');
        $cellColSpan10 = array('gridSpan' => 10, 'valign' => 'center');
        $cellColBothSpan10 = array('gridSpan' => 10, 'align' => 'both', 'valign' => 'center');
        $FontStyle = [
            'size' => 10,
            'name' => 'Times New Roman'
        ];
        $FontStyleTitle = [
            'size' => 10,
            'name' => 'Times New Roman',
            'bold' => true
        ];
        $paragraphStyle = [
            'spaceAfter' => 0,
            'spaceBefore' => 0,
            'space' => ['after' => 0],
            'spacing' => 10,
            'lineHeight' => 1,
            'align' => 'center',
            'indentation' => ['left' => 0, 'right' => 0]
        ];
        $paragraphStyleTableInfo = [
            'spaceAfter' => 0,
            'spaceBefore' => 0,
            'space' => ['after' => 0],
            'spacing' => 10,
            'lineHeight' => 1,
            'indentation' => ['left' => 0, 'right' => 0]
        ];
        $paragraphStyle1 = [
            'spaceAfter' => 0,
            'spaceBefore' => 0,
            'space' => ['after' => 0],
            'spacing' => 10,
            'lineHeight' => 1,
            'indentation' => ['left' => 0, 'right' => 0]
        ];
        $paragraphStyleText = [
            'indentation' => ['left' => 700]
        ];
        $paragraphStyleText1 = [
            'indentation' => ['left' => 825]
        ];

        $cellHCentered = array('align' => 'center');
        $cellAllCentered = array('align' => 'center', 'valign' => 'center');
        $cellBothCentered = array('align' => 'both', 'valign' => 'center');
        $cellVCentered = array('valign' => 'center');

        //Таблица оборудования
        $section = $phpWord->addSection();
        $table_oborud = $section->addTable($styleTable);
        $table_oborud->addRow(null, array('tblHeader' => true));
        $table_oborud->addCell(self::percentToTwips(40))->addText('Наименование, тип (марка), заводской и инвентарный №', array('size' => 10), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(59))->addText('Сведения о поверке/калибровке/аттестации', array('size' => 10), $cellHCentered);
        foreach ($table_ob as $itemMater) {
            $table_oborud->addRow();
            $table_oborud->addCell()->addText($itemMater['Name'], array('size' => 10), $cellHCentered);
            $table_oborud->addCell()->addText($itemMater['Poverka'], array('size' => 10), $cellHCentered);
        }

        //Зерновой состав общий
        if (!empty($tableZern)) {
            $tableAllZern = [];

            foreach ($tableZern as $k => $tableData) {
                if ($tableData['type'] === 'asphalt') {
                    //$this->pre(1);
                    $countTitle = count((array)($tableData['title'] ?? []));

                    $section = $phpWord->addSection();
                    $table_zern[$k] = $section->addTable(array('borderSize' => 3, 'borderColor' => '000000'));

                    $table_zern[$k]->addRow(null, array('tblHeader' => true));
                    if (!$protocolShort) {
                        $cell = $table_zern[$k]->addCell(
                            self::percentToTwips(15, true),
                            ['vMerge' => 'restart', 'valign' => 'center']
                        );

                        $pCenter = [
                            'align' => 'center',
                            'alignment' => 'center',
                            'spaceBefore' => 0,
                            'spaceAfter' => 0,
                        ];
                        $cell->addText("\u{200B}", ['size' => 1], $pCenter);
                        $cell->addText('Объект исследований', ['size' => 10], $pCenter);
                        $cell->addText('и испытаний', ['size' => 10], $pCenter);
                        $cell->addText('(шифр проб/образцов в ИЦ)', ['size' => 10], $pCenter);
                        //$table_zern[$k]->addCell($countTitle <= 6 ? 2750 : 2600, ['vMerge' => 'restart'])->addText('Объект исследований и испытаний (шифр проб/образцов в ИЦ)', $FontStyle, $paragraphStyle);
                    }
                    if (!$protocolShort) {
                        $table_zern[$k]->addCell(self::percentToTwips(15, true), ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(self::percentToTwips(5, true), ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(self::percentToTwips(10, true), ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);

                        $table_zern[$k]->addCell(self::percentToTwips(60, true), ['gridSpan' => $countTitle, 'valign' => 'center'])->addText('Размер ячейки сита, мм', $FontStyle, $paragraphStyle);

                        $table_zern[$k]->addRow(null, array('tblHeader' => true));

                        $table_zern[$k]->addCell(self::percentToTwips(15, true), $cellRowContinue);
                        $table_zern[$k]->addCell(self::percentToTwips(10, true), $cellRowContinue);
                        $table_zern[$k]->addCell(self::percentToTwips(5, true), $cellRowContinue);
                        $table_zern[$k]->addCell(self::percentToTwips(10, true), $cellRowContinue);

                        foreach ($tableData['title'] as $title) {
                            $table_zern[$k]->addCell(self::percentToTwips(60 / $countTitle, true))->addText(str_replace(".", ",", $title), $FontStyle, $paragraphStyle);
                        }
                    } else {
                        $table_zern[$k]->addCell(self::percentToTwips(20, false), ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(self::percentToTwips(10, false), ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(self::percentToTwips(18.5, false), ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);

                        $table_zern[$k]->addCell(self::percentToTwips(60, false), ['gridSpan' => $countTitle, 'valign' => 'center'])->addText('Размер ячейки сита, мм', $FontStyle, $paragraphStyle);

                        $table_zern[$k]->addRow(null, array('tblHeader' => true));

                        if (!$protocolShort) {
                            $table_zern[$k]->addCell(self::percentToTwips(15, false), $cellRowContinue);
                        }
                        $table_zern[$k]->addCell(self::percentToTwips(20, false), $cellRowContinue);
                        $table_zern[$k]->addCell(self::percentToTwips(10, false), $cellRowContinue);
                        $table_zern[$k]->addCell(self::percentToTwips(18.5, false), $cellRowContinue);

                        foreach ($tableData['title'] as $title) {
                            $table_zern[$k]->addCell(self::percentToTwips(60 / $countTitle, false))->addText(str_replace(".", ",", $title), $FontStyle, $paragraphStyle);
                        }
                    }
                    if ($tableData['a_in_protocol'] == 1) {
                        $table_zern[$k]->addRow(['exactHeight' => 500]);

                        if (!$protocolShort) {
                            $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['name_material'] . ' ' . $tableData['group_material'] . ' (' . $tableData['cipher'] . ')', $FontStyle, $paragraphStyle);
                        }
                        $table_zern[$k]->addCell(null, $cellRowSpan)->addText('Частный остаток на каждом сите', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['method']['unit'], $FontStyle, $paragraphStyle);
                        $textCell = $table_zern[$k]->addCell(null, $cellRowSpan);
                        $this->addTextWithUnicodeIndices($textCell, $tableData['method']['view'], $FontStyle, $paragraphStyle);

                        foreach ($tableData['a'] as $key_a => $fp) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $fp), $FontStyle, $paragraphStyle);
                        }
                    }

                    if ($tableData['p_in_protocol'] == 1) {
                        $table_zern[$k]->addRow(['exactHeight' => 500]);
                        if (!$protocolShort) {
                            if ($tableData['a_in_protocol'] == 1) {
                                $table_zern[$k]->addCell(null, $cellRowContinue);
                            } else {
                                $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['name_material'] . ' (' . $tableData['cipher'] . ')', $FontStyle, $paragraphStyle);
                            }
                        }

                        $table_zern[$k]->addCell(null, $cellRowSpan)->addText('Полный остаток на каждом сите', $FontStyle, $paragraphStyle);

                        if ($tableData['a_in_protocol'] == 1) {
                            $table_zern[$k]->addCell(null, $cellRowContinue);
                        } else {
                            $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['method']['unit'], $FontStyle, $paragraphStyle);
                        }

                        if ($tableData['a_in_protocol'] == 1) {
                            $table_zern[$k]->addCell(null, $cellRowContinue);
                        } else {
                            $textCell = $table_zern[$k]->addCell(null, $cellRowSpan);
                            $this->addTextWithUnicodeIndices($textCell, $tableData['method']['view'], $FontStyle, $paragraphStyle);
                        }

                        foreach ($tableData['p'] as $key_a => $fp) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $fp), $FontStyle, $paragraphStyle);
                        }
                    }

                    if ($tableData['fp_in_protocol'] == 1) {
                        $table_zern[$k]->addRow(['exactHeight' => 500]);

                        if (!$protocolShort) {
                            if ($tableData['p_in_protocol'] == 1 || $tableData['a_in_protocol'] == 1) {
                                $table_zern[$k]->addCell(null, $cellRowContinue);
                            } else {
                                $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['name_material'] . ' ' . $tableData['group_material'] . ' (' . $tableData['cipher'] . ')', $FontStyle, $paragraphStyle);
                            }
                        }
                        $table_zern[$k]->addCell(null, $cellRowSpan)->addText('Полный проход через сито', $FontStyle, $paragraphStyle);

                        if ($tableData['p_in_protocol'] == 1 || $tableData['a_in_protocol'] == 1) {
                            $table_zern[$k]->addCell(null, $cellRowContinue);
                        } else {
                            $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['method']['unit'], $FontStyle, $paragraphStyle);
                        }

                        if ($tableData['p_in_protocol'] == 1 || $tableData['a_in_protocol'] == 1) {
                            $table_zern[$k]->addCell(null, $cellRowContinue);
                        } else {
                            $textCell = $table_zern[$k]->addCell(null, $cellAllCentered);
                            $this->addTextWithUnicodeIndices($textCell, $tableData['method']['view'], $FontStyle, $paragraphStyle);
                        }

                        foreach ($tableData['fp'] as $key_a => $fp) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $fp), $FontStyle, $paragraphStyle);
                        }
                    }
                    if ($tableData['recept_in_protocol'] == 1) {
                        $table_zern[$k]->addRow(['exactHeight' => 500]);

                        $table_zern[$k]->addCell(null, $cellRowContinue);
                        $table_zern[$k]->addCell(null, $cellRowContinue);
                        $table_zern[$k]->addCell(null, $cellRowContinue);
                        $table_zern[$k]->addCell(null, $cellAllCentered)->addText('Требования рецепта', $FontStyle, $paragraphStyle);

                        foreach ($tableData['r'] as $key_p => $r) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(!empty($r) ? str_replace(".", ",", $r) : '-', $FontStyle, $paragraphStyle);
                        }
                    }

                    if ($tableData['req_in_protocol'] == 1) {
                        $table_zern[$k]->addRow(['exactHeight' => 500]);
                        if ($tableData['method']['view'] === 'ГОСТ 33029-2014') {
                            $tableData['method']['view'] = 'ГОСТ 32703-2014';
                        }
                        if ($tableData['recept_in_protocol'] == 1) {
                            if (str_contains($tableData['name'], 'марка')) {
                                $currentMark = explode(' марка ', $tableData['name'])[1];

                                $textCell = $table_zern[$k]->addCell(null, $protocolShort ? $cellColSpan3 : $cellColSpan4);
                                $this->addTextWithUnicodeIndices($textCell, "Требования {$tableData['method']['view']} к проходам через сито (марка {$currentMark})", $FontStyle, $paragraphStyle);
                            } else if (str_contains($tableData['name'], 'марки')) {
                                $currentMark = explode(' марки ', $tableData['name'])[1];

                                $textCell = $table_zern[$k]->addCell(null, $protocolShort ? $cellColSpan3 : $cellColSpan4);
                                $this->addTextWithUnicodeIndices($textCell, "Требования {$tableData['method']['view']} к проходам через сито (марка {$currentMark})", $FontStyle, $paragraphStyle);
                            } else {
                                $table_zern[$k]->addCell(null, $protocolShort ? $cellColSpan3 : $cellColSpan4)->addText("Предельно допустимые отклонения от утвержденного рецепта {$tableData['name']}", $FontStyle, $paragraphStyle);
                            }
                        } else {
                            if (str_contains($tableData['name'], 'марка')) {
                                $currentMark = explode(' марка ', $tableData['name'])[1];

                                $textCell = $table_zern[$k]->addCell(null, $protocolShort ? $cellColSpan3 : $cellColSpan4);
                                $this->addTextWithUnicodeIndices($textCell, "Требования {$tableData['method']['view']} к проходам через сито (марка {$currentMark})", $FontStyle, $paragraphStyle);
                            } else if (str_contains($tableData['name'], 'марки')) {
                                $currentMark = explode(' марки ', $tableData['name'])[1];

                                $textCell = $table_zern[$k]->addCell(null, $protocolShort ? $cellColSpan3 : $cellColSpan4);
                                $this->addTextWithUnicodeIndices($textCell, "Требования {$tableData['method']['view']} к проходам через сито (марка {$currentMark})", $FontStyle, $paragraphStyle);
                            } else {
                                $table_zern[$k]->addCell(null, $protocolShort ? $cellColSpan3 : $cellColSpan4)->addText("Предельно допустимые отклонения от утвержденного рецепта {$tableData['name']}", $FontStyle, $paragraphStyle);
                            }
                        }

                        foreach ($tableData['norm'] as $key_norm => $norm) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $norm), $FontStyle, $paragraphStyle);
                        }
                    }
                } else {
                    //                $tableAllZern = [];
                    //                foreach ($tableZern as $k => $tableData) {
                    $countTitle = count((array)($tableData['title'] ?? []));
                    $section = $phpWord->addSection();
                    $table_zern[$k] = $section->addTable(array('borderSize' => 3, 'borderColor' => '000000'));
                    if (!$protocolShort) {
                        $table_zern[$k]->addRow(null, array('tblHeader' => true));
                        $cell = $table_zern[$k]->addCell(
                            self::percentToTwips(15, true),
                            ['vMerge' => 'restart', 'valign' => 'center']
                        );

                        $pCenter = [
                            'align' => 'center',
                            'alignment' => 'center',
                            'spaceBefore' => 0,
                            'spaceAfter' => 0,
                        ];
                        $cell->addText("\u{200B}", ['size' => 1], $pCenter);
                        $cell->addText('Объект исследований', ['size' => 10], $pCenter);
                        $cell->addText('и испытаний', ['size' => 10], $pCenter);
                        $cell->addText('(шифр проб/образцов в ИЦ)', ['size' => 10], $pCenter);
                        //$table_zern[$k]->addCell(self::percentToTwips(15, true), ['vMerge' => 'restart'])->addText('Объект исследований и испытаний (шифр проб/образцов в ИЦ)', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(self::percentToTwips(15, true), ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(self::percentToTwips(5, true), ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(self::percentToTwips(10, true), ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(self::percentToTwips(60, true), ['gridSpan' => $countTitle, 'valign' => 'center'])->addText('Размер ячейки сита, мм', $FontStyle, $paragraphStyle);

                        $table_zern[$k]->addRow(null, array('tblHeader' => true));
                        $table_zern[$k]->addCell(self::percentToTwips(15, true), $cellRowContinue);
                        $table_zern[$k]->addCell(self::percentToTwips(10, true), $cellRowContinue);
                        $table_zern[$k]->addCell(self::percentToTwips(5, true), $cellRowContinue);
                        $table_zern[$k]->addCell(self::percentToTwips(10, true), $cellRowContinue);

                        foreach ($tableData['title'] as $title) {
                            $table_zern[$k]->addCell(self::percentToTwips(60 / $countTitle, true))->addText(str_replace(".", ",", $title), $FontStyle, $paragraphStyle);
                        }

                        $table_zern[$k]->addRow(['exactHeight' => 500]);
                        $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['name_material'], $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(null, $cellAllCentered)->addText('Частный остаток на каждом сите', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['method']['unit'], $FontStyle, $paragraphStyle);
                        $textCell = $table_zern[$k]->addCell(null, $cellRowSpan);
                        $this->addTextWithUnicodeIndices($textCell, $tableData['method']['view'], $FontStyle, $paragraphStyle);

                        foreach ($tableData['a'] as $key_a => $a) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $a), $FontStyle, $paragraphStyle);
                        }

                        $table_zern[$k]->addRow(['exactHeight' => 500]);
                        $table_zern[$k]->addCell(null, $cellRowContinue);
                        $table_zern[$k]->addCell(null, $cellAllCentered)->addText('Полный остаток на каждом сите', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(null, $cellRowContinue);
                        $table_zern[$k]->addCell(null, $cellRowContinue);

                        foreach ($tableData['p'] as $key_p => $p) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $p), $FontStyle, $paragraphStyle);
                        }

                        if (isset($tableData['req_in_protocol']) && $tableData['req_in_protocol'] == 1) {
                            $table_zern[$k]->addRow(['exactHeight' => 500]);
                            $table_zern[$k]->addCell(null, $cellColSpan4)->addText("Требования {$tableData['name']}", $FontStyle, $paragraphStyle);

                            foreach ($tableData['norm'] as $key_norm => $norm) {
                                $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $norm), $FontStyle, $paragraphStyle);
                            }
                        }
                    } else {
                        $table_zern[$k]->addRow(null, array('tblHeader' => true));
                        $table_zern[$k]->addCell(1500, ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(1500, ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(1500, ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(6100, ['gridSpan' => $countTitle, 'valign' => 'center'])->addText('Размер ячейки сита, мм', $FontStyle, $paragraphStyle);

                        $table_zern[$k]->addRow(null, array('tblHeader' => true));
                        $table_zern[$k]->addCell(1500, $cellRowContinue);
                        $table_zern[$k]->addCell(1500, $cellRowContinue);
                        $table_zern[$k]->addCell(1500, $cellRowContinue);

                        foreach ($tableData['title'] as $title) {
                            $table_zern[$k]->addCell(6100 / $countTitle)->addText(str_replace(".", ",", $title), $FontStyle, $paragraphStyle);
                        }

                        $table_zern[$k]->addRow(['exactHeight' => 500]);
                        $table_zern[$k]->addCell(null, $cellAllCentered)->addText('Частный остаток на каждом сите', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(null, $cellRowSpan)->addText($tableData['method']['unit'], $FontStyle, $paragraphStyle);
                        $textCell = $table_zern[$k]->addCell(null, $cellRowSpan);
                        $this->addTextWithUnicodeIndices($textCell, $tableData['method']['view'], $FontStyle, $paragraphStyle);

                        foreach ($tableData['a'] as $key_a => $a) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $a), $FontStyle, $paragraphStyle);
                        }

                        $table_zern[$k]->addRow(['exactHeight' => 500]);
                        $table_zern[$k]->addCell(null, $cellAllCentered)->addText('Полный остаток на каждом сите', $FontStyle, $paragraphStyle);
                        $table_zern[$k]->addCell(null, $cellRowContinue);
                        $table_zern[$k]->addCell(null, $cellRowContinue);

                        foreach ($tableData['p'] as $key_p => $p) {
                            $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $p), $FontStyle, $paragraphStyle);
                        }

                        if (isset($tableData['req_in_protocol']) && $tableData['req_in_protocol'] == 1) {
                            $table_zern[$k]->addRow(['exactHeight' => 500]);
                            $table_zern[$k]->addCell(null, $cellColSpan3)->addText("Требования {$tableData['name']}", $FontStyle, $paragraphStyle);

                            foreach ($tableData['norm'] as $key_norm => $norm) {
                                $table_zern[$k]->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $norm), $FontStyle, $paragraphStyle);
                            }
                        }
                    }
                }
                foreach ($tableData as $key => $tableRes) {
                    if ($key === 'name_table') {
                        $tableAllZern[$k] = [
                            $key => $tableRes,
                            'cipher' => $tableData['cipher'] ?? null,
                        ];
                    }
                }
                $tableAllResult[] = $tableData;
            }
        }

        // Морозостойкость
        if (!empty($frost)) {
            $section = $phpWord->addSection();
            $table_frost = $section->addTable($styleTable);
            $table_frost->addRow(null, array('tblHeader' => true));
            $table_frost->addCell(self::percentToTwips(15, true), $cellRowSpan)->addText('Объект исследований и испытаний (шифр проб/образцов в ИЦ)', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(self::percentToTwips(15, true), $cellRowSpan)->addText('Метод испытаний, число циклов замораживания и оттаивания', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(self::percentToTwips(15, true), $cellRowSpan)->addText('Определяемые характеристики контрольных образцов', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(self::percentToTwips(5, true), $cellRowSpan)->addText('Ед. изм.', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(self::percentToTwips(15, true), $cellRowSpan)->addText('Результаты испытаний контрольных образцов', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(self::percentToTwips(15, true), $cellRowSpan)->addText('Определяемые характеристики основных образцов', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(self::percentToTwips(5, true), $cellRowSpan)->addText('Ед. изм.', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(self::percentToTwips(15, true), $cellRowSpan)->addText('Результаты испытаний основных образцов', array('size' => 10), $cellAllCentered);

            $table_frost->addRow();
            $table_frost->addCell(null, $cellRowSpan)->addText($frost['Object'], array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellRowSpan)->addText($frost['Normdocmet'], array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('Наличие трещин, сколов, шелушения', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('-', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlDamage']), array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('Наличие трещин, сколов, шелушения', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('-', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainDamage']), array('size' => 10), $cellAllCentered);

            $table_frost->addRow();
            $table_frost->addCell(null, $cellRowContinue);
            $table_frost->addCell(null, $cellRowContinue);
            $table_frost->addCell(null, $cellAllCentered)->addText('Среднее уменьшение массы образцов', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('%', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlMass']), array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('Среднее уменьшение массы образцов', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('%', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainMass']), array('size' => 10), $cellAllCentered);
            $frost['ControlStrength'] = str_replace('.', ',', $frost['ControlStrength']);
            $frost['MainStrength'] = str_replace('.', ',', $frost['MainStrength']);
            $table_frost->addRow();
            $table_frost->addCell(null, $cellRowContinue);
            $table_frost->addCell(null, $cellRowContinue);
            $table_frost->addCell(null, $cellAllCentered)->addText('Прочность при сжатии насыщенных образцов', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('МПа', array('size' => 10), $cellAllCentered);
            //$table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlStrength']), array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>", "<w:br/>"], "\n<w:br/>", $frost['ControlStrength'])), array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('Прочность при сжатии образцов после испытания', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('МПа', array('size' => 10), $cellAllCentered);
            //$table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainStrength']), array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>", "<w:br/>"], "\n<w:br/>", $frost['MainStrength'])), array('size' => 10), $cellAllCentered);

            $table_frost->addRow();
            $table_frost->addCell(null, $cellRowContinue);
            $table_frost->addCell(null, $cellRowContinue);
            $table_frost->addCell(null, $cellAllCentered)->addText('Средняя прочность при сжатии насыщенных образцов', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('МПа', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlMedium']), array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('Средняя прочность при сжатии образцов после испытания', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('МПа', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainMedium']), array('size' => 10), $cellAllCentered);

            $table_frost->addRow();
            $table_frost->addCell(null, $cellRowContinue);
            $table_frost->addCell(null, $cellRowContinue);
            $table_frost->addCell(null, $cellAllCentered)->addText('Нижняя граница доверительного интервала XminI', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('МПа', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlBottomLine']), array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('Нижняя граница доверительного интервала XminII', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText('МПа', array('size' => 10), $cellAllCentered);
            $table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainBottomLine']), array('size' => 10), $cellAllCentered);

            $table_frost->addRow();

            if ($frost['com']) {
                $noteText = "Примечания: {$frost['com']} <w:br/> Образцы не выдержали испытание на морозостойкость и не соответствуют марке по морозостойкости ";
            } else {
                $noteText = "Примечания: Соотношение XminII ≥ 0,9 XminI {$frost['Ratio']} <w:br/> Образцы {$frost['Tested']} испытание на морозостойкость и {$frost['Match']} марке по морозостойкости ";
            }

            $cell = $table_frost->addCell(null, ['gridSpan' => 8, 'valign' => 'center']);
            $textRun = $cell->addTextRun($cellAllCentered);

            $this->appendTextWithUnicodeIndices($textRun, $noteText, ['size' => 10]);

            // В маркировке морозостойкости цифры по прежней логике выводятся нижними индексами.
            $this->appendTextWithUnicodeIndices(
                $textRun,
                $frost['Mark'] ?? '',
                ['size' => 10],
                true
            );

            $tableAllResult[] = $frost;
        }
        if (!empty($deformation)) {
            $tableAllZern = [];

            foreach ($deformation as $k => $tableData) {
                $section = $phpWord->addSection();
                $table_deformation[$k] = $section->addTable($styleTable);
                $table_deformation[$k]->addRow(null, array('tblHeader' => true));
                if (!$protocolShort) {
                    $table_deformation[$k]->addCell(null, $cellRowSpan)->addText('Объект исследований и испытаний (шифр проб/образцов в ИЦ)', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                }
                $table_deformation[$k]->addCell(null, $cellRowSpan)->addText('Определяемая характеристика (показатель)', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null, $cellRowSpan)->addText('Ед. изм.', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null, $cellColSpan3)->addText('Требования нормативных документов', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null, $cellRowSpan)->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null, $cellRowSpan)->addText('№ измерения', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null, $cellRowSpan)->addText('Относительная деформация каждого образца', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null, $cellRowSpan)->addText('Отличие 11-го результата испытаний от 3-х предшествующих', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);

                $table_deformation[$k]->addRow(null, array('tblHeader' => true));
                if (!$protocolShort) {
                    $table_deformation[$k]->addCell(null, $cellRowContinue);
                }
                $table_deformation[$k]->addCell(null, $cellRowContinue);
                $table_deformation[$k]->addCell(null, $cellRowContinue);
                $table_deformation[$k]->addCell(null)->addText('нормативная (проектная) документация (раздел, пункт)', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText('наименование характеристики (показателя)', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText('нормативное значение характеристики (показателя)', $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null, $cellRowContinue);
                $table_deformation[$k]->addCell(null, $cellRowContinue);
                $table_deformation[$k]->addCell(null, $cellRowContinue);
                $table_deformation[$k]->addCell(null, $cellRowContinue);

                $table_deformation[$k]->addRow(null, array('tblHeader' => true));
                $table_deformation[$k]->addCell(null)->addText(1, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText(2, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText(3, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText(4, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText(5, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText(6, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText(7, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText(8, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                $table_deformation[$k]->addCell(null)->addText(9, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                if (!$protocolShort) {
                    $table_deformation[$k]->addCell(null)->addText(10, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                }

                $values = $tableData['value'] ?? [];
                $diffs = $tableData['difference'] ?? [];
                for ($i = 0; $i < 11; $i++) {
                    $table_deformation[$k]->addRow();

                    if ($i === 0) {
                        if (!$protocolShort) {
                            $table_deformation[$k]->addCell(null, ['vMerge' => 'restart', 'valign' => 'center'])->addText($tableData['Object'], $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                        }
                        $textCell = $table_deformation[$k]->addCell(null, ['vMerge' => 'restart', 'valign' => 'center']);
                        $this->addTextWithUnicodeIndices($textCell, $tableData['Specification'], $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                        $table_deformation[$k]->addCell(null, ['vMerge' => 'restart', 'valign' => 'center'])->addText($tableData['Ed'], $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                        $table_deformation[$k]->addCell(null, ['vMerge' => 'restart', 'valign' => 'center'])->addText($this->normDocToText($tableData['Normdoc']), $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                        $textCell = $table_deformation[$k]->addCell(null, ['vMerge' => 'restart', 'valign' => 'center']);
                        $this->addTextWithUnicodeIndices($textCell, $this->normDocToText($tableData['SpecificationTU']), $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                        $table_deformation[$k]->addCell(null, ['vMerge' => 'restart', 'valign' => 'center'])->addText($this->normDocToText($tableData['Normval']), $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                        $table_deformation[$k]->addCell(null, ['vMerge' => 'restart', 'valign' => 'center'])->addText($tableData['Normdocmet'], $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                    } else {
                        if (!$protocolShort) {
                            $table_deformation[$k]->addCell(null, $cellRowContinue);
                        }
                        $table_deformation[$k]->addCell(null, $cellRowContinue);
                        $table_deformation[$k]->addCell(null, $cellRowContinue);
                        $table_deformation[$k]->addCell(null, $cellRowContinue);
                        $table_deformation[$k]->addCell(null, $cellRowContinue);
                        $table_deformation[$k]->addCell(null, $cellRowContinue);
                        $table_deformation[$k]->addCell(null, $cellRowContinue);
                    }
                    $table_deformation[$k]->addCell(null, $cellAllCentered)->addText(($i + 1), $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                    $val = $values[$i] ?? '-';
                    if (is_numeric($val)) $val = str_replace('.', ',', $val);
                    $table_deformation[$k]->addCell(null, $cellAllCentered)->addText($val, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                    $diff = $diffs[$i] ?? '-';
                    $table_deformation[$k]->addCell(null, $cellAllCentered)->addText($diff, $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                }
                if (!empty($tableData['com'])) {
                    $table_deformation[$k]->addRow();
                    $table_deformation[$k]->addCell(null, ['gridSpan' => $protocolShort ? 9 : 10])
                        ->addText($tableData['com'], $FontStyle, $protocolShort ? $paragraphStyle : $cellAllCentered);
                }
                foreach ($tableData as $key => $tableRes) {
                    if ($key === 'name_table') {
                        $tableAllZern[$k] = [
                            $key => $tableRes,
                            'cipher' => $tableData['cipher'] ?? null,
                        ];
                    }
                }
                $tableAllResult[] = $tableData;
            }
        }
        // НК
        if (!empty($tableData['nk'])) {

            $table_nk = [];
            $tableAllNk = [];

            // если у вас не объявлены
            $cellColSpan2 = $cellColSpan2 ?? ['gridSpan' => 2, 'valign' => 'center'];
            $cellColSpan8 = $cellColSpan8 ?? ['gridSpan' => 8, 'valign' => 'center'];

            // хелперы (ОДИН раз)
            $toFloat = static function ($v): float {
                $s = trim((string)$v);
                if ($s === '') return 0.0;
                $s = preg_replace('~[^\d,.\-]+~u', '', $s);
                $s = str_replace(',', '.', $s);
                return (float)$s;
            };

            $fmtRu = static function (float $n, int $dec = 1): string {
                return str_replace('.', ',', number_format($n, $dec, '.', ''));
            };

            $section = $phpWord->addSection();

            foreach ($tableData['nk'] as $k => $val) {

                /**
                 * =========================
                 * protocol_type = 72 (ТАБЛИЦА КАК НА ФОТО)
                 * =========================
                 */
                if ((int)$protocolInformation['protocol_type'] === 72) {

                    $table_nk[$k] = $section->addTable($styleTable);

                    // ---- ШАПКА (2 строки) ----
                    $table_nk[$k]->addRow(null, ['tblHeader' => true]);

                    $table_nk[$k]->addCell(null, $cellRowSpan)
                        ->addText('Объект испытаний', ['size' => 10], $cellAllCentered);

                    $table_nk[$k]->addCell(null, $cellRowSpan)
                        ->addText('Определяемая характеристика (показатель)', ['size' => 10], $cellAllCentered);

                    $table_nk[$k]->addCell(null, $cellRowSpan)
                        ->addText('Ед. изм.', ['size' => 10], $cellAllCentered);

                    $table_nk[$k]->addCell(null, $cellColSpan2)
                        ->addText('Требования нормативных документов', ['size' => 10], $cellAllCentered);

                    $table_nk[$k]->addCell(null, $cellRowSpan)
                        ->addText(
                            'Документ,<w:br/>устанавливающий<w:br/>правила и методы<w:br/>исследований<w:br/>(испытаний) и<w:br/>измерений<w:br/>(раздел, пункт)',
                            ['size' => 10],
                            $cellAllCentered
                        );

                    $table_nk[$k]->addCell(null, $cellColSpan2)
                        ->addText('Результаты исследований (испытаний)<w:br/>и измерений', ['size' => 10], $cellAllCentered);

                    $table_nk[$k]->addRow(null, ['tblHeader' => true]);

                    // продолжения rowspan (первые 3)
                    $table_nk[$k]->addCell(null, $cellRowContinue);
                    $table_nk[$k]->addCell(null, $cellRowContinue);
                    $table_nk[$k]->addCell(null, $cellRowContinue);

                    $table_nk[$k]->addCell(null)
                        ->addText(
                            'нормативная<w:br/>(проектная)<w:br/>документация<w:br/>(раздел, пункт)',
                            ['size' => 10],
                            $cellAllCentered
                        );

                    $table_nk[$k]->addCell(null)
                        ->addText(
                            'нормативное<w:br/>значение<w:br/>характеристики<w:br/>(показателя)',
                            ['size' => 10],
                            $cellAllCentered
                        );

                    $table_nk[$k]->addCell(null, $cellRowContinue);

                    $table_nk[$k]->addCell(null)
                        ->addText(
                            'фактическое<w:br/>единичное значение<w:br/>(по участкам<w:br/>конструкции)',
                            ['size' => 10],
                            $cellAllCentered
                        );

                    $table_nk[$k]->addCell(null)
                        ->addText(
                            'фактическое среднее значение<w:br/>(по участкам конструкции)',
                            ['size' => 10],
                            $cellAllCentered
                        );

                    // ---- ДАННЫЕ ----
                    $curId = 0;
                    $comment = '';

                    foreach ($val as $key => $tableRes) {

                        if ($key === 'name_table') {
                            $tableAllNk[$k] = [$key => $tableRes];
                            continue;
                        }
                        if ($key === 'count') {
                            continue;
                        }
                        if (!is_array($tableRes)) {
                            continue;
                        }

                        $meas = $tableRes['Meas'] ?? [];

                        $table_nk[$k]->addRow();

                        // "Объект испытаний" объединяем по id
                        if ((int)($tableRes['id'] ?? 0) !== (int)$curId) {
                            $curId = (int)($tableRes['id'] ?? 0);
                            $table_nk[$k]->addCell(null, $cellRowSpan)
                                ->addText($tableRes['Object'] ?? '', ['size' => 10], $cellAllCentered);
                        } else {
                            $table_nk[$k]->addCell(null, $cellRowContinue);
                        }

                        $textCell = $table_nk[$k]->addCell(null, $cellAllCentered);
                        $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'] ?? '', ['size' => 10], $cellAllCentered);

                        $table_nk[$k]->addCell(null, $cellAllCentered)
                            ->addText($tableRes['Ed'] ?? '', ['size' => 10], $cellAllCentered);

                        $table_nk[$k]->addCell(null, $cellAllCentered)
                            ->addText($this->normDocToText($tableRes['Normdoc'] ?? ''), ['size' => 10], $cellAllCentered);

                        $table_nk[$k]->addCell(null, $cellAllCentered)
                            ->addText($this->normDocToText($tableRes['Normval'] ?? ''), ['size' => 10], $cellAllCentered);

                        $table_nk[$k]->addCell(null, $cellAllCentered)
                            ->addText($tableRes['Normdocmet'] ?? '', ['size' => 10], $cellAllCentered);

                        /**
                         * ====== SingleValues (У1..Уn) ======
                         * Новый формат: Meas['direct_strength'] = [5,3,...]
                         */
                        $singleCell = $table_nk[$k]->addCell(null, ['valign' => 'center']);

                        $nums = [];
                        if (!empty($meas['direct_strength']) && is_array($meas['direct_strength'])) {
                            $nums = $meas['direct_strength'];
                        } elseif (!empty($meas['mean']) && is_array($meas['mean'])) {
                            // fallback если попадётся старый формат
                            $nums = $meas['mean'];
                        } else {
                            // fallback строкой
                            $singleRaw = (string)($tableRes['SingleValues'] ?? '');
                            preg_match_all('~\d+(?:[.,]\d+)?~u', $singleRaw, $m);
                            $nums = $m[0] ?? [];
                        }

                        $nums = array_values(array_filter($nums, static fn($x) => trim((string)$x) !== ''));

                        if (count($nums) > 1) {
                            $inner = $singleCell->addTable([
                                'borderSize'  => 6,
                                'borderColor' => '000000',
                                'cellMargin'  => 30,
                            ]);

                            foreach ($nums as $i => $num) {
                                $inner->addRow();
                                $inner->addCell(700, $cellAllCentered)
                                    ->addText('У' . ($i + 1), ['size' => 10], $cellAllCentered);

                                $inner->addCell(1400, $cellAllCentered)
                                    ->addText($fmtRu($toFloat($num), 2), ['size' => 10], $cellAllCentered);
                            }
                        } else {
                            $singleCell->addText(
                                isset($nums[0]) ? $fmtRu($toFloat($nums[0]), 2) : '',
                                ['size' => 10],
                                $cellAllCentered
                            );
                        }

                        /**
                         * ====== Values (среднее) ======
                         * Берём из Meas: calc_Rm / calc_Sm / calc_Vf / ks
                         */
                        $meas = $tableRes['Meas'] ?? [];

// значения для расчёта (те же, что в У1..Уn)
                        $ri = array_values(array_filter(array_map($toFloat, $nums), static fn($x) => $x !== 0.0 || $x === 0.0));
                        $n = count($ri);

// Ks
                        $ks = isset($meas['ks']) && $meas['ks'] !== '' ? $toFloat($meas['ks']) : 2.0;

// Rm
                        if (isset($meas['calc_Rm']) && $meas['calc_Rm'] !== '') {
                            $rm = $toFloat($meas['calc_Rm']);
                        } else {
                            $rm = ($n > 0) ? array_sum($ri) / $n : 0.0;
                        }

// Sm
                        if (isset($meas['calc_Sm']) && $meas['calc_Sm'] !== '') {
                            $sm = $toFloat($meas['calc_Sm']);
                        } else {
                            $sm = 0.0;
                            if ($n > 1) {
                                $sumSq = 0.0;
                                foreach ($ri as $x) {
                                    $sumSq += ($x - $rm) * ($x - $rm);
                                }
                                $sm = sqrt($sumSq / ($n - 1));
                            }
                        }

// Bf (Vf)
                        if (isset($meas['calc_Vf']) && $meas['calc_Vf'] !== '') {
                            $bf = $toFloat($meas['calc_Vf']);
                        } else {
                            $bf = $rm - $ks * $sm;
                        }

// печать
                        $spec = (string)($tableRes['Specification'] ?? '');
                        if (mb_stripos($spec, 'класс бетона') !== false) {
                            $valToPrint = 'B' . $fmtRu($bf, 1);   // например B26,2 или B0,9
                        } else {
                            $valToPrint = $fmtRu($rm, 1);         // например 30,0
                        }

                        $table_nk[$k]->addCell(null, $cellAllCentered)
                            ->addText($valToPrint, ['size' => 10], $cellAllCentered);

                        // комментарий: старый ключ или новый из Meas
                        if (!empty($tableRes['Comment'])) {
                            $comment = $tableRes['Comment'];
                        } elseif (!empty($meas['comment'])) {
                            $comment = $meas['comment'];
                        }
                    }

                    // ---- Примечания (на всю ширину 8 колонок) ----
                    if (!empty($comment)) {
                        $comment = trim($comment);
                        $comment = str_replace('Примечание:', "Примечания:\n<w:br/>", $comment);
                        $comment = str_replace(';', "\n<w:br/>", $comment);

                        $table_nk[$k]->addRow(null, ['tblHeader' => true]);
                        $table_nk[$k]->addCell(null, $cellColSpan8)->addText(
                            $comment,
                            ['size' => 10],
                            ['align' => 'left', 'valign' => 'center']
                        );
                    }

                    // чтобы не выполнялся старый шаблон
                    continue;
                }

                /**
                 * =========================
                 * ВСЕ ОСТАЛЬНЫЕ protocol_type (ВАШ СТАРЫЙ КОД)
                 * =========================
                 */
                $table_nk[$k] = $section->addTable($styleTable);
                $table_nk[$k]->addRow(null, array('tblHeader' => true));
                $table_nk[$k]->addCell(null, $cellRowSpan)->addText('Наименование и месторасположение конструкции', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellRowSpan)->addText('Дата бетонирования', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellRowSpan)->addText('Определяемые характеристики конструкции', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellRowSpan)->addText('Ед. изм.', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellColSpan2)->addText('Требование к характеристике', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellRowSpan)->addText('Нормативный документ на метод испытания (раздел, пункт)', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellColSpan2)->addText('Результаты испытаний', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellRowSpan)->addText('Соответствие характеристики требованиям нормативной (проектной) документации', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addRow(null, array('tblHeader' => true));
                $table_nk[$k]->addCell(null, $cellRowContinue);
                $table_nk[$k]->addCell(null, $cellRowContinue);
                $table_nk[$k]->addCell(null, $cellRowContinue);
                $table_nk[$k]->addCell(null, $cellRowContinue);
                $table_nk[$k]->addCell(null)->addText('Нормативная (проектная) документация (раздел, пункт)', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null)->addText('Нормативное значение', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellRowContinue);
                $table_nk[$k]->addCell(null)->addText('Фактическое единичное значение характеристики (по участкам конструкции)', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null)->addText('Фактическое среднее значение характеристики конструкции', array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell(null, $cellRowContinue);
                $table_nk[$k]->addRow(null, array('tblHeader' => true));
                $table_nk[$k]->addCell()->addText(1, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(2, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(3, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(4, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(5, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(6, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(7, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(8, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(9, array('size' => 10), $cellAllCentered);
                $table_nk[$k]->addCell()->addText(10, array('size' => 10), $cellAllCentered);

                $curId = 0;
                $comment = '';
                foreach ($val as $key => $tableRes) {
                    if ($key === 'name_table') {
                        $tableAllNk[$k] = [$key => $tableRes];
                        continue;
                    }
                    if ($key === 'count') {
                        continue;
                    }
                    $table_nk[$k]->addRow();
                    if ($tableRes['id'] != $curId) {
                        $curId = $tableRes['id'];
                        if (in_array($protocolInformation['protocol_type'], [3, 5, 60])) {
                            $protocolInformation['Description'] = preg_replace('~<w:(?:br|tab)\s*/>~iu', '',  $protocolInformation['Description']);
                            $protocolInformation['Description'] = str_replace(["\r\n", "\n", "\r", "\t", "<w:br/>"], '', $protocolInformation['Description']);
                            $protocolInformation['Description'] = preg_replace('~<w:i\b[^>]*/>~iu', '', $protocolInformation['Description']);
                            $protocolInformation['Description'] = preg_replace('~<w:rPr\b[^>]*>.*?</w:rPr>~isu', '', $protocolInformation['Description']);
                            $protocolInformation['Description'] = preg_replace('~<[^>]+>~', '', $protocolInformation['Description']);
                            $protocolInformation['Description'] = str_replace(' Класс бетона', '. Класс бетона', $protocolInformation['Description']);
                            $table_nk[$k]->addCell(null, $cellRowSpan)->addText($protocolInformation['Description'], array('size' => 10), $cellAllCentered);
                            $table_nk[$k]->addCell(null, $cellRowSpan)->addText($tableRes['Date'], array('size' => 10), $cellAllCentered);
                        } else {
                            $table_nk[$k]->addCell(null, $cellRowSpan)->addText($tableRes['Object'], array('size' => 10), $cellAllCentered);
                            $table_nk[$k]->addCell(null, $cellRowSpan)->addText($tableRes['Date'], array('size' => 10), $cellAllCentered);
                        }
                    } else {
                        $table_nk[$k]->addCell(null, $cellRowContinue);
                        $table_nk[$k]->addCell(null, $cellRowContinue);
                    }
                    if (in_array($protocolInformation['protocol_type'], [60])) {
                        if ($tableRes['Specification'] == 'Фактический класс бетона по прочности') {
                            $tableRes['Specification'] = 'Фактический класс бетона по прочности на сжатие';
                        }
                    }
                    $textCell = $table_nk[$k]->addCell(null, $cellAllCentered);
                    $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'], array('size' => 10), $cellAllCentered);
                    $table_nk[$k]->addCell(null, $cellAllCentered)->addText($tableRes['Ed'], array('size' => 10), $cellAllCentered);
                    $table_nk[$k]->addCell(null, $cellAllCentered)->addText($this->normDocToText($tableRes['Normdoc']), array('size' => 10), $cellAllCentered);
                    $table_nk[$k]->addCell(null, $cellAllCentered)->addText($tableRes['Normval'], array('size' => 10), $cellAllCentered);
                    $table_nk[$k]->addCell(null, $cellAllCentered)->addText($tableRes['Normdocmet'], array('size' => 10), $cellAllCentered);
                    $table_nk[$k]->addCell(null, $cellAllCentered)->addText($tableRes['SingleValues'], array('size' => 10), $cellAllCentered);
                    $table_nk[$k]->addCell(null, $cellAllCentered)->addText($tableRes['Values'], array('size' => 10), $cellAllCentered);
                    $table_nk[$k]->addCell(null, $cellAllCentered)->addText($tableRes['Result'], array('size' => 10), $cellAllCentered);
                    if (!empty($tableRes['Comment'])) {
                        $comment = $tableRes['Comment'];
                    }
                }

                if (!empty($comment)) {
                    $comment = str_replace('по прочности по схеме В (п. 4.5 ГОСТ 18105-2018).', 'по прочности по схеме В (п. 4.5 ГОСТ 18105-2018);', $comment);
                    $comment = trim($comment);
                    $comment = str_replace('Примечание:', "Примечания:\n<w:br/>", $comment);
                    $comment = str_replace(' фактический', "- фактический", $comment);
                    $comment = str_replace(' Среднеквадратическое', "- среднеквадратическое", $comment);
                    $comment = str_replace('бетона, рассчитанное', "бетона Sm, рассчитанное", $comment);
                    $comment = str_replace(' Sm =', "", $comment);
                    $comment = str_replace('%;', "%,", $comment);
                    $comment = str_replace(';', "\n<w:br/>", $comment);

                    $table_nk[$k]->addRow(null, array('tblHeader' => true));
                    $table_nk[$k]->addCell(null, $cellColSpan10)->addText(
                        $comment,
                        array('size' => 10),
                        [
                            'align'  => 'left',
                            'valign' => 'center',
                        ]
                    );
                }
            }


            if ($tableData['gradation']) {
                $section = $phpWord->addSection();
                $gradationTables = [];
                $gradationRepl = [];
                $plotBlocks = [];
                $plotTable = [];
                $plotImages = [];
                $plotCounter = 1;

                if (in_array($protocolInformation['protocol_type'], [3, 4, 60])) { // Схема "В"
                    foreach ($tableData['gradation'] as $k => $val) {
                        $gradationTables[$k] = $section->addTable($styleTable);
                        $gradationTables[$k]->addRow(null, array('tblHeader' => true));
                        $gradationTables[$k]->addCell(null, $cellRowSpan)->addText('Наименование конструкции, дата бетонирования', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null, $cellRowSpan)->addText($val['MeasuringDevice'] === 'УКС' ? 'Скорость распространения ультразвука, м/с' : 'Прочность бетона на сжатие, ИПС, МПа', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null, $cellColSpan2)->addText('Прочность, МПа', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null, $cellRowSpan)->addText('Условие отбраковки |RiH-Riф|/S', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addRow(null, array('tblHeader' => true));
                        $gradationTables[$k]->addCell(null, $cellRowContinue);
                        $gradationTables[$k]->addCell(null, $cellRowContinue);
                        $gradationTables[$k]->addCell(null)->addText('По результатам испытаний методом отрыва со скалыванием', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null)->addText('По градуировочной зависимости', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null, $cellRowContinue);
                        $i = 0;
                        foreach ($val['Mean'] as $key => $res) {
                            //$this->pre($val['Mean']);
                            $gradationTables[$k]->addRow();
                            if ($i === 0) {
                                $gradationTables[$k]->addCell(null, $cellRowBoth)->addText($val['Names'], array('size' => 10), $cellBothCentered);
                            } else {
                                $gradationTables[$k]->addCell(null, $cellRowContinue);
                            }
                            $i++;
                            $gradationTables[$k]->addCell(null, $cellAllCentered)->addText($res, array('size' => 10), $cellAllCentered);
                            $gradationTables[$k]->addCell(null, $cellAllCentered)->addText($val['ShearStrength'][$key], array('size' => 10), $cellAllCentered);
                            $gradationTables[$k]->addCell(null, $cellAllCentered)->addText($val['GradationStrength'][$key], array('size' => 10), $cellAllCentered);
                            $gradationTables[$k]->addCell(null, $cellAllCentered)->addText($val['Condition'][$key], array('size' => 10), $cellAllCentered);
                        }

                        $val['Comment'] = preg_replace('/г\.\s*<w:br\/>/', 'г.', $val['Comment']);
                        $val['Note'] = str_replace('формулами представленными', 'формулами, представленными', $val['Note']);

                        if (!empty($val['Comment'])) {
                            $gradationTables[$k]->addRow(null, array('tblHeader' => true));
                            $gradationTables[$k]->addCell(null, $cellColBothSpan10)->addText($val['Comment'], array('size' => 10), array('align' => 'left', 'valign' => 'center'));
                        }
                        if (!empty($val['Note'])) {
                            $gradationTables[$k]->addRow(null, array('tblHeader' => true));
                            $gradationTables[$k]->addCell(null, $cellColBothSpan10)->addText($val['Note'], array('size' => 10), $cellBothCentered);
                        }

                        $gradationRepl[$k] = ['name_table' => $val['table_name']];


                        // График
                        $plotBlocks[$k] = ['plot_name' => $val['plot_name']];
                        $plotTable[$k] = $section->addTable($cellHCentered);
                        $plotTable[$k]->addRow();
                        $plotTable[$k]->addCell()->addText('${plotImages}');
                        $plotTable[$k]->addRow();
                        $plotTable[$k]->addCell()->addText("Рисунок A.{$plotCounter} – Графическое изображение градуировочной зависимости <w:br/>", ['size' => 10], $cellHCentered);
                        $plotTable[$k]->addRow();

                        $cell = $plotTable[$k]->addCell(null, ['valign' => 'center']);

                        // Исходный текст
                        $desc = $val['Description'] ?? '';

                        // 0) Нормализуем переносы ДО regex-замен (иначе правила 5/6 не сработают)
                        $desc = preg_replace('~<w:br\s*/?>~iu', "\n", $desc);     // если вдруг остались Word-теги
                        $desc = str_replace(["\r\n", "\r"], "\n", $desc);

                        // 1) Ваши замены + условия про пустую строку (5/6)
                        $repl = [
                            // 1) уравнение -> шаблон (значения любые)
                            //    (сделал [\s\S]*? вместо .*? чтобы матчило даже если внутри есть переносы)
                            '/Установленная\s+градуировочная\s+зависимость\s+описывается\s+уравнением\s*R\s*=\s*[\s\S]*?,\s*где\s*H\s*[–-]\s*прочность\s+бетона,\s*полученная\s+косвенным\s+методом,\s*МПа\./u'
                            => 'Установленная градуировочная зависимость описывается уравнением R = …  H +  …, где H – прочность бетона, полученная косвенным методом, МПа.',

                            // 2) возраст: "в возрасте 60 суток и более." / "в возрасте 60 суток."
                            '/(в\s+возрасте)\s*\d+\s*суток(?:\s*и\s*более)?\s*\./ui'
                            => '$1 ..  суток.',

                            // 3) класс бетона: "класса В30" -> "класса В.."
                            '/(класса\s*В)\s*\d+/ui'
                            => '$1..',

                            // 4) диапазон прочностей
                            '/(в\s+диапазоне\s+прочностей\s+от)\s*\d+(?:[.,]\d+)?\s*до\s*\d+(?:[.,]\d+)?\s*МПа\./ui'
                            => '$1 …. до …. МПа.',

                            // 5) Убрать пустую строку перед
                            // "Построенная градуировочная зависимость может быть использована"
                            '/(?:\n[ \t\xC2\xA0]*){2,}(?=\s*Построенная\s+градуировочная\s+зависимость\s+может\s+быть\s+использована)/u'
                            => "\n",

                            // 6) Сделать ОДНУ пустую строку после "... суток."
                            // перед "Градуировочная зависимость применима..."
                            '/(суток\.)[ \t\xC2\xA0]*(?:\n[ \t\xC2\xA0]*)*(?=Градуировочная\s+зависимость\s+применима)/u'
                            => "$1\n\n",
                        ];

                        $desc = preg_replace(array_keys($repl), array_values($repl), $desc);
                        $desc = str_replace('Примечание', 'Примечания', $desc);

                        // 2) Нормализация пробелов/пустых строк перед выводом
                        $desc = preg_replace("~[ \t\xC2\xA0]+\n~u", "\n", $desc); // пробелы перед переносом
                        $desc = preg_replace("~\n[ \t\xC2\xA0]+~u", "\n", $desc); // пробелы после переноса
                        $desc = preg_replace("~\n[ \t\xC2\xA0]*\n~u", "\n\n", $desc); // пустые строки -> ровно одна пустая
                        $desc = preg_replace("~\n{3,}~", "\n\n", $desc); // 3+ переносов -> \n\n
                        $desc = trim($desc);

                        // 3) Вывод: строка == абзац, пустая строка == addTextBreak(1)
                        $lines = explode("\n", $desc);

                        $firstPrinted = true;
                        $prevWasEmpty = false;

                        foreach ($lines as $line) {
                            $lineTrim = trim($line, " \t\xC2\xA0");

                            if ($lineTrim === '') {
                                // одна пустая строка между абзацами
                                if (!$firstPrinted && !$prevWasEmpty) {
                                    $cell->addTextBreak(1);
                                    $prevWasEmpty = true;
                                }
                                continue;
                            }

                            $prevWasEmpty = false;

                            $cell->addText($lineTrim, ['size' => 10], [
                                'align'       => 'both',
                                'spaceBefore' => $firstPrinted ? 5 : 0,
                                'spaceAfter'  => 0,
                            ]);

                            $firstPrinted = false;
                        }
                        $plotImages[$k] = $val['PlotPath']; // путь до рисунка графика
                        $plotCounter++;
                    }
                } elseif (in_array($protocolInformation['protocol_type'], [5])) {
                    foreach ($tableData['gradation'] as $k => $val) {
                        $gradationTables[$k] = $section->addTable($styleTable);
                        $gradationTables[$k]->addRow(null, array('tblHeader' => true));
                        $gradationTables[$k]->addCell(null, $cellRowSpan)->addText('Наименование конструкции и дата бетонирования', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null, $cellColSpan3)->addText('Прочность, МПа', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null, $cellRowSpan)->addText('Условие отбраковки |RiH-Riф|/S', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addRow(null, array('tblHeader' => true));
                        $gradationTables[$k]->addCell(null, $cellRowContinue);
                        $gradationTables[$k]->addCell(null, $cellColSpan2)->addText('По результатам испытаний методом отрыва со скалыванием', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null)->addText('По градуировочной зависимости', array('size' => 10), $cellAllCentered);
                        $gradationTables[$k]->addCell(null, $cellRowContinue);
                        $i = 0;
                        foreach ($val['DirectMethod'] as $key => $res) {
                            $gradationTables[$k]->addRow();
                            if ($i === 0) {
                                $gradationTables[$k]->addCell(null, $cellRowSpan)->addText($val['NameForProtocol'], array('size' => 10), $cellAllCentered);
                            } else {
                                $gradationTables[$k]->addCell(null, $cellRowContinue);
                            }
                            $i++;
                            $gradationTables[$k]->addCell(null, $cellAllCentered)->addText("О{$i}", array('size' => 10), $cellAllCentered);
                            $gradationTables[$k]->addCell(null, $cellAllCentered)->addText($res, array('size' => 10), $cellAllCentered);
                            $gradationTables[$k]->addCell(null, $cellAllCentered)->addText($val['IndirectMethod'][$key], array('size' => 10), $cellAllCentered);
                            $gradationTables[$k]->addCell(null, $cellAllCentered)->addText($val['RatioValue'][$key], array('size' => 10), $cellAllCentered);
                        }

                        if (!empty($val['Description'])) {
                            $gradationTables[$k]->addRow(null, array('tblHeader' => true));
                            $gradationTables[$k]->addCell(null, $cellColBothSpan10)->addText($val['Description'], array('size' => 10), $cellBothCentered);
                        }

                        $gradationRepl[$k] = ['name_table' => $val['table_name']];
                    }
                }


                //Рисунок расположения участков проведения испытаний
                $drawingNumber = 1;
                $tableDrawing = [];
                $replacementDrawing = [];
                $section = $phpWord->addSection();
                foreach ($tableData['drawing'] as $k => $val) {
                    if (
                        !str_ends_with($val['path'], '.jpg') && !str_ends_with($val['path'], '.jpeg') &&
                        !str_ends_with($val['path'], '.png')
                    ) {
                        continue;
                    }

                    $tableDrawing[$k] = $section->addTable($cellHCentered);
                    $tableDrawing[$k]->addRow();
                    $tableDrawing[$k]->addCell()->addText('${imageDrawing}');
                    $tableDrawing[$k]->addRow();
                    $tableDrawing[$k]->addCell()->addText("Рисунок Б.{$drawingNumber} – Схема расположения участков проведения испытаний <w:br/>", ['size' => 10], $cellHCentered);

                    $replacementDrawing[$k] = [
                        'numTable' => '',
                        'table_d' => $val['table_name'],
                    ];

                    $drawingNumber++;
                }
            }

            /*if ($tableData['gradation']) {
                $section = $phpWord->addSection();
                $gradation = [];
                $gradationAllNk = [];
                if (in_array($protocolInformation['protocol_type'], [3, 4])) {
                    foreach ($tableData['gradation'] as $k => $val) {
                        $gradation[$k] = $section->addTable($styleTable);
                        $gradation[$k]->addRow(null, array('tblHeader' => true));
                        $gradation[$k]->addCell(null, $cellRowSpan)->addText('Наименование, дата изготовления контрольных образцов-кубов', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null, $cellRowSpan)->addText($val['MeasuringDevice'] === 'УКС' ? 'Скорость распространения ультразвука, м/с' : 'Прочность бетона на сжатие, ИПС, МПа', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null, $cellColSpan2)->addText('Прочность, МПа', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null, $cellRowSpan)->addText('Условие отбраковки |RiH-Riф|/S', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addRow(null, array('tblHeader' => true));
                        $gradation[$k]->addCell(null, $cellRowContinue);
                        $gradation[$k]->addCell(null, $cellRowContinue);
                        $gradation[$k]->addCell(null)->addText('По результатам испытаний методом отрыва со скалыванием', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null)->addText('По градуировочной зависимости', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null, $cellRowContinue);
                        $i = 0;
                        foreach ($val['Mean'] as $key => $res) {
                            $gradation[$k]->addRow();
                            if ($i === 0) {
                                $gradation[$k]->addCell(null, $cellRowSpan)->addText($val['Names'], array('size' => 10), $cellAllCentered);
                            } else {
                                $gradation[$k]->addCell(null, $cellRowContinue);
                            }
                            $i++;
                            $gradation[$k]->addCell(null, $cellAllCentered)->addText($res, array('size' => 10), $cellAllCentered);
                            $gradation[$k]->addCell(null, $cellAllCentered)->addText($val['ShearStrength'][$key], array('size' => 10), $cellAllCentered);
                            $gradation[$k]->addCell(null, $cellAllCentered)->addText($val['GradationStrength'][$key], array('size' => 10), $cellAllCentered);
                            $gradation[$k]->addCell(null, $cellAllCentered)->addText($val['Condition'][$key], array('size' => 10), $cellAllCentered);
                        }

                        if (!empty($val['Comment'])) {
                            $gradation[$k]->addRow(null, array('tblHeader' => true));
                            $gradation[$k]->addCell(null, $cellColSpan10)->addText($val['Comment'], array('size' => 10), array('align' => 'left', 'valign' => 'center'));
                        }
                        if (!empty($val['Note'])) {
                            $gradation[$k]->addRow(null, array('tblHeader' => true));
                            $gradation[$k]->addCell(null, $cellColSpan10)->addText($val['Note'], array('size' => 10), array('align' => 'left', 'valign' => 'center'));
                        }

                        $gradationAllNk[$k] = ['name_table' => $val['table_name']];
                    }
                } else {
                    foreach ($tableData['gradation'] as $k => $val) {
                        $gradation[$k] = $section->addTable($styleTable);
                        $gradation[$k]->addRow(null, array('tblHeader' => true));
                        $gradation[$k]->addCell(null, $cellRowSpan)->addText('Наименование, дата изготовления контрольных образцов-кубов', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null, $cellColSpan3)->addText('Прочность, МПа', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null, $cellRowSpan)->addText('Условие отбраковки |RiH-Riф|/S', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addRow(null, array('tblHeader' => true));
                        $gradation[$k]->addCell(null, $cellRowContinue);
                        $gradation[$k]->addCell(null, $cellColSpan2)->addText('По результатам испытаний методом отрыва со скалыванием', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null)->addText('По градуировочной зависимости', array('size' => 10), $cellAllCentered);
                        $gradation[$k]->addCell(null, $cellRowContinue);
                        $i = 0;
                        foreach ($val['DirectMethod'] as $key => $res) {
                            $gradation[$k]->addRow();
                            if ($i === 0) {
                                $gradation[$k]->addCell(null, $cellRowSpan)->addText($val['NameForProtocol'], array('size' => 10), $cellAllCentered);
                            } else {
                                $gradation[$k]->addCell(null, $cellRowContinue);
                            }
                            $i++;
                            $gradation[$k]->addCell(null, $cellAllCentered)->addText("О{$i}", array('size' => 10), $cellAllCentered);
                            $gradation[$k]->addCell(null, $cellAllCentered)->addText($res, array('size' => 10), $cellAllCentered);
                            $gradation[$k]->addCell(null, $cellAllCentered)->addText($val['IndirectMethod'][$key], array('size' => 10), $cellAllCentered);
                            $gradation[$k]->addCell(null, $cellAllCentered)->addText($val['RatioValue'][$key], array('size' => 10), $cellAllCentered);
                        }

                        if (!empty($val['Description'])) {
                            $gradation[$k]->addRow(null, array('tblHeader' => true));
                            $gradation[$k]->addCell(null, $cellColSpan10)->addText($val['Description'], array('size' => 10), array('align' => 'left', 'valign' => 'center'));
                        }

                        $gradationAllNk[$k] = ['name_table' => $val['table_name']];
                    }
                }


                $plotNumber = 1;
                $plot = [];
                $plotTable = [];
                $chartAllNk = [];
                $section = $phpWord->addSection();
                foreach ($tableData['gradation'] as $k => $val) {
                    $chartAllNk[$k] = [
                        'name_plot' => $val['name_plot'],
                        'chart_search' => $val['chart_search'],
                    ];

                    $plotTable[$k] = $section->addTable($cellHCentered);
                    $plotTable[$k]->addRow();
                    $plotTable[$k]->addCell()->addText('${myImage}');
                    $plotTable[$k]->addRow();
                    $plotTable[$k]->addCell()->addText("Рисунок A.{$plotNumber} – Графическое изображение градуировочной зависимости <w:br/>", ['size' => 10], $cellHCentered);
                    $plotTable[$k]->addRow();
                    $plotTable[$k]->addCell()->addText($val['Description'], ['size' => 10], ['spaceBefore' => 5, 'align' => 'left']);

                    $plot[$k] = $val['Chart'];

                    $plotNumber++;

                }

                $drawingNumber = 1;
                $tableDrawing = [];
                $replacementDrawing = [];
                $section = $phpWord->addSection();
                foreach ($tableData['drawing'] as $k => $val) {
                    if (!str_ends_with($val['path'], '.jpg') && !str_ends_with($val['path'], '.jpeg') &&
                        !str_ends_with($val['path'], '.png')) {
                        continue;
                    }

                    $tableDrawing[$k] = $section->addTable($cellHCentered);
                    $tableDrawing[$k]->addRow();
                    $tableDrawing[$k]->addCell()->addText('${imageDrawing}');
                    $tableDrawing[$k]->addRow();
                    $tableDrawing[$k]->addCell()->addText("Рисунок Б.{$drawingNumber} – Схема расположения участков проведения испытаний <w:br/>", ['size' => 10], $cellHCentered);

                    $replacementDrawing[$k] = [
                        'numTable' => '',
                        'table_d' => $val['table_name'],
                    ];

                    $drawingNumber++;
                }

            }*/
        }
        //		$this->pre($gradationRepl);
        // Расчуёт среднего значения с единичными значениями для стандартного протокола
        // (Данные для отдельной таблицы с единичными значениями, если отмечен checkbox "Выводить единичные значения в протокол?" и Тип протокола не упрощённый)



        if (!empty($tableData['sred_only']) && !$protocolShort) {
            $section = $phpWord->addSection();
            $table_sred = $section->addTable($styleTable);
            $table_sred->addRow(null, array('tblHeader' => true));
            $table_sred->addCell(null, $cellRowSpan)->addText('Объект исследований и испытаний (шифр проб/образцов в ИЦ)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowSpan)->addText('Определяемая характеристика (показатель)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowSpan)->addText('Ед. изм.', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellColSpan3)->addText('Требования нормативных документов', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowSpan)->addText('Документ, устанавливающий правила и методы исследований (испытаний) и измерений (раздел, пункт)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowSpan)->addText('Результаты исследований (испытаний) и измерений', array('size' => 10), $cellAllCentered);
            if ($results['no_compliance'] == 0) {
                $table_sred->addCell(null, $cellRowSpan)->addText('Соответствие характеристики (показателя) требованиям нормативной (проектной) документации', array('size' => 10), $cellAllCentered);
            }
            $table_sred->addRow(null, array('tblHeader' => true));
            $table_sred->addCell(null, $cellRowContinue);
            $table_sred->addCell(null, $cellRowContinue);
            $table_sred->addCell(null, $cellRowContinue);
            $table_sred->addCell(null)->addText('нормативная (проектная) документация (раздел, пункт)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null)->addText('наименование характеристики (показателя)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null)->addText('нормативное значение характеристики (показателя)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowContinue);
            $table_sred->addCell(null)->addText('Единичное', array('size' => 10), $cellAllCentered);
            //            $table_sred->addCell(null)->addText('Среднее', array('size' => 10), $cellAllCentered);
            if ($results['no_compliance'] == 0) {
                $table_sred->addCell(null, $cellRowContinue);
            }
            $table_sred->addRow(null, array('tblHeader' => true));
            $table_sred->addCell()->addText(1, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(2, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(3, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(4, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(5, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(6, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(7, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(8, array('size' => 10), $cellAllCentered);
            if ($results['no_compliance'] == 0) {
                $table_sred->addCell()->addText(9, array('size' => 10), $cellAllCentered);
            }
            $ugtp_desc_array = [];
            $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

            $topIndexNumber = 0;
            foreach ($tableData['sred_only'] as $key => $tableRes) {

                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $additionalTopIndex = "";

                if ($tableRes['ugtp_desc2']) {
                    $ugtpDescNotes = explode("\n<w:br/>", $tableRes['ugtp_desc2']);

                    // Берем только ПЕРВОЕ примечание для этой строки
                    $firstNote = trim($ugtpDescNotes[$topIndexNumber]);
                    if ($firstNote) {
                        $topIndexNumber++;

                        $additionalTopIndex = '';
                        $keyString = mb_str_split(strval($topIndexNumber));
                        foreach ($keyString as $keyStringValue) {
                            $additionalTopIndex .= $topIndexesArray[intval($keyStringValue)];
                        }
                        $additionalTopIndex .= ')';

                        $ugtp_desc_array[$topIndexNumber] = $firstNote;
                    }
                }
                $curId = 0;
                $table_sred->addRow();
                //                $this->pre($tableRes['Object']);
                if ($tableRes['id'] != $curId) {
                    $curId = $tableRes['id'];
                    $table_sred->addCell(null, $cellRowSpan)->addText($tableRes['Object'], array('size' => 10), $cellAllCentered);
                } else {
                    $table_sred->addCell(null, $cellRowContinue);
                }
                $textCell = $table_sred->addCell(null, $cellAllCentered);
                $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'], array('size' => 10), $cellAllCentered);
                $table_sred->addCell(null, $cellAllCentered)->addText($tableRes['Ed'], array('size' => 10), $cellAllCentered);
                $table_sred->addCell(null, $cellAllCentered)->addText($this->normDocToText($tableRes['Normdoc']), array('size' => 10), $cellAllCentered);
                $textCell = $table_sred->addCell(null, $cellAllCentered);
                $this->addTextWithUnicodeIndices($textCell, $this->normDocToText($tableRes['SpecificationTU']), array('size' => 10), $cellAllCentered);
                $table_sred->addCell(null, $cellAllCentered)->addText($this->normDocToText($tableRes['Normval']), array('size' => 10), $cellAllCentered);
                $table_sred->addCell(null, $cellAllCentered)->addText($tableRes['Normdocmet'], array('size' => 10), $cellAllCentered);
                $cell = $table_sred->addCell(null, $cellAllCentered);
                $textRun = $cell->addTextRun($cellAllCentered);
                $textRun->addText($tableRes['SingleValues'] ?? '', ['size' => 10]);
                if ($additionalTopIndex !== '') {
                    $parts = explode(')', $additionalTopIndex);
                    foreach ($parts as $i => $part) {
                        if ($part !== '') {
                            $textRun->addText($part, ['size' => 10, 'superScript' => true]);
                        }
                        if ($i < count($parts) - 1) {
                            $textRun->addText(')', ['size' => 10, 'superScript' => true]);
                        }
                    }
                }
                //                $table_sred->addCell(null, $cellAllCentered)->addText($tableRes['Values'], array('size' => 10), $cellAllCentered);
                if ($results['no_compliance'] == 0) {
                    $table_sred->addCell(null, $cellAllCentered)->addText($tableRes['Result'], array('size' => 10), $cellAllCentered);
                }
            }
            $indexesString = "";

            foreach ($ugtp_desc_array as $key => $value) {
                if (!$value) continue;

                $indexesString .= "\n<w:br/>$key. $value";
            }
            if (!empty($protocolInformation['dopInfo2'])) {
                if (substr($protocolInformation['dopInfo2'], -1) === "\n") {
                    $protocolInformation['dopInfo2'] = substr($protocolInformation['dopInfo2'], 0, -1);
                }
                $table_sred->addRow();
                //			$table_result->addCell($results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                $table_sred->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan10 : $cellColSpan9)
                    //				->addText(trim(str_replace(["\r\n", "\n", "\r"], '<w:br/>'. "\n", htmlspecialchars('Примечание: ' . $protocolInformation['dopInfo']))), array('size' => 10));
                    //				->addText(trim(str_replace(["\r\n", "\n", "\r", '<w:br/><w:br/>'], '<w:br/>', htmlspecialchars('Примечание: ' . $protocolInformation['dopInfo']))), array('size' => 10));
                    ->addText("" .
                        trim(str_replace(["\r\n", "\n", "\r", "\n<w:br/><w:br/>"], '<w:br/>', htmlspecialchars($protocolInformation['dopInfo2'])) . $indexesString), array('size' => 10));
            } else if ($indexesString) {
                $table_sred->addRow();
                $table_sred->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan10 : $cellColSpan9)
                    ->addText("" . substr($indexesString, 8), array('size' => 10), $paragraphStyleTableInfo);
            }
        } else if (!empty($tableData['sred']) && !$protocolShort) {
            $section = $phpWord->addSection();
            $table_sred = $section->addTable($styleTable);
            $table_sred->addRow(null, array('tblHeader' => true));
            $table_sred->addCell(null, $cellRowSpan)->addText('Объект исследований и испытаний (шифр проб/образцов в ИЦ)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowSpan)->addText('Определяемая характеристика (показатель)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowSpan)->addText('Ед. изм.', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellColSpan3)->addText('Требования нормативных документов', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowSpan)->addText('Документ, устанавливающий правила и методы исследований (испытаний) и измерений (раздел, пункт)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellColSpan2)->addText('Результаты исследований (испытаний) и измерений', array('size' => 10), $cellAllCentered);
            if ($results['no_compliance'] == 0) {
                $table_sred->addCell(null, $cellRowSpan)->addText('Соответствие характеристики (показателя) требованиям нормативной (проектной) документации', array('size' => 10), $cellAllCentered);
            }
            $table_sred->addRow(null, array('tblHeader' => true));
            $table_sred->addCell(null, $cellRowContinue);
            $table_sred->addCell(null, $cellRowContinue);
            $table_sred->addCell(null, $cellRowContinue);
            $table_sred->addCell(null)->addText('нормативная (проектная) документация (раздел, пункт)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null)->addText('наименование характеристики (показателя)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null)->addText('нормативное значение характеристики (показателя)', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null, $cellRowContinue);
            $table_sred->addCell(null)->addText('Единичное', array('size' => 10), $cellAllCentered);
            $table_sred->addCell(null)->addText('Среднее', array('size' => 10), $cellAllCentered);
            if ($results['no_compliance'] == 0) {
                $table_sred->addCell(null, $cellRowContinue);
            }
            $table_sred->addRow(null, array('tblHeader' => true));
            $table_sred->addCell()->addText(1, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(2, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(3, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(4, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(5, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(6, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(7, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(8, array('size' => 10), $cellAllCentered);
            $table_sred->addCell()->addText(9, array('size' => 10), $cellAllCentered);
            if ($results['no_compliance'] == 0) {
                $table_sred->addCell()->addText(10, array('size' => 10), $cellAllCentered);
            }
            $ugtp_desc_array = [];
            $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

            $curIdObj = '';
            $curIdSpec = '';
            $curIdEd = '';
            $curIdNorm = '';
            $topIndexNumber = 0;
            foreach ($tableData['sred'] as $key => $tableRes) {

                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $additionalTopIndex = "";

                if ($tableRes['ugtp_desc2']) {
                    $ugtpDescNotes = explode("\n<w:br/>", $tableRes['ugtp_desc2']);

                    // Берем только ПЕРВОЕ примечание для этой строки
                    $firstNote = trim($ugtpDescNotes[$topIndexNumber]);
                    if ($firstNote) {
                        $topIndexNumber++;

                        $additionalTopIndex = '';
                        $keyString = mb_str_split(strval($topIndexNumber));
                        foreach ($keyString as $keyStringValue) {
                            $additionalTopIndex .= $topIndexesArray[intval($keyStringValue)];
                        }
                        $additionalTopIndex .= ')';

                        $ugtp_desc_array[$topIndexNumber] = $firstNote;
                    }
                }
                $table_sred->addRow();
                //                $this->pre($tableRes['Object']);
                if ($tableRes['Object'] != $curIdObj) {
                    $table_sred->addCell(null, $cellRowSpan)->addText($tableRes['Object'], array('size' => 10), $cellAllCentered);
                    $curIdObj = $tableRes['Object'];
                } else {
                    $table_sred->addCell(null, $cellRowContinue);
                }
                if ($tableRes['Specification'] != $curIdSpec) {
                    $textCell = $table_sred->addCell(null, $cellRowSpan);
                    $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'], array('size' => 10), $cellAllCentered);
                    $curIdSpec = $tableRes['Specification'];
                } else {
                    $table_sred->addCell(null, $cellRowContinue);
                }
                if ($tableRes['Ed'] != $curIdEd) {
                    $table_sred->addCell(null, $cellRowSpan)->addText($tableRes['Ed'], array('size' => 10), $cellAllCentered);
                    $curIdEd = $tableRes['Ed'];
                } else {
                    $table_sred->addCell(null, $cellRowContinue);
                }
                //$table_sred->addCell(null, $cellAllCentered)->addText($tableRes['Specification'], array('size' => 10), $cellAllCentered);
                //$table_sred->addCell(null, $cellAllCentered)->addText($tableRes['Ed'], array('size' => 10), $cellAllCentered);
                $table_sred->addCell(null, $cellAllCentered)->addText($this->normDocToText($tableRes['Normdoc']), array('size' => 10), $cellAllCentered);
                $textCell = $table_sred->addCell(null, $cellAllCentered);
                $this->addTextWithUnicodeIndices($textCell, $this->normDocToText($tableRes['SpecificationTU']), array('size' => 10), $cellAllCentered);
                $table_sred->addCell(null, $cellAllCentered)->addText($this->normDocToText($tableRes['Normval']), array('size' => 10), $cellAllCentered);
                if ($tableRes['Normdocmet'] != $curIdNorm) {
                    $table_sred->addCell(null, $cellRowSpan)->addText($tableRes['Normdocmet'], array('size' => 10), $cellAllCentered);
                    $curIdNorm = $tableRes['Normdocmet'];
                } else {
                    $table_sred->addCell(null, $cellRowContinue);
                }
                //$table_sred->addCell(null, $cellAllCentered)->addText($tableRes['Normdocmet'], array('size' => 10), $cellAllCentered);
                $table_sred->addCell(null, $cellAllCentered)->addText($tableRes['SingleValues'], array('size' => 10), $cellAllCentered);
                $cell = $table_sred->addCell(null, $cellAllCentered);
                $textRun = $cell->addTextRun($cellAllCentered);
                $textRun->addText((string)($tableRes['Values'] ?? ''), ['size' => 10]);
                if ($additionalTopIndex !== '') {
                    $parts = explode(')', $additionalTopIndex);
                    foreach ($parts as $i => $part) {
                        if ($part !== '') {
                            $textRun->addText($part, ['size' => 10, 'superScript' => true]);
                        }
                        if ($i < count($parts) - 1) {
                            $textRun->addText(')', ['size' => 10, 'superScript' => true]);
                        }
                    }
                }
                if ($results['no_compliance'] == 0) {
                    $table_sred->addCell(null, $cellAllCentered)->addText($tableRes['Result'], array('size' => 10), $cellAllCentered);
                }
            }
            $indexesString = "";

            foreach ($ugtp_desc_array as $key => $value) {
                if (!$value) continue;

                $indexesString .= "\n<w:br/>$key. $value";
            }
            if (!empty($protocolInformation['dopInfo2'])) {
                if (substr($protocolInformation['dopInfo2'], -1) === "\n") {
                    $protocolInformation['dopInfo2'] = substr($protocolInformation['dopInfo2'], 0, -1);
                }
                $table_sred->addRow();
                //			$table_result->addCell($results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                $table_sred->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan10 : $cellColSpan9)
                    //				->addText(trim(str_replace(["\r\n", "\n", "\r"], '<w:br/>'. "\n", htmlspecialchars('Примечание: ' . $protocolInformation['dopInfo']))), array('size' => 10));
                    //				->addText(trim(str_replace(["\r\n", "\n", "\r", '<w:br/><w:br/>'], '<w:br/>', htmlspecialchars('Примечание: ' . $protocolInformation['dopInfo']))), array('size' => 10));
                    ->addText("" .
                        trim(str_replace(["\r\n", "\n", "\r", "\n<w:br/><w:br/>"], '<w:br/>', htmlspecialchars($protocolInformation['dopInfo2'])) . $indexesString), array('size' => 10));
            } else if ($indexesString) {
                $table_sred->addRow();
                $table_sred->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan10 : $cellColSpan9)
                    ->addText("" . substr($indexesString, 8), array('size' => 10), $paragraphStyleTableInfo);
            }
        }

        //Таблица результатов
        if ($protocolShort) {
            //$this->pre($results);
            if (!empty($frost)) {
                //$this->pre($frost);
                $section = $phpWord->addSection();
                $table_result = $section->addTable($styleTable);
                $table_result->addRow(null, array('tblHeader' => true));
                $table_result->addCell(self::percentToTwips(15), $cellRowSpan)->addText('Метод испытаний, число циклов замораживания и оттаивания', $FontStyle, $cellAllCentered);
                $table_result->addCell(self::percentToTwips(25), $cellRowSpan)->addText('Определяемые характеристики контрольных образцов', $FontStyle, $cellAllCentered);
                $table_result->addCell(self::percentToTwips(5), $cellRowSpan)->addText('Ед. изм.', $FontStyle, $cellAllCentered);
                $table_result->addCell(self::percentToTwips(10), $cellRowSpan)->addText('Результаты испытаний контрольных образцов', $FontStyle, $cellAllCentered);
                $table_result->addCell(self::percentToTwips(25), $cellRowSpan)->addText('Определяемые характеристики основных образцов', $FontStyle, $cellAllCentered);
                $table_result->addCell(self::percentToTwips(5), $cellRowSpan)->addText('Ед. изм.', $FontStyle, $cellAllCentered);
                $table_result->addCell(self::percentToTwips(22), $cellRowSpan)->addText('Результаты испытаний основных образцов', $FontStyle, $cellAllCentered);

                $table_result->addRow();
                $table_result->addCell(null, $cellRowSpan)->addText($frost['Normdocmet'], $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('Наличие трещин, сколов, шелушения', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('-', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlDamage']), $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('Наличие трещин, сколов, шелушения', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('-', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainDamage']), $FontStyle, $cellAllCentered);

                $table_result->addRow();
                $table_result->addCell(null, $cellRowContinue);
                $table_result->addCell(null, $cellAllCentered)->addText('Среднее уменьшение массы образцов', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('%', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlMass']), $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('Среднее уменьшение массы образцов', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('%', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainMass']), $FontStyle, $cellAllCentered);
                $frost['ControlStrength'] = str_replace('.', ',', $frost['ControlStrength']);
                $frost['MainStrength'] = str_replace('.', ',', $frost['MainStrength']);
                $table_result->addRow();
                $table_result->addCell(null, $cellRowContinue);
                $table_result->addCell(null, $cellAllCentered)->addText('Прочность при сжатии насыщенных образцов', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('МПа', $FontStyle, $cellAllCentered);
                //$table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlStrength']), array('size' => 10), $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>", "<w:br/>"], "\n<w:br/>", $frost['ControlStrength'])), $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('Прочность при сжатии образцов после испытания', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('МПа', $FontStyle, $cellAllCentered);
                //$table_frost->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainStrength']), array('size' => 10), $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>", "<w:br/>"], "\n<w:br/>", $frost['MainStrength'])), $FontStyle, $cellAllCentered);

                $table_result->addRow();
                $table_result->addCell(null, $cellRowContinue);
                $table_result->addCell(null, $cellAllCentered)->addText('Средняя прочность при сжатии насыщенных образцов', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('МПа', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlMedium']), $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('Средняя прочность при сжатии образцов после испытания', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('МПа', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainMedium']), $FontStyle, $cellAllCentered);

                $table_result->addRow();
                $table_result->addCell(null, $cellRowContinue);
                $table_result->addCell(null, $cellAllCentered)->addText('Нижняя граница доверительного интервала XminI', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('МПа', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['ControlBottomLine']), $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('Нижняя граница доверительного интервала XminII', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText('МПа', $FontStyle, $cellAllCentered);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace('.', ',', $frost['MainBottomLine']), $FontStyle, $cellAllCentered);

                $table_result->addRow();

                if ($frost['com']) {
                    $noteText = "Примечания: {$frost['com']} <w:br/> Образцы не выдержали испытание на морозостойкость и не соответствуют марке по морозостойкости {$frost['Mark']}";
                } else {
                    $noteText = "Примечания: Соотношение XminII ≥ 0,9 XminI {$frost['Ratio']} <w:br/> Образцы {$frost['Tested']} испытание на морозостойкость и {$frost['Match']} марке по морозостойкости {$frost['Mark']}";
                }

                $cell = $table_result->addCell(null, ['gridSpan' => 8, 'valign' => 'center']);
                $textRun = $cell->addTextRun($cellAllCentered);
                $this->appendTextWithUnicodeIndices($textRun, $noteText, $FontStyle);


                //$tableAllResult[] = $frost;
            } elseif (!empty($tableData['sred']) || !empty($tableData['sred_only'])) { // Сокращённый протокол: единичные (в т.ч. только единичные) + обычные/средние строки в одной таблице

                $section = $phpWord->addSection();
                $table_result = $section->addTable($styleTable);

                /**
                 * ---- ФИКСИРУЕМ ШИРИНЫ КОЛОНОК (чтобы не пропадало "Среднее") ----
                 */
                $w1 = ($results['no_compliance'] == 0 ? 1400 : 2600); // Specification
                $w2 = 800;                                            // Ed
                $w3 = 1400;                                           // Normdoc
                $w4 = 1400;                                           // SpecificationTU
                $w5 = 1200;                                           // Normval
                $w6 = 1800;                                           // Normdocmet
                $w7 = ($results['no_compliance'] == 0 ? 750 : 480);    // SingleValues (Единичное)
                $w8 = 800;                                            // Values (Среднее)
                $w9 = 1400;                                           // Result (если есть)

                $wReq  = $w3 + $w4 + $w5; // colspan 3 "Требования нормативных документов"
                $wFact = $w7 + $w8;       // colspan 2 "Фактические значения показателя"

                /**
                 * -------------------- HEADER --------------------
                 */
                $table_result->addRow(null, ['tblHeader' => true]);
                $table_result->addCell($w1, ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
                $table_result->addCell($w2, ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);

// colspan 3
                $table_result->addCell($wReq, $cellColSpan3)->addText('Требования нормативных документов', $FontStyle, $paragraphStyle);

                $table_result->addCell($w6, ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);

// colspan 2
                $table_result->addCell($wFact, $cellColSpan2)->addText('Фактические значения показателя', $FontStyle, $paragraphStyle);

                if ($results['no_compliance'] == 0) {
                    $table_result->addCell($w9, ['vMerge' => 'restart'])->addText('Соответствие характеристики требованиям нормативной (проектной) документации', $FontStyle, $paragraphStyle);
                }

                $table_result->addRow(null, ['tblHeader' => true]);
                $table_result->addCell($w1, $cellRowContinue);
                $table_result->addCell($w2, $cellRowContinue);
                $table_result->addCell($w3)->addText('нормативная (проектная) документация (раздел, пункт)', $FontStyle, $paragraphStyle);
                $table_result->addCell($w4)->addText('наименование показателя', $FontStyle, $paragraphStyle);
                $table_result->addCell($w5)->addText('нормативное значение показателя', $FontStyle, $paragraphStyle);
                $table_result->addCell($w6, $cellRowContinue);
                $table_result->addCell($w7)->addText('Единичное', $FontStyle, $paragraphStyle);
                $table_result->addCell($w8)->addText('Среднее', $FontStyle, $paragraphStyle);
                if ($results['no_compliance'] == 0) {
                    $table_result->addCell($w9, $cellRowContinue);
                }

                $table_result->addRow(null, ['tblHeader' => true]);
                $table_result->addCell($w1)->addText(1, $FontStyle, $paragraphStyle);
                $table_result->addCell($w2)->addText(2, $FontStyle, $paragraphStyle);
                $table_result->addCell($w3)->addText(3, $FontStyle, $paragraphStyle);
                $table_result->addCell($w4)->addText(4, $FontStyle, $paragraphStyle);
                $table_result->addCell($w5)->addText(5, $FontStyle, $paragraphStyle);
                $table_result->addCell($w6)->addText(6, $FontStyle, $paragraphStyle);
                $table_result->addCell($w7)->addText(7, $FontStyle, $paragraphStyle);
                $table_result->addCell($w8)->addText(8, $FontStyle, $paragraphStyle);
                if ($results['no_compliance'] == 0) {
                    $table_result->addCell($w9)->addText(9, $FontStyle, $paragraphStyle);
                }

                /**
                 * -------------------- BODY (деление ячеек по Normdoc/Normval) --------------------
                 */
                $ugtp_desc_array = [];
                $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
                $topIndexNumber = 0;

                $toArr = function ($v): array {
                    if (is_array($v)) {
                        $v = array_values($v);
                        return count($v) ? $v : ['-'];
                    }
                    if ($v === null || $v === '') return ['-'];
                    return [$v];
                };

                $padTo = function (array $arr, int $n, $pad = '-'): array {
                    $arr = array_values($arr);
                    while (count($arr) < $n) $arr[] = $pad;
                    return $arr;
                };

                $repeatOrPad = function ($v, int $n, $pad = '-') use ($padTo): array {
                    if (is_array($v)) return $padTo($v, $n, $pad);
                    $v = ($v === null || $v === '') ? $pad : $v;
                    return array_fill(0, $n, $v);
                };

                foreach ($results as $key => $tableRes) {
                    if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                        continue;
                    }

                    // сноска
                    $additionalTopIndex = "";
                    if (!empty($tableRes['ugtp_desc'])) {
                        $topIndexNumber++;
                        $keyString = mb_str_split((string)$topIndexNumber);
                        foreach ($keyString as $digit) {
                            $additionalTopIndex .= $topIndexesArray[(int)$digit];
                        }
                        $additionalTopIndex .= ')';
                        $ugtp_desc_array[$topIndexNumber] = $tableRes['ugtp_desc'];
                    }

                    // чистим SingleValues как было
                    $singleValuesText = $tableRes['SingleValues'] ?? '-';
                    if (!empty($singleValuesText)) {
                        $singleValuesText = preg_replace('/\s+/u', '', (string)$singleValuesText);
                        $singleValuesText = trim(str_replace(
                            ["\r\n", "\n", "\r", "<w:br/><w:br/>", "<w:br/>"],
                            "\n<w:br/>",
                            $singleValuesText
                        ));
                    } else {
                        $singleValuesText = '-';
                    }

                    // делимые поля
                    $normdocArr = $toArr($tableRes['Normdoc'] ?? '-');
                    $normvalArr = $toArr($tableRes['Normval'] ?? '-');

                    $n = max(count($normdocArr), count($normvalArr));
                    $normdocArr = $padTo($normdocArr, $n, '-');
                    $normvalArr = $padTo($normvalArr, $n, '-');

                    // эти повторяем (чтобы не превращались во 2-й строке в "-")
                    $specTuArr = $repeatOrPad($tableRes['SpecificationTU'] ?? '-', $n, '-');
                    $methodArr = $repeatOrPad($tableRes['Normdocmet'] ?? '-', $n, '-');

                    $methodUnique   = array_values(array_unique(array_map('strval', $methodArr)));
                    $methodIsSingle = (count($methodUnique) === 1);

                    $valuesText = $tableRes['Values'] ?? '-';
                    $resultText = $tableRes['Result'] ?? '-';

                    // Строка «только единичные значения»: «Среднее» = "-", значения лежат в колонке «Единичное»
                    $noteInSingleCell = ($singleValuesText !== '-' && ($valuesText === '-' || $valuesText === '' || $valuesText === null));

                    for ($i = 0; $i < $n; $i++) {
                        $table_result->addRow('auto');

                        // 1 Spec (vMerge внутри результата)
                        $cell = $table_result->addCell($w1, array_merge($cellAllCentered, ['vMerge' => ($i === 0 ? 'restart' : 'continue')]));
                        if ($i === 0) $this->addTextWithUnicodeIndices($cell, $tableRes['Specification'] ?? '-', $FontStyle, $paragraphStyle);

                        // 2 Ed
                        $cell = $table_result->addCell($w2, array_merge($cellAllCentered, ['vMerge' => ($i === 0 ? 'restart' : 'continue')]));
                        if ($i === 0) $cell->addText($tableRes['Ed'] ?? '-', $FontStyle, $paragraphStyle);

                        // 3 Normdoc (делим)
                        $table_result->addCell($w3, $cellAllCentered)
                            ->addText((string)$normdocArr[$i], $FontStyle, $paragraphStyle);

                        // 4 SpecificationTU (повторяем)
                        $textCell = $table_result->addCell($w4, $cellAllCentered);
                        $this->addTextWithUnicodeIndices($textCell, (string)$specTuArr[$i], $FontStyle, $paragraphStyle);

                        // 5 Normval (делим)
                        $nv = (string)$normvalArr[$i];
                        if (strpos($nv, 'мелкозернистого') !== false) {
                            $nv = str_replace('мелкозернистого', "мелкозернис-\n<w:br/>того", $nv);
                        }
                        $table_result->addCell($w5, $cellAllCentered)
                            ->addText($nv, $FontStyle, $paragraphStyle);

                        // 6 Normdocmet
                        if ($methodIsSingle) {
                            $cell = $table_result->addCell($w6, array_merge($cellAllCentered, ['vMerge' => ($i === 0 ? 'restart' : 'continue')]));
                            if ($i === 0) $cell->addText((string)$methodUnique[0], $FontStyle, $paragraphStyle);
                        } else {
                            $table_result->addCell($w6, $cellAllCentered)
                                ->addText((string)$methodArr[$i], $FontStyle, $paragraphStyle);
                        }

                        // 7 SingleValues (Единичное)
                        $cell = $table_result->addCell($w7, array_merge($cellAllCentered, ['vMerge' => ($i === 0 ? 'restart' : 'continue')]));
                        if ($i === 0) {
                            $textRun = $cell->addTextRun($paragraphStyle);
                            if ($additionalTopIndex !== '' && $noteInSingleCell) {
                                // Сноска относится ко всем единичным значениям: ставим её у средней строки блока
                                $svParts = explode("\n<w:br/>", $singleValuesText);
                                $svLast  = count($svParts) - 1;
                                $svMid   = intdiv($svLast, 2);
                                foreach ($svParts as $svI => $svPart) {
                                    $textRun->addText($svPart, $FontStyle);
                                    if ($svI === $svMid) {
                                        $textRun->addText(rtrim($additionalTopIndex, ')'), array_merge($FontStyle, ['superScript' => true]));
                                        $textRun->addText(')', array_merge($FontStyle, ['superScript' => true]));
                                    }
                                    if ($svI < $svLast) {
                                        $textRun->addText("\n<w:br/>", $FontStyle);
                                    }
                                }
                            } else {
                                $textRun->addText($singleValuesText, $FontStyle);
                            }
                        }

                        // 8 Values (Среднее)
                        $cell = $table_result->addCell($w8, array_merge($cellAllCentered, ['vMerge' => ($i === 0 ? 'restart' : 'continue')]));
                        if ($i === 0) {
                            $textRun = $cell->addTextRun($paragraphStyle);
                            $textRun->addText($valuesText, $FontStyle);
                            if ($additionalTopIndex !== '' && !$noteInSingleCell) {
                                $parts = explode(')', $additionalTopIndex);
                                foreach ($parts as $partIndex => $part) {
                                    if ($part !== '') {
                                        $textRun->addText($part, array_merge($FontStyle, ['superScript' => true]));
                                    }
                                    if ($partIndex < count($parts) - 1) {
                                        $textRun->addText(')', array_merge($FontStyle, ['superScript' => true]));
                                    }
                                }
                            }
                        }

                        // 9 Result
                        if ($results['no_compliance'] == 0) {
                            $cell = $table_result->addCell($w9, array_merge($cellAllCentered, ['vMerge' => ($i === 0 ? 'restart' : 'continue')]));
                            if ($i === 0) $cell->addText($resultText, $FontStyle, $paragraphStyle);
                        }
                    }
                }

                /**
                 * -------------------- FOOTNOTES --------------------
                 */
                $indexesString = "";
                foreach ($ugtp_desc_array as $key => $value) {
                    if (!$value) continue;
                    $indexesString .= "\n<w:br/>$key. $value";
                }

                if (!empty($protocolInformation['dopInfo1'])) {
                    if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                        $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                    }
                    $table_result->addRow();
                    $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                        ->addText(
                            trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>"], "\n<w:br/>", htmlspecialchars($protocolInformation['dopInfo1']))) . $indexesString,
                            $FontStyle,
                            $paragraphStyleTableInfo
                        );
                } else if ($indexesString) {
                    $table_result->addRow();
                    $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                        ->addText("" . substr($indexesString, 8), $FontStyle, $paragraphStyleTableInfo);
                }
            } else { // Сокращённый протокол без единичных значений

                $section = $phpWord->addSection();
                $table_result = $section->addTable(['borderSize' => 3, 'borderColor' => '000000']);

                /**
                 * -------------------- HEADER (как у вас) --------------------
                 */
                $table_result->addRow(null, ['tblHeader' => true]);

                $table_result->addCell(null, ['vMerge' => 'restart'])
                    ->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);

                $table_result->addCell(null, ['vMerge' => 'restart'])
                    ->addText('Ед. изм.', $FontStyle, $paragraphStyle);

                $table_result->addCell(null, $cellColSpan3)
                    ->addText('Требования нормативных документов', $FontStyle, $paragraphStyle);

                $table_result->addCell(null, ['vMerge' => 'restart'])
                    ->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);

                $table_result->addCell(null, ['vMerge' => 'restart'])
                    ->addText('Фактические значения показателя', $FontStyle, $paragraphStyle);

                if ($results['no_compliance'] == 0) {
                    $table_result->addCell(null, ['vMerge' => 'restart'])
                        ->addText('Соответствие характеристики требованиям нормативной (проектной) документации', $FontStyle, $paragraphStyle);
                }

                $table_result->addRow(null, ['tblHeader' => true]);

                $table_result->addCell(null, $cellRowContinue);
                $table_result->addCell(null, $cellRowContinue);

                $table_result->addCell(null)->addText('нормативная (проектная) документация (раздел, пункт)', $FontStyle, $paragraphStyle);
                $table_result->addCell(null)->addText('наименование показателя', $FontStyle, $paragraphStyle);
                $table_result->addCell(null)->addText('нормативное значение показателя', $FontStyle, $paragraphStyle);

                $table_result->addCell(null, $cellRowContinue);
                $table_result->addCell(null, $cellRowContinue);

                if ($results['no_compliance'] == 0) {
                    $table_result->addCell(null, $cellRowContinue);
                }

                $table_result->addRow(null, ['tblHeader' => true]);
                $table_result->addCell(null)->addText(1, $FontStyle, $paragraphStyle);
                $table_result->addCell(null)->addText(2, $FontStyle, $paragraphStyle);
                $table_result->addCell(null)->addText(3, $FontStyle, $paragraphStyle);
                $table_result->addCell(null)->addText(4, $FontStyle, $paragraphStyle);
                $table_result->addCell(null)->addText(5, $FontStyle, $paragraphStyle);
                $table_result->addCell(null)->addText(6, $FontStyle, $paragraphStyle);
                $table_result->addCell(null)->addText(7, $FontStyle, $paragraphStyle);
                if ($results['no_compliance'] == 0) {
                    $table_result->addCell(null)->addText(8, $FontStyle, $paragraphStyle);
                }

                /**
                 * -------------------- BODY (переделано: "ячейки делились") --------------------
                 * Теперь если Normdoc/Normval (и при желании Normdocmet) массивы => делаем несколько строк.
                 * При этом колонки 1,2,4,6,7,8 объединяем вертикально (vMerge) внутри этих строк.
                 */

                $ugtp_desc_array = [];
                $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
                $topIndexNumber = 0;

                $toArr = static function ($v): array {
                    if (is_array($v)) return $v;
                    if ($v === null || $v === '') return ['-'];
                    return [$v];
                };

                $padTo = static function (array $arr, int $n, $pad = '-'): array {
                    $arr = array_values($arr);
                    while (count($arr) < $n) $arr[] = $pad;
                    return $arr;
                };

// prevCol оставляем для "сквозной" группировки по Specification / Ed / Normdocmet
                $prevCol = [
                    'Specification' => null,
                    'Ed'            => null,
                    'Normdocmet'    => null,
                ];

                $hasPrevRow = false; // <-- чтобы первая строка ВСЕГДА была restart

                foreach ($results as $key => $tableRes) {
                    if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                        continue;
                    }

                    // --- ugtp_desc (примечание) ---
                    $additionalTopIndex = "";
                    $ugtpDesc = $tableRes['ugtp_desc'] ?? '';

                    // ugtp_desc может быть массивом/строкой
                    if (is_array($ugtpDesc)) {
                        $ugtpDesc = implode("\n", array_filter(array_map('strval', $ugtpDesc)));
                    } else {
                        $ugtpDesc = (string)$ugtpDesc;
                    }

                    if (trim($ugtpDesc) !== '') {
                        $topIndexNumber++;
                        $keyString = mb_str_split((string)$topIndexNumber);
                        foreach ($keyString as $keyStringValue) {
                            $additionalTopIndex .= $topIndexesArray[(int)$keyStringValue];
                        }
                        $additionalTopIndex .= ')';
                        $ugtp_desc_array[$topIndexNumber] = $ugtpDesc;
                    }

                    // --- массивы для "деления" строк ---
                    $normdocArr    = $toArr($tableRes['Normdoc'] ?? '-');
                    $normvalArr    = $toArr($tableRes['Normval'] ?? '-');
                    $normdocmetArr = $toArr($tableRes['Normdocmet'] ?? '-');

                    // если вы НЕ хотите делить по Normdocmet, а только показывать 1 значение на все строки:
                    // оставьте как есть; ниже оно будет объединено vMerge
                    // (если всё-таки Normdocmet реально разный по строкам — будет показан поэлементно)

                    $specTuArr = $toArr($tableRes['SpecificationTU'] ?? '-'); // на всякий случай тоже поддержим массив

                    $n = max(count($normdocArr), count($normvalArr), count($normdocmetArr), count($specTuArr));
                    $normdocArr    = $padTo($normdocArr, $n, '-');
                    $normvalArr    = $padTo($normvalArr, $n, '-');
                    $normdocmetArr = $padTo($normdocmetArr, $n, '-');
                    $specTuArr     = $padTo($specTuArr, $n, '-');

                    // определяем: можно ли объединять метод (6 колонка) вертикально
                    $uniqueMethods = array_values(array_unique(array_map('strval', $normdocmetArr)));
                    $mergeMethodVert = (count($uniqueMethods) === 1); // если разные — не объединяем, печатаем построчно

                    // наименования ТУ: если по условиям они разные — печатаем построчно, если одинаковые — объединяем
                    $uniqueSpecTu = array_values(array_unique(array_map('strval', $specTuArr)));
                    $mergeSpecTuVert = (count($uniqueSpecTu) === 1);

                    for ($i = 0; $i < $n; $i++) {
                        $isFirst = ($i === 0);

                        $table_result->addRow();

                        // 1) Specification — как раньше: сквозная группировка + внутри блока тоже будет continue
                        $sameSpec = ($tableRes['Specification'] === $prevCol['Specification']);
                        $styleSpec = array_merge($cellAllCentered, ['vMerge' => $sameSpec ? 'continue' : 'restart']);

                        $cell = $table_result->addCell(null, $styleSpec);
                        if (!$sameSpec) {
                            $this->addTextWithUnicodeIndices($cell, $tableRes['Specification'], $FontStyle, $paragraphStyle);
                        }

                        // 2) Ed — как раньше: сквозная группировка
                        $sameEd = ($tableRes['Ed'] === $prevCol['Ed']);
                        $styleEd = array_merge($cellAllCentered, ['vMerge' => $sameEd ? 'continue' : 'restart']);

                        $cell = $table_result->addCell(null, $styleEd);
                        if (!$sameEd) {
                            $cell->addText($tableRes['Ed'], $FontStyle, $paragraphStyle);
                        }

                        // 3) Normdoc — ДЕЛИМ (без vMerge): каждая строка своё значение
                        $table_result->addCell(null, $cellAllCentered)
                            ->addText((string)$normdocArr[$i], $FontStyle, $paragraphStyle);

                        // 4) SpecificationTU — обычно одно и то же, поэтому объединяем ТОЛЬКО внутри блока (не сквозняком)
                        if ($mergeSpecTuVert) {
                            $styleSpecTU = array_merge($cellAllCentered, ['vMerge' => $isFirst ? 'restart' : 'continue']);
                            $cell = $table_result->addCell(null, $styleSpecTU);
                            if ($isFirst) {
                                $this->addTextWithUnicodeIndices($cell, (string)$specTuArr[$i], $FontStyle, $paragraphStyle);
                            }
                        } else {
                            // разные наименования по ТУ — каждое в своей строке
                            $cell = $table_result->addCell(null, $cellAllCentered);
                            $this->addTextWithUnicodeIndices($cell, (string)$specTuArr[$i], $FontStyle, $paragraphStyle);
                        }

                        // 5) Normval — ДЕЛИМ (без vMerge)
// 5) Normval — ДЕЛИМ (без vMerge)
                        $normValText = (string)$normvalArr[$i];

                        if (strpos($normValText, 'мелкозернистого') !== false) {
                            $normValText = str_replace('мелкозернистого', "мелкозернис-\n<w:br/>того", $normValText);
                        }

                        $cell = $table_result->addCell(null, $cellAllCentered);
                        $this->addTextWithUnicodeIndices(
                            $cell,
                            $normValText,
                            $FontStyle,
                            $paragraphStyle
                        );

                        // 6) Normdocmet — обычно одно значение, поэтому объединяем (и сквозняком как раньше)
                        if ($mergeMethodVert) {
                            $methodText = (string)$uniqueMethods[0];
                            $sameMethod = ($methodText === $prevCol['Normdocmet']);
                            $styleMethod = array_merge($cellAllCentered, ['vMerge' => $sameMethod ? 'continue' : 'restart']);

                            $cell = $table_result->addCell(null, $styleMethod);
                            if (!$sameMethod) {
                                $cell->addText($methodText, $FontStyle, $paragraphStyle);
                            }
                        } else {
                            // методы разные — просто печатаем построчно (без vMerge)
                            $table_result->addCell(null, $cellAllCentered)
                                ->addText((string)$normdocmetArr[$i], $FontStyle, $paragraphStyle);
                        }

                        // 7) Values — объединяем ТОЛЬКО внутри блока
                        $styleValues = array_merge($cellAllCentered, ['vMerge' => $isFirst ? 'restart' : 'continue']);
                        $cell = $table_result->addCell(null, $styleValues);

                        if ($isFirst) {
                            $tableRes['Values'] = str_replace('&plusmn;', '±', $tableRes['Values']);

                            $textRun = $cell->addTextRun($paragraphStyle);
                            $textRun->addText($tableRes['Values'] ?? '-', $FontStyle);

                            if ($additionalTopIndex !== '') {
                                $parts = explode(')', $additionalTopIndex);

                                foreach ($parts as $partIndex => $part) {
                                    if ($part !== '') {
                                        $textRun->addText($part, array_merge($FontStyle, ['superScript' => true]));
                                    }

                                    if ($partIndex < count($parts) - 1) {
                                        $textRun->addText(')', array_merge($FontStyle, ['superScript' => true]));
                                    }
                                }
                            }
                        }

                        // 8) Result — объединяем ТОЛЬКО внутри блока
                        if ($results['no_compliance'] == 0) {
                            $styleResult = array_merge($cellAllCentered, ['vMerge' => $isFirst ? 'restart' : 'continue']);
                            $cell = $table_result->addCell(null, $styleResult);
                            if ($isFirst) {
                                $cell->addText($tableRes['Result'] ?? '-', $FontStyle, $paragraphStyle);
                            }
                        }

                        // обновляем prevCol (после каждой фактической строки таблицы)
                        $prevCol['Specification'] = $tableRes['Specification'];
                        $prevCol['Ed']            = $tableRes['Ed'];
                        if ($mergeMethodVert) {
                            $prevCol['Normdocmet'] = (string)$uniqueMethods[0];
                        } else {
                            // если методы разные, сквозную группировку не используем
                            $prevCol['Normdocmet'] = null;
                        }
                    }
                }

                /**
                 * -------------------- FOOTNOTES (как у вас) --------------------
                 */
                $indexesString = "";
                foreach ($ugtp_desc_array as $k2 => $value) {
                    if (!$value) continue;
                    $indexesString .= "\n<w:br/>$k2. $value";
                }

                if (!empty($protocolInformation['dopInfo1'])) {
                    if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                        $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                    }

                    $table_result->addRow();
                    $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                        ->addText(
                            trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>"], "\n<w:br/>", htmlspecialchars($protocolInformation['dopInfo1']))) . $indexesString,
                            $FontStyle,
                            $paragraphStyleTableInfo
                        );
                } elseif ($indexesString) {
                    $table_result->addRow();
                    $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                        ->addText(substr($indexesString, 8), $FontStyle, $paragraphStyleTableInfo);
                }
                //			}
            }
        } elseif ($protocolInformation['protocol_type'] == 43) { // форма заказчика
            $gosts = [];
            foreach ($results as $key => $tableRes) {
                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $tmp['Specification'] = $tableRes['Specification'];
                $tmp['Normdocmet'] = $tableRes['Normdocmet'];
                $tmp['Ed'] = $tableRes['Ed'];
                $gosts[$tableRes['method_id']] = $tmp;
            }

            $probeValues = [];
            foreach ($results as $key => $tableRes) {
                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $probeValues[$tableRes['id']][$tableRes['method_id']] = $tableRes['Values'];
            }

            $probes = [];
            foreach ($results as $key => $tableRes) {
                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $probes[$tableRes['id']]['cipher'] = $tableRes['cipher'];
                $probes[$tableRes['id']]['custom_cipher'] = $tableRes['custom_cipher'];
            }

            $countMethods = count($gosts);

            $section = $phpWord->addSection();
            $table_result = $section->addTable($styleTable);
            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowSpan)->addText('Шифр проб/образцов в ИЦ', array('size' => 10), $cellAllCentered);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowSpan)->addText('№ пробы Заказчика*', array('size' => 10), $cellAllCentered);
            $table_result->addCell(self::WIDTH_DOC_ALBUM_TWIP - self::centimeterSizeToTwips(4), array('gridSpan' => $countMethods, 'valign' => 'center'))->addText('Результаты исследований (испытаний) и измерений: определяемая характеристика (показатель), ед. изм., документ, устанавливающий правила и методы исследований (испытаний) и измерений (раздел, пункт)', array('size' => 10), $cellAllCentered);

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowContinue);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowContinue);
            foreach ($gosts as $key => $tableRes) {
                $textCell = $table_result->addCell((self::WIDTH_DOC_ALBUM_TWIP - self::centimeterSizeToTwips(4)) / $countMethods, $cellRowSpan);
                $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'] . ', ' . $tableRes['Ed'], array('size' => 10), $cellAllCentered);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowContinue);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowContinue);
            foreach ($gosts as $key => $tableRes) {
                $table_result->addCell((self::WIDTH_DOC_ALBUM_TWIP - self::centimeterSizeToTwips(4)) / $countMethods, $cellRowSpan)->addText((is_array($tableRes['Normdocmet']) ? ($tableRes['Normdocmet'][0] ?? '-') : $tableRes['Normdocmet']), array('size' => 10), $cellAllCentered);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            for ($i = 1; $i <= $countMethods + 2; $i++) {
                $table_result->addCell(null, $cellRowSpan)->addText($i, array('size' => 10), $cellAllCentered);
            }

            foreach ($probes as $id => $tableRes) {
                $table_result->addRow();

                $table_result->addCell(null, $cellRowSpan)->addText($tableRes['cipher'], array('size' => 10), $cellAllCentered);
                $table_result->addCell(null, $cellRowSpan)->addText($tableRes['custom_cipher'], array('size' => 10), $cellAllCentered);

                foreach ($gosts as $methodId => $gost) {
                    $table_result->addCell(null, $cellRowSpan)->addText($probeValues[$id][$methodId], array('size' => 10), $cellAllCentered);
                }
            }
            if (!empty($protocolInformation['dopInfo1'])) {
                if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                    $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                }
                $table_result->addRow();
                $gridSpan = $results['no_compliance'] != 1 ? $countMethods + 2 : $countMethods + 2;
                $table_result->addCell(null, array('gridSpan' => $gridSpan))
                    ->addText('' . trim(str_replace(["\r\n", "\n", "\r", "\n<w:br/><w:br/>"], '<w:br/>', htmlspecialchars($protocolInformation['dopInfo1']))), $FontStyle);
            }
        } elseif ($protocolInformation['protocol_type'] == 44) { // форма заказчика
            $methodMeta  = [];  // methodId => meta
            $methodOrder = [];  // порядок появления методов
            $probeValues = [];  // [probeId][methodId][] = value
            $probes      = [];  // [probeId] => ['cipher'=>..., 'custom_cipher'=>...]

            foreach ($results as $key => $r) {
                if (!is_array($r)) continue;
                if (in_array($key, ['count', 'name_table', 'no_compliance'], true)) continue;

                $probeId  = $r['id'];
                $methodId = $r['method_id'];

                // метаданные метода (для заголовков) — фиксируем при первом появлении
                if (!isset($methodMeta[$methodId])) {
                    $methodMeta[$methodId] = [
                        'Specification' => $r['Specification'] ?? '-',
                        'Ed'            => $r['Ed'] ?? '-',
                        'Normdocmet'    => $r['Normdocmet'] ?? '-',
                    ];
                    $methodOrder[] = $methodId;
                }

                // данные пробы
                $probes[$probeId]['cipher']        = $r['cipher'] ?? '-';
                $probes[$probeId]['custom_cipher'] = $r['custom_cipher'] ?? '-';

                // значения НЕ перетираем — накапливаем
                $probeValues[$probeId][$methodId][] = $r['Values'] ?? '-';
            }

// максимальное число повторов по каждому методу (сколько колонок нужно)
            $methodMax = array_fill_keys($methodOrder, 0);
            foreach ($probeValues as $probeId => $methods) {
                foreach ($methods as $methodId => $vals) {
                    $methodMax[$methodId] = max($methodMax[$methodId] ?? 0, count($vals));
                }
            }

// плоский список колонок: method_id + индекс повтора
            $columns = [];
            foreach ($methodOrder as $methodId) {
                $n = $methodMax[$methodId] ?: 1;
                for ($i = 0; $i < $n; $i++) {
                    $columns[] = [
                            'method_id' => $methodId,
                            'idx'       => $i, // 0-based
                        ] + $methodMeta[$methodId];
                }
            }

            $countMethods = count($columns);
            if ($countMethods === 0) {
                // чтобы не делить на 0, если вдруг нет данных
                $columns[] = [
                    'method_id' => 0,
                    'idx' => 0,
                    'Specification' => '-',
                    'Ed' => '-',
                    'Normdocmet' => '-',
                ];
                $countMethods = 1;
            }

            $section = $phpWord->addSection();
            $table_result = $section->addTable($styleTable);

// ---------- header row 1 ----------
            $table_result->addRow(null, ['tblHeader' => true]);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowSpan)
                ->addText('Шифр проб/образцов в ИЦ', ['size' => 10], $cellAllCentered);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowSpan)
                ->addText('№ пробы Заказчика*', ['size' => 10], $cellAllCentered);

            $table_result->addCell(
                self::WIDTH_DOC_ALBUM_TWIP - self::centimeterSizeToTwips(4),
                ['gridSpan' => $countMethods, 'valign' => 'center']
            )->addText(
                'Результаты исследований (испытаний) и измерений: определяемая характеристика (показатель), ед. изм., документ, устанавливающий правила и методы исследований (испытаний) и измерений (раздел, пункт)',
                ['size' => 10],
                $cellAllCentered
            );

// ---------- header row 2 (Specification + Ed) ----------
            $table_result->addRow(null, ['tblHeader' => true]);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowContinue);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowContinue);

            $width = (self::WIDTH_DOC_ALBUM_TWIP - self::centimeterSizeToTwips(4)) / $countMethods;

            foreach ($columns as $col) {
                // как на вашем примере — без (1)/(2): заголовок просто повторится
                $textCell = $table_result->addCell($width, $cellRowSpan);
                $this->addTextWithUnicodeIndices($textCell, ($col['Specification'] ?? '-') . ', ' . ($col['Ed'] ?? '-'), ['size' => 10], $cellAllCentered);
            }

// ---------- header row 3 (Normdocmet) ----------
            $table_result->addRow(null, ['tblHeader' => true]);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowContinue);
            $table_result->addCell(self::centimeterSizeToTwips(2), $cellRowContinue);

            foreach ($columns as $col) {
                $normdocmet = $col['Normdocmet'] ?? '-';

                if (is_array($normdocmet)) {
                    $normdocmet = array_values(array_filter(array_map('strval', $normdocmet)));
                    $normdocmet = $normdocmet ? implode("\n", array_unique($normdocmet)) : '-';
                } else {
                    $normdocmet = ($normdocmet === null || $normdocmet === '') ? '-' : (string)$normdocmet;
                }

                $table_result->addCell($width, $cellRowSpan)
                    ->addText($normdocmet, ['size' => 10], $cellAllCentered);
            }

// ---------- header row 4 (column numbers) ----------
            $table_result->addRow(null, ['tblHeader' => true]);
            for ($i = 1; $i <= $countMethods + 2; $i++) {
                $table_result->addCell(null, $cellRowSpan)->addText((string)$i, ['size' => 10], $cellAllCentered);
            }

// ---------- data rows ----------
            foreach ($probes as $probeId => $p) {
                $table_result->addRow();

                $table_result->addCell(null, $cellRowSpan)
                    ->addText($p['cipher'] ?? '-', ['size' => 10], $cellAllCentered);
                $table_result->addCell(null, $cellRowSpan)
                    ->addText($p['custom_cipher'] ?? '-', ['size' => 10], $cellAllCentered);

                foreach ($columns as $col) {
                    $methodId = $col['method_id'];
                    $idx      = $col['idx'];

                    $val = $probeValues[$probeId][$methodId][$idx] ?? '-';
                    $table_result->addCell(null, $cellRowSpan)->addText((string)$val, ['size' => 10], $cellAllCentered);
                }
            }
            if (!empty($protocolInformation['dopInfo1'])) {
                if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                    $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                }
                $table_result->addRow();
                $gridSpan = $results['no_compliance'] != 1 ? $countMethods + 2 : $countMethods + 2;
                $table_result->addCell(null, array('gridSpan' => $gridSpan))
                    ->addText('' . trim(str_replace(["\r\n", "\n", "\r", "\n<w:br/><w:br/>"], '<w:br/>', htmlspecialchars($protocolInformation['dopInfo1']))), $FontStyle);
            }
        } elseif ($protocolInformation['protocol_type'] == 55 || $protocolInformation['protocol_type'] == 57) { // форма заказчика
            $section = $phpWord->addSection();
            $table_result = $section->addTable($styleTable);
            $table_result->addRow(null, array('tblHeader' => true));
            //				if ($results['no_compliance'] == 1) {
            //					$table_result->addCell(3050, ['vMerge' => 'restart'])->addText('Объект испытаний (шифр проб/образцов в ИЦ)', $FontStyle, $paragraphStyle);
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 3050, ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
            $table_result->addCell(800, ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);
            //				if ($results['no_compliance'] == 0) {
            $table_result->addCell('auto', $cellColSpan3)->addText('Требования нормативных документов', $FontStyle, $paragraphStyle);
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 2100, ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);
            $table_result->addCell(1400, ['vMerge' => 'restart'])->addText('Фактические значения показателя', $FontStyle, $paragraphStyle);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(1400, ['vMerge' => 'restart'])->addText('Соответствие характеристики требованиям нормативной (проектной) документации', $FontStyle, $paragraphStyle);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 2100, $cellRowContinue);
            $table_result->addCell(800, $cellRowContinue);
            //				if ($results['no_compliance'] == 0) {
            $table_result->addCell(1400)->addText('нормативная (проектная) документация (раздел, пункт)', $FontStyle, $paragraphStyle);
            $table_result->addCell(1400)->addText('наименование показателя', $FontStyle, $paragraphStyle);
            $table_result->addCell(1200)->addText('нормативное значение показателя', $FontStyle, $paragraphStyle);
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 2100, $cellRowContinue);
            $table_result->addCell(1400, $cellRowContinue);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(1400, $cellRowContinue);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 2100)->addText(1, $FontStyle, $paragraphStyle);
            $table_result->addCell(800)->addText(2, $FontStyle, $paragraphStyle);
            $table_result->addCell(1400)->addText(3, $FontStyle, $paragraphStyle);
            $table_result->addCell(1400)->addText(4, $FontStyle, $paragraphStyle);
            $table_result->addCell(1200)->addText(5, $FontStyle, $paragraphStyle);
            //				if ($results['no_compliance'] == 0) {
            $table_result->addCell(2100)->addText(6, $FontStyle, $paragraphStyle);
            $table_result->addCell(1400)->addText(7, $FontStyle, $paragraphStyle);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(1400)->addText(8, $FontStyle, $paragraphStyle);
            }

            $curSpec = '';
            $curMeas = '';
            $curNorm = '';
            $curNormDoc = '';

            $ugtp_desc_array = [];

            $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

            $topIndexNumber = 0;

            foreach ($results as $key => $tableRes) {
                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $curId = 0;

                $additionalTopIndex = "";

                if ($tableRes['ugtp_desc']) {
                    $topIndexNumber++;

                    $keyString = mb_str_split(strval($topIndexNumber));

                    foreach ($keyString as $keyStringValue) {
                        $additionalTopIndex .= $topIndexesArray[intval($keyStringValue)];
                    }

                    $additionalTopIndex .= ')';

                    $ugtp_desc_array[$topIndexNumber] = $tableRes['ugtp_desc'];
                }

                $table_result->addRow();

                $textCell = $table_result->addCell(null, $cellAllCentered);
                $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'], $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Ed'], $FontStyle, $paragraphStyle);
                //					if ($results['no_compliance'] == 0) {
                $table_result->addCell(null, $cellAllCentered)->addText('ГОСТ 7473-2010 п.5 табл.2', $FontStyle, $paragraphStyle);
                if ($protocolInformation['protocol_type'] == 55) {
                    $textCell = $table_result->addCell(null, $cellAllCentered);
                    $this->addTextWithUnicodeIndices($textCell, $this->normDocToText($tableRes['SpecificationTU']) . "\n<w:br/>" . 'П4' . "\n<w:br/>" . 'П3', $FontStyle, $paragraphStyle);
                    $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Normval'] . "\n<w:br/>" . '(16-20) ±2' . "\n<w:br/>" . '(10-15) ±2', $FontStyle, $paragraphStyle);
                    //					}
                } else {
                    $table_result->addCell(null, $cellAllCentered)->addText($protocolInformation['osk_1_name'], $FontStyle, $paragraphStyle);
                    $table_result->addCell(null, $cellAllCentered)->addText($protocolInformation['osk_1_norm'], $FontStyle, $paragraphStyle);
                }
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Normdocmet'], $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Values'], $FontStyle, $paragraphStyle);
                if ($results['no_compliance'] == 0) {
                    $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Result'], $FontStyle, $paragraphStyle);
                }
            }
            $indexesString = "";

            foreach ($ugtp_desc_array as $key => $value) {
                if (!$value) continue;

                $indexesString .= "\n<w:br/>$key. $value";
            }

            if (!empty($protocolInformation['dopInfo1'])) {
                if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                    $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                }
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" .
                        trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>"], "\n<w:br/>", htmlspecialchars($protocolInformation['dopInfo1']))) . $indexesString, $FontStyle, $paragraphStyleTableInfo);
            } else if ($indexesString) {
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" . substr($indexesString, 8), $FontStyle, $paragraphStyleTableInfo);
            }
        } elseif ($protocolInformation['protocol_type'] == 56 || $protocolInformation['protocol_type'] == 58) { // форма заказчика
            $section = $phpWord->addSection();
            $table_result = $section->addTable($styleTable);
            $table_result->addRow(null, array('tblHeader' => true));
            //				if ($results['no_compliance'] == 1) {
            //					$table_result->addCell(3050, ['vMerge' => 'restart'])->addText('Объект испытаний (шифр проб/образцов в ИЦ)', $FontStyle, $paragraphStyle);
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 3050, ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
            $table_result->addCell(800, ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);
            //				if ($results['no_compliance'] == 0) {
            $table_result->addCell('auto', $cellColSpan3)->addText('Требования нормативных документов', $FontStyle, $paragraphStyle);
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 2100, ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);
            $table_result->addCell(1400, ['vMerge' => 'restart'])->addText('Фактические значения показателя', $FontStyle, $paragraphStyle);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(1400, ['vMerge' => 'restart'])->addText('Соответствие характеристики требованиям нормативной (проектной) документации', $FontStyle, $paragraphStyle);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 2100, $cellRowContinue);
            $table_result->addCell(800, $cellRowContinue);
            //				if ($results['no_compliance'] == 0) {
            $table_result->addCell(1400)->addText('нормативная (проектная) документация (раздел, пункт)', $FontStyle, $paragraphStyle);
            $table_result->addCell(1400)->addText('наименование показателя', $FontStyle, $paragraphStyle);
            $table_result->addCell(1200)->addText('нормативное значение показателя', $FontStyle, $paragraphStyle);
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 2100, $cellRowContinue);
            $table_result->addCell(1400, $cellRowContinue);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(1400, $cellRowContinue);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell($results['no_compliance'] == 0 ? 1400 : 2100)->addText(1, $FontStyle, $paragraphStyle);
            $table_result->addCell(800)->addText(2, $FontStyle, $paragraphStyle);
            $table_result->addCell(1400)->addText(3, $FontStyle, $paragraphStyle);
            $table_result->addCell(1400)->addText(4, $FontStyle, $paragraphStyle);
            $table_result->addCell(1200)->addText(5, $FontStyle, $paragraphStyle);
            //				if ($results['no_compliance'] == 0) {
            $table_result->addCell(2100)->addText(6, $FontStyle, $paragraphStyle);
            $table_result->addCell(1400)->addText(7, $FontStyle, $paragraphStyle);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(1400)->addText(8, $FontStyle, $paragraphStyle);
            }

            $curSpec = '';
            $curMeas = '';
            $curNorm = '';
            $curNormDoc = '';

            $ugtp_desc_array = [];

            $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

            $topIndexNumber = 0;

            foreach ($results as $key => $tableRes) {
                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $curId = 0;

                $additionalTopIndex = "";

                if ($tableRes['ugtp_desc']) {
                    $topIndexNumber++;

                    $keyString = mb_str_split(strval($topIndexNumber));

                    foreach ($keyString as $keyStringValue) {
                        $additionalTopIndex .= $topIndexesArray[intval($keyStringValue)];
                    }

                    $additionalTopIndex .= ')';

                    $ugtp_desc_array[$topIndexNumber] = $tableRes['ugtp_desc'];
                }

                $table_result->addRow();

                $oskSecondProcent = round(((float)$protocolInformation['osk_2_fact'] / (float)$protocolInformation['osk_2_norm']) * 100, 1);
                if (is_infinite($oskSecondProcent)) {
                    $oskSecondProcent = '...';
                }
                $textCell = $table_result->addCell(null, $cellAllCentered);
                $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'], $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Ed'], $FontStyle, $paragraphStyle);
                //					if ($results['no_compliance'] == 0) {
                $table_result->addCell(null, $cellAllCentered)->addText('Документ о качестве', $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText('Требуемая прочность на сжатие', $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText(str_replace(".", ",", $protocolInformation['osk_2_norm']) ?? "...", $FontStyle, $paragraphStyle);
                //					}
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Normdocmet'], $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Values'] ?? "...", $FontStyle, $paragraphStyle);
                if ($results['no_compliance'] == 0) {
                    $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Result'], $FontStyle, $paragraphStyle);
                }
            }

            $indexesString = "";

            foreach ($ugtp_desc_array as $key => $value) {
                if (!$value) continue;

                $indexesString .= "\n<w:br/>$key. $value";
            }

            if (!empty($protocolInformation['dopInfo1'])) {
                if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                    $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                }
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" .
                        trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>"], "\n<w:br/>", htmlspecialchars($protocolInformation['dopInfo1']))) . $indexesString, $FontStyle, $paragraphStyleTableInfo);
            } else if ($indexesString) {
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" . substr($indexesString, 8), $FontStyle, $paragraphStyleTableInfo);
            }
        } elseif ($protocolInformation['protocol_type'] == 70) { // форма заказчика
            $section = $phpWord->addSection();
            $table_result = $section->addTable($styleTable);
            $table_result->addRow(null, array('tblHeader' => true));
            //				if ($results['no_compliance'] == 1) {
            //					$table_result->addCell(3050, ['vMerge' => 'restart'])->addText('Объект испытаний (шифр проб/образцов в ИЦ)', $FontStyle, $paragraphStyle);
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22.5) : self::percentToTwips(27.5), ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27), ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);
            //				if ($results['no_compliance'] == 0) {
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27), ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27), ['vMerge' => 'restart'])->addText('Фактические значения показателя', $FontStyle, $paragraphStyle);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(self::percentToTwips(20), ['vMerge' => 'restart'])->addText('Соответствие характеристики требованиям нормативной (проектной) документации', $FontStyle, $paragraphStyle);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22.5) : self::percentToTwips(27.5), $cellRowContinue);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27), $cellRowContinue);
            //				if ($results['no_compliance'] == 0) {
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27), $cellRowContinue);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27), $cellRowContinue);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(self::percentToTwips(20), $cellRowContinue);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22.5) : self::percentToTwips(27.5))->addText(1, $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27))->addText(2, $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27))->addText(3, $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(22) : self::percentToTwips(27))->addText(4, $FontStyle, $paragraphStyle);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(self::percentToTwips(20))->addText(5, $FontStyle, $paragraphStyle);
            }

            $curSpec = '';
            $curMeas = '';
            $curNorm = '';
            $curNormDoc = '';

            $ugtp_desc_array = [];

            $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

            $topIndexNumber = 0;

            foreach ($results as $key => $tableRes) {
                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $curId = 0;

                $additionalTopIndex = "";

                if ($tableRes['ugtp_desc']) {
                    $topIndexNumber++;

                    $keyString = mb_str_split(strval($topIndexNumber));

                    foreach ($keyString as $keyStringValue) {
                        $additionalTopIndex .= $topIndexesArray[intval($keyStringValue)];
                    }

                    $additionalTopIndex .= ')';

                    $ugtp_desc_array[$topIndexNumber] = $tableRes['ugtp_desc'];
                }

                $table_result->addRow();

                $oskSecondProcent = round(((float)$protocolInformation['osk_2_fact'] / (float)$protocolInformation['osk_2_norm']) * 100, 1);
                if (is_infinite($oskSecondProcent)) {
                    $oskSecondProcent = '...';
                }
                $textCell = $table_result->addCell(null, $cellAllCentered);
                $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'], $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Ed'], $FontStyle, $paragraphStyle);
                //					if ($results['no_compliance'] == 0) {
                //					}
                $table_result->addCell(null, $cellAllCentered)->addText($protocolInformation['osk_3_norm'], $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Values'] ?? "...", $FontStyle, $paragraphStyle);
                if ($results['no_compliance'] == 0) {
                    $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Result'], $FontStyle, $paragraphStyle);
                }
            }

            $indexesString = "";

            foreach ($ugtp_desc_array as $key => $value) {
                if (!$value) continue;

                $indexesString .= "\n<w:br/>$key. $value";
            }

            if (!empty($protocolInformation['dopInfo1'])) {
                if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                    $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                }
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" .
                        trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>"], "\n<w:br/>", htmlspecialchars($protocolInformation['dopInfo1']))) . $indexesString, $FontStyle, $paragraphStyleTableInfo);
            } else if ($indexesString) {
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" . substr($indexesString, 8), $FontStyle, $paragraphStyleTableInfo);
            }
        } elseif ($protocolInformation['protocol_type'] == 71 || $protocolInformation['protocol_type'] == 73) { // форма заказчика
            $section = $phpWord->addSection();
            $table_result = $section->addTable($styleTable);
            $table_result->addRow(null, array('tblHeader' => true));
            //				if ($results['no_compliance'] == 1) {
            //					$table_result->addCell(3050, ['vMerge' => 'restart'])->addText('Объект испытаний (шифр проб/образцов в ИЦ)', $FontStyle, $paragraphStyle);
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15.5) : self::percentToTwips(18.5), ['vMerge' => 'restart'])->addText('Определяемая характеристика (показатель)', $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18), ['vMerge' => 'restart'])->addText('Ед. изм.', $FontStyle, $paragraphStyle);
            //				if ($results['no_compliance'] == 0) {
            //				}
            $table_result->addCell('auto', $cellColSpan2)->addText('Требования нормативных документов', $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18), ['vMerge' => 'restart'])->addText('Нормативный документ на метод испытания (раздел, пункт)', $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18), ['vMerge' => 'restart'])->addText('Фактические значения показателя', $FontStyle, $paragraphStyle);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(self::percentToTwips(18), ['vMerge' => 'restart'])->addText('Соответствие характеристики требованиям нормативной (проектной) документации', $FontStyle, $paragraphStyle);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15.5) : self::percentToTwips(18.5), $cellRowContinue);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18), $cellRowContinue);
            //				if ($results['no_compliance'] == 0) {
            //				}
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18))->addText('наименование показателя', $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18))->addText('нормативное значение показателя', $FontStyle, $paragraphStyle);

            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18), $cellRowContinue);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18), $cellRowContinue);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(self::percentToTwips(18), $cellRowContinue);
            }

            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15.5) : self::percentToTwips(18.5))->addText(1, $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18))->addText(2, $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18))->addText(3, $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18))->addText(4, $FontStyle, $paragraphStyle);

            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18))->addText(5, $FontStyle, $paragraphStyle);
            $table_result->addCell($results['no_compliance'] == 0 ? self::percentToTwips(15) : self::percentToTwips(18))->addText(6, $FontStyle, $paragraphStyle);
            if ($results['no_compliance'] == 0) {
                $table_result->addCell(self::percentToTwips(18))->addText(7, $FontStyle, $paragraphStyle);
            }

            $curSpec = '';
            $curMeas = '';
            $curNorm = '';
            $curNormDoc = '';

            $ugtp_desc_array = [];

            $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

            $topIndexNumber = 0;

            foreach ($results as $key => $tableRes) {
                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }
                $curId = 0;

                $additionalTopIndex = "";

                if ($tableRes['ugtp_desc']) {
                    $topIndexNumber++;

                    $keyString = mb_str_split(strval($topIndexNumber));

                    foreach ($keyString as $keyStringValue) {
                        $additionalTopIndex .= $topIndexesArray[intval($keyStringValue)];
                    }

                    $additionalTopIndex .= ')';

                    $ugtp_desc_array[$topIndexNumber] = $tableRes['ugtp_desc'];
                }

                $table_result->addRow();

                $osk2Norm = (float)($protocolInformation['osk_2_norm'] ?? 0);
                $osk2Fact = (float)($protocolInformation['osk_2_fact'] ?? 0);

                $oskSecondProcent = $osk2Norm != 0
                    ? round(($osk2Fact / $osk2Norm) * 100, 1)
                    : 0;                if (is_infinite($oskSecondProcent)) {
                    $oskSecondProcent = '...';
                }
                $textCell = $table_result->addCell(null, $cellAllCentered);
                $this->addTextWithUnicodeIndices($textCell, $tableRes['Specification'], $FontStyle, $paragraphStyle);
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Ed'], $FontStyle, $paragraphStyle);
                //					if ($results['no_compliance'] == 0) {
                //					}
                if (isset($protocolInformation['Description']) && $tableRes['Specification'] == 'Прочность на сжатие') {
                    $table_result->addCell(null, $cellAllCentered)->addText('Требуемая прочность на сжатие', $FontStyle, $paragraphStyle);
                }
                if (isset($protocolInformation['Description']) && $tableRes['Specification'] == 'Средняя плотность') {
                    $table_result->addCell(null, $cellAllCentered)->addText('Средняя плотность', $FontStyle, $paragraphStyle);
                }
                if (isset($protocolInformation['Description']) && $tableRes['Specification'] == 'Прочность на сжатие') {
                    if ($protocolInformation['osk_4_norm'] == 0) {
                        $protocolInformation['osk_4_norm'] = '-';
                    } elseif ($protocolInformation['protocol_type'] == 73 && is_numeric($protocolInformation['osk_4_norm'])) {
                        // 7.50 -> 7,5
                        $protocolInformation['osk_4_norm'] = str_replace('.', ',', strpos((string)$protocolInformation['osk_4_norm'], '.') !== false ? rtrim(rtrim((string)$protocolInformation['osk_4_norm'], '0'), '.') : (string)$protocolInformation['osk_4_norm']);
                    }
                    $table_result->addCell(null, $cellAllCentered)->addText($protocolInformation['osk_4_norm'], $FontStyle, $paragraphStyle);
                } elseif (isset($protocolInformation['Description']) && $tableRes['Specification'] == 'Средняя плотность') {
                    $table_result->addCell(null, $cellAllCentered)->addText('-', $FontStyle, $paragraphStyle);
                }
                if (isset($protocolInformation['Description']) && strpos($protocolInformation['Description'], '100 мм') !== false && $tableRes['Specification'] == 'Прочность на сжатие') {
                    $table_result->addCell(null, $cellAllCentered)->addText('ГОСТ 10180-2012 п.7.2', $FontStyle, $paragraphStyle);
                } elseif (isset($protocolInformation['Description']) && $tableRes['Specification'] == 'Прочность на сжатие') {
                    $table_result->addCell(null, $cellAllCentered)->addText('ГОСТ 5802-2024 п. 9', $FontStyle, $paragraphStyle);
                } elseif (isset($protocolInformation['Description']) && $tableRes['Specification'] == 'Средняя плотность') {
                    $table_result->addCell(null, $cellAllCentered)->addText('ГОСТ 12730.1-2020 п.7', $FontStyle, $paragraphStyle);
                }
                $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Values'] ?? "...", $FontStyle, $paragraphStyle);
                if ($results['no_compliance'] == 0) {
                    $table_result->addCell(null, $cellAllCentered)->addText($tableRes['Result'], $FontStyle, $paragraphStyle);
                }
            }

            $indexesString = "";

            foreach ($ugtp_desc_array as $key => $value) {
                if (!$value) continue;

                $indexesString .= "\n<w:br/>$key. $value";
            }

            if (!empty($protocolInformation['dopInfo1'])) {
                if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                    $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                }
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" .
                        trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>"], "\n<w:br/>", htmlspecialchars($protocolInformation['dopInfo1']))) . $indexesString, $FontStyle, $paragraphStyleTableInfo);
            } else if ($indexesString) {
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" . substr($indexesString, 8), $FontStyle, $paragraphStyleTableInfo);
            }
        } elseif (!empty($tableAllZern) && ($protocolInformation['protocol_type'] == 0 || $protocolInformation['protocol_type'] == 1)) { // Не сокращённый и без единичных значений протокол
            $groupedResults = [];
            foreach ($results as $key => $item) {
                if (!is_array($item) || $key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }

                $cipher = $item['cipher'];
                if (!isset($groupedResults[$cipher])) {
                    $groupedResults[$cipher] = [];
                }

                $groupedResults[$cipher][] = $item;
            }
            $cipherOrder = [];
            $toArr = function ($v): array {
                if (is_array($v)) {
                    $v = array_values($v);
                    return count($v) ? $v : ['-'];
                }
                if ($v === null || $v === '') return ['-'];
                return [$v];
            };

            $padTo = function (array $arr, int $n, $pad = '-'): array {
                $arr = array_values($arr);
                while (count($arr) < $n) $arr[] = $pad;
                return $arr;
            };

            $repeatOrPad = function ($v, int $n, $pad = '-') use ($padTo): array {
                if (is_array($v)) {
                    return $padTo($v, $n, $pad);
                }
                $v = ($v === null || $v === '') ? $pad : $v;
                return array_fill(0, $n, $v);
            };
            $hasCompliance = $results['no_compliance'] != 1;

// A4, альбомная ориентация:
// 29,7 см - 2 см слева - 1,42 см справа.
            $contentWidthCm = 26.28;

            $width = static function (float $percent) use ($contentWidthCm): int {
                return self::centimeterSizeToTwips(
                    $contentWidthCm * $percent / 100
                );
            };

// Первая колонка — 10%, остальные вместе — 90%.
            $firstPct = 10.0;
            $remainingPct = 90.0;

// Сумма исходных ширин всех колонок, кроме первой.
            $remainingWidthCm = 20.6;

// Переводим исходную ширину в долю оставшихся 90%.
            $pct = static function (float $cm) use (
                $remainingWidthCm,
                $remainingPct
            ): float {
                return $cm / $remainingWidthCm * $remainingPct;
            };

            $characteristicPct = $pct($hasCompliance ? 3.6 : 6.2);
            $unitPct           = $pct(0.9);
            $requirementPct    = $pct(2.6);
            $methodPct         = $pct(3.0);
            $resultPct         = $pct(2.7);
            $compliancePct     = $pct(2.6);
            foreach ($groupedResults as $cipher => $groupItems) {
                $cipherOrder[] = $cipher;
                $section = $phpWord->addSection();
                $table_result[$cipher] = $section->addTable($styleTable);

                $table_result[$cipher]->addRow(1417, array('tblHeader' => true));
                //$table_result[$cipher]->addCell(self::centimeterSizeToTwips(6.9), $cellRowSpan)->addText("\n<w:br/>Объект исследований и испытаний (шифр проб/образцов в ИЦ)", array('size' => 10), $cellAllCentered);
                $cell = $table_result[$cipher]->addCell(
                    $width($firstPct),
                    ['vMerge' => 'restart', 'valign' => 'center']
                );

                $pCenter = [
                    'align'       => 'center',
                    'alignment'   => 'center',
                    'spaceBefore' => 0,
                    'spaceAfter'  => 0,
                ];

                $cell->addText("\u{200B}", ['size' => 1], $pCenter);
                $cell->addText('Объект исследований', ['size' => 10], $pCenter);
                $cell->addText('и испытаний', ['size' => 10], $pCenter);
                $cell->addText('(шифр проб/образцов в ИЦ)', ['size' => 10], $pCenter);


// Определяемая характеристика
                $table_result[$cipher]
                    ->addCell($width($characteristicPct), $cellRowSpan)
                    ->addText(
                        'Определяемая характеристика (показатель)',
                        ['size' => 10],
                        $cellAllCentered
                    );

// Единица измерения
                $table_result[$cipher]
                    ->addCell($width($unitPct), $cellRowSpan)
                    ->addText('Ед. изм.', ['size' => 10], $cellAllCentered);

// Объединённая ячейка: три колонки требований
                $table_result[$cipher]
                    ->addCell($width($requirementPct * 3), $cellColSpan3)
                    ->addText(
                        'Требования нормативных документов',
                        ['size' => 10],
                        $cellAllCentered
                    );

// Документ, устанавливающий методы исследований
                $table_result[$cipher]
                    ->addCell($width($methodPct), $cellRowSpan)
                    ->addText(
                        'Документ, устанавливающий правила и методы исследований (испытаний) и измерений (раздел, пункт)',
                        ['size' => 10],
                        $cellAllCentered
                    );

// Результаты исследований
                $table_result[$cipher]
                    ->addCell($width($resultPct), $cellRowSpan)
                    ->addText(
                        'Результаты исследований (испытаний) и измерений',
                        ['size' => 10],
                        $cellAllCentered
                    );

// Соответствие требованиям
                if ($hasCompliance) {
                    $table_result[$cipher]
                        ->addCell($width($compliancePct), $cellRowSpan)
                        ->addText(
                            'Соответствие характеристики (показателя) требованиям нормативной (проектной) документации',
                            ['size' => 10],
                            $cellAllCentered
                        );
                }


// Вторая строка заголовка
                $table_result[$cipher]->addRow(null, ['tblHeader' => true]);

// Продолжение первой колонки
                $table_result[$cipher]->addCell(
                    $width($firstPct),
                    $cellRowContinue
                );

// Продолжение колонки характеристики
                $table_result[$cipher]->addCell(
                    $width($characteristicPct),
                    $cellRowContinue
                );

// Продолжение колонки единиц измерения
                $table_result[$cipher]->addCell(
                    $width($unitPct),
                    $cellRowContinue
                );

// Первая подколонка требований
                $table_result[$cipher]
                    ->addCell($width($requirementPct))
                    ->addText(
                        'нормативная (проектная) документация (раздел, пункт)',
                        ['size' => 10],
                        $cellAllCentered
                    );

// Вторая подколонка требований
                $table_result[$cipher]
                    ->addCell($width($requirementPct))
                    ->addText(
                        'наименование характеристики (показателя)',
                        ['size' => 10],
                        $cellAllCentered
                    );

// Третья подколонка требований
                $table_result[$cipher]
                    ->addCell($width($requirementPct))
                    ->addText(
                        'нормативное значение характеристики (показателя)',
                        ['size' => 10],
                        $cellAllCentered
                    );

// Продолжение колонки методов исследований
                $table_result[$cipher]->addCell(
                    $width($methodPct),
                    $cellRowContinue
                );

// Продолжение колонки результатов
                $table_result[$cipher]->addCell(
                    $width($resultPct),
                    $cellRowContinue
                );

// Продолжение колонки соответствия
                if ($hasCompliance) {
                    $table_result[$cipher]->addCell(
                        $width($compliancePct),
                        $cellRowContinue
                    );
                }

                $table_result[$cipher]->addRow(null, array('tblHeader' => true));
                $table_result[$cipher]->addCell()->addText(1, array('size' => 10), $cellAllCentered);
                $table_result[$cipher]->addCell()->addText(2, array('size' => 10), $cellAllCentered);
                $table_result[$cipher]->addCell()->addText(3, array('size' => 10), $cellAllCentered);
                $table_result[$cipher]->addCell()->addText(4, array('size' => 10), $cellAllCentered);
                $table_result[$cipher]->addCell()->addText(5, array('size' => 10), $cellAllCentered);
                $table_result[$cipher]->addCell()->addText(6, array('size' => 10), $cellAllCentered);
                $table_result[$cipher]->addCell()->addText(7, array('size' => 10), $cellAllCentered);
                $table_result[$cipher]->addCell()->addText(8, array('size' => 10), $cellAllCentered);

                if ($results['no_compliance'] != 1) {
                    $table_result[$cipher]->addCell()->addText(9, array('size' => 10), $cellAllCentered);
                }

                $curId = 0;
                $curSpec    = '';
                $curMeas    = '';
                $curNormDoc = '';

                $ugtp_desc_array  = [];
                $topIndexesArray  = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
                $topIndexNumber   = 0;

                $firstRowObject = true;

                /** helpers */

                foreach ($groupItems as $item) {

                    // ---- ugtp_desc сносочки (только 1 раз на item) ----
                    $additionalTopIndex = '';

                    $ugtpDescText = $item['ugtp_desc'] ?? '';
                    if (is_array($ugtpDescText)) {
                        $ugtpDescText = implode("\n", array_filter(array_map('strval', $ugtpDescText)));
                    } else {
                        $ugtpDescText = (string)$ugtpDescText;
                    }

                    if (trim($ugtpDescText) !== '') {
                        $topIndexNumber++;
                        $keyString = mb_str_split((string)$topIndexNumber);
                        foreach ($keyString as $digit) {
                            $additionalTopIndex .= $topIndexesArray[(int)$digit];
                        }
                        $additionalTopIndex .= ')';
                        $ugtp_desc_array[$topIndexNumber] = $ugtpDescText;
                    }

                    // ---- делимые колонки ----
                    $normdocArr = $toArr($item['Normdoc'] ?? '-');
                    $normvalArr = $toArr($item['Normval'] ?? '-');

                    // сколько строк рисуем (по факту требований)
                    $n = max(count($normdocArr), count($normvalArr));
                    $normdocArr = $padTo($normdocArr, $n, '-');
                    $normvalArr = $padTo($normvalArr, $n, '-');

                    // ВАЖНО: SpecificationTU НЕ паддим "-": повторяем на каждую строку
                    $specTuArr = $repeatOrPad($item['SpecificationTU'] ?? '-', $n, '-');

                    // Метод: если массив из 1 — повторяем; если массив из N — выравниваем
                    $methodArr = $repeatOrPad($item['Normdocmet'] ?? '-', $n, '-');
                    $methodUnique = array_values(array_unique(array_map('strval', $methodArr)));
                    $methodIsSingle = (count($methodUnique) === 1);

                    for ($i = 0; $i < $n; $i++) {
                        $table_result[$cipher]->addRow();

                        // 1) Object (на весь cipher-табличный блок)
                        if ($firstRowObject) {
                            $firstRowObject = false;
                            $table_result[$cipher]
                                ->addCell(null, ['vMerge' => 'restart', 'valign' => 'center'])
                                ->addText($item['Object'], ['size' => 10], $cellAllCentered);
                        } else {
                            $table_result[$cipher]->addCell(null, ['vMerge' => 'continue']);
                        }

                        // 2) Specification (как было: объединяем по одинаковому значению)
                        if (($item['Specification'] ?? '-') != $curSpec) {
                            $curSpec = $item['Specification'] ?? '-';
                            $textCell = $table_result[$cipher]->addCell(null, $cellRowSpan);
                            $this->addTextWithUnicodeIndices($textCell, $curSpec, ['size' => 10], $cellAllCentered);
                        } else {
                            $table_result[$cipher]->addCell(null, $cellRowContinue);
                        }

                        // 3) Ed (как было)
                        if (($item['Ed'] ?? '-') != $curMeas) {
                            $curMeas = $item['Ed'] ?? '-';
                            $table_result[$cipher]
                                ->addCell(null, $cellRowSpan)
                                ->addText($curMeas, ['size' => 10], $cellAllCentered);
                        } else {
                            $table_result[$cipher]->addCell(null, $cellRowContinue);
                        }

                        // 4) Normdoc (ДЕЛИМ: без merge)
                        $table_result[$cipher]
                            ->addCell('auto', $cellAllCentered)
                            ->addText((string)$normdocArr[$i], ['size' => 10], $cellAllCentered);

                        // 5) SpecificationTU (повторяем на каждую строку)
                        $textCell = $table_result[$cipher]->addCell('auto', $cellAllCentered);
                        $this->addTextWithUnicodeIndices($textCell, (string)$specTuArr[$i], ['size' => 10], $cellAllCentered);

                        // 6) Normval (ДЕЛИМ: без merge)
                        $normValText = (string)$normvalArr[$i];
                        if (strpos($normValText, 'мелкозернистого') !== false) {
                            $normValText = str_replace('мелкозернистого', "мелкозернис-\n<w:br/>того", $normValText);
                        }

                        $table_result[$cipher]
                            ->addCell('auto', $cellAllCentered)
                            ->addText($normValText, ['size' => 10], $cellAllCentered);

                        // 7) Normdocmet
                        if ($methodIsSingle) {
                            // метод один — ведём себя как раньше + на доп.строках просто continue
                            $methodText = (string)$methodUnique[0];

                            if ($i === 0) {
                                if ($methodText != $curNormDoc) {
                                    $curNormDoc = $methodText;
                                    $table_result[$cipher]
                                        ->addCell(null, $cellRowSpan)
                                        ->addText($methodText, ['size' => 10], $cellAllCentered);
                                } else {
                                    $table_result[$cipher]->addCell(null, $cellRowContinue);
                                }
                            } else {
                                // доп.строки из-за Normdoc/Normval
                                $table_result[$cipher]->addCell(null, $cellRowContinue);
                            }
                        } else {
                            // если вдруг методов реально несколько — печатаем построчно
                            $table_result[$cipher]
                                ->addCell('auto', $cellAllCentered)
                                ->addText((string)$methodArr[$i], ['size' => 10], $cellAllCentered);

                            // чтобы "сквозная" склейка не ломалась дальше
                            $curNormDoc = '';
                        }

                        // 8) Values (объединяем внутри item)
                        if ($i === 0) {
                            $cell = $table_result[$cipher]
                                ->addCell('auto', array_merge($cellAllCentered, ['vMerge' => 'restart']));
                            $textRun = $cell->addTextRun($cellAllCentered);
                            $textRun->addText($item['Values'] ?? '-', ['size' => 10]);
                            if ($additionalTopIndex !== '') {
                                $parts = explode(')', $additionalTopIndex);
                                foreach ($parts as $partIndex => $part) {
                                    if ($part !== '') {
                                        $textRun->addText($part, ['size' => 10, 'superScript' => true]);
                                    }
                                    if ($partIndex < count($parts) - 1) {
                                        $textRun->addText(')', ['size' => 10, 'superScript' => true]);
                                    }
                                }
                            }
                        } else {
                            $table_result[$cipher]->addCell('auto', ['vMerge' => 'continue']);
                        }

                        // 9) Result (объединяем внутри item)
                        if ($results['no_compliance'] != 1) {
                            if ($i === 0) {
                                $table_result[$cipher]
                                    ->addCell('auto', array_merge($cellAllCentered, ['vMerge' => 'restart']))
                                    ->addText($item['Result'] ?? '-', ['size' => 10], $cellAllCentered);
                            } else {
                                $table_result[$cipher]->addCell('auto', ['vMerge' => 'continue']);
                            }
                        }
                    }
                }

// ---- примечания как у вас ----
                $indexesString = "";
                foreach ($ugtp_desc_array as $key => $value) {
                    if (!$value) continue;
                    $indexesString .= "\n<w:br/>$key. $value";
                }

                if (!empty($protocolInformation['dopInfo1'])) {
                    if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                        $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                    }
                    $table_result[$cipher]->addRow();
                    $colspan = $results['no_compliance'] != 1 ? 9 : 8;
                    $table_result[$cipher]->addCell(null, ['gridSpan' => $colspan])
                        ->addText(
                            trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>"], "\n<w:br/>", htmlspecialchars($protocolInformation['dopInfo1']))) . $indexesString,
                            $FontStyle,
                            $paragraphStyleTableInfo
                        );
                } else if ($indexesString) {
                    $table_result[$cipher]->addRow();
                    $colspan = $results['no_compliance'] != 1 ? 9 : 8;
                    $table_result[$cipher]->addCell(null, ['gridSpan' => $colspan])
                        ->addText("" . substr($indexesString, 8), $FontStyle, $paragraphStyleTableInfo);
                }
            }
            $tableAllResult = [];
            $complexQueue   = [];

            $zernByCipher = [];
            foreach ($tableAllZern as $i => $zMeta) {
                if (isset($zMeta['cipher']) && isset($table_zern[$i])) {
                    $zernByCipher[$zMeta['cipher']] = $table_zern[$i];
                } elseif (isset($zMeta['cipher']) && isset($table_deformation[$i])) {
                    $zernByCipher[$zMeta['cipher']] = $table_deformation[$i];
                }
            }

            foreach ($cipherOrder as $i => $cipher) {

                $zernPlaceholder = $tableAllZern[$i]['name_table'] ?? '${table_zern}';
                $zernMacro       = preg_replace('/^\$\{|\}$/', '', $zernPlaceholder);

                $zernTable = $zernByCipher[$cipher] ?? null;

                if ($zernTable) {
                    $tableAllResult[] = [
                        'type'      => 'zern',
                        'name_table' => $zernPlaceholder,
                        'zern_i'    => $i,
                    ];
                    $complexQueue[] = [
                        'macro' => $zernMacro,
                        'table' => $zernTable,
                    ];
                }

                if (isset($table_result[$cipher])) {
                    $tableAllResult[] = [
                        'type'       => 'result',
                        'name_table' => '${table_result}',
                        'cipher'     => $cipher,
                    ];
                    $complexQueue[] = [
                        'macro' => 'table_result',
                        'table' => $table_result[$cipher],
                    ];
                }
            }
            //$this->pre($tableAllResult);
        } else {
            $section = $phpWord->addSection();
            $table_result = $section->addTable($styleTable);
            $table_result->addRow(1417, array('tblHeader' => true));
            //$table_result->addCell(self::centimeterSizeToTwips(3.9), $cellRowSpan)->addText('Объект исследований и испытаний (шифр проб/образцов в ИЦ', array('size' => 10), $cellAllCentered);
            $cell = $table_result->addCell(
                self::centimeterSizeToTwips(4.9),
                ['vMerge' => 'restart', 'valign' => 'center']
            );

            $pCenter = [
                'align' => 'center',
                'alignment' => 'center',
                'spaceBefore' => 0,
                'spaceAfter' => 0,
            ];
            $cell->addText("\u{200B}", ['size' => 1], $pCenter);
            $cell->addText('Объект исследований', ['size' => 10], $pCenter);
            $cell->addText('и испытаний', ['size' => 10], $pCenter);
            $cell->addText('(шифр проб/образцов в ИЦ)', ['size' => 10], $pCenter);
            $table_result->addCell($results['no_compliance'] != 1 ? self::centimeterSizeToTwips(3.6) : self::centimeterSizeToTwips(6.2), $cellRowSpan)->addText('Определяемая характеристика (показатель)', array('size' => 10), $cellAllCentered);
            $table_result->addCell(self::centimeterSizeToTwips(0.9), $cellRowSpan)->addText('Ед. изм.', array('size' => 10), $cellAllCentered);
            $table_result->addCell(null, $cellColSpan3)->addText('Требования нормативных документов', array('size' => 10), $cellAllCentered);
            $table_result->addCell(self::centimeterSizeToTwips(4), $cellRowSpan)->addText('Документ, устанавливающий правила и методы исследований (испытаний) и измерений (раздел, пункт)', array('size' => 10), $cellAllCentered);
            $table_result->addCell(self::centimeterSizeToTwips(2.7), $cellRowSpan)->addText('Результаты исследований (испытаний) и измерений', array('size' => 10), $cellAllCentered);
            if ($results['no_compliance'] != 1) {
                $table_result->addCell(self::centimeterSizeToTwips(2.6), $cellRowSpan)->addText('Соответствие характеристики (показателя) требованиям нормативной (проектной) документации', array('size' => 10), $cellAllCentered);
            }
            $table_result->addRow(null, array('tblHeader' => true));
            $table_result->addCell(self::centimeterSizeToTwips(3.9), $cellRowContinue);
            $table_result->addCell($results['no_compliance'] != 1 ? self::centimeterSizeToTwips(3.6) : self::centimeterSizeToTwips(6.2), $cellRowContinue);
            $table_result->addCell(self::centimeterSizeToTwips(0.9), $cellRowContinue);
            $table_result->addCell(self::centimeterSizeToTwips(2.6))->addText('нормативная (проектная) документация (раздел, пункт)', array('size' => 10), $cellAllCentered);
            $table_result->addCell(self::centimeterSizeToTwips(2.6))->addText('наименование характеристики (показателя)', array('size' => 10), $cellAllCentered);
            $table_result->addCell(self::centimeterSizeToTwips(2.6))->addText('нормативное значение характеристики (показателя)', array('size' => 10), $cellAllCentered);
            $table_result->addCell(self::centimeterSizeToTwips(4), $cellRowContinue);
            $table_result->addCell(self::centimeterSizeToTwips(2.7), $cellRowContinue);
            if ($results['no_compliance'] != 1) {
                $table_result->addCell(self::centimeterSizeToTwips(2.6), $cellRowContinue);
            }
            $table_result->addRow(250, array('tblHeader' => true));
            $table_result->addCell()->addText(1, array('size' => 10), $cellAllCentered);
            $table_result->addCell()->addText(2, array('size' => 10), $cellAllCentered);
            $table_result->addCell()->addText(3, array('size' => 10), $cellAllCentered);
            $table_result->addCell()->addText(4, array('size' => 10), $cellAllCentered);
            $table_result->addCell()->addText(5, array('size' => 10), $cellAllCentered);
            $table_result->addCell()->addText(6, array('size' => 10), $cellAllCentered);
            $table_result->addCell()->addText(7, array('size' => 10), $cellAllCentered);
            $table_result->addCell()->addText(8, array('size' => 10), $cellAllCentered);
            if ($results['no_compliance'] != 1) {
                $table_result->addCell()->addText(9, array('size' => 10), $cellAllCentered);
            }
            $curId = 0;

            $curSpec = '';
            $curMeas = '';
            $curNorm = '';      // оставим для случая, когда нормативка одна строка
            $curNormDoc = '';

            $ugtp_desc_array = [];
            $topIndexesArray = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
            $topIndexNumber = 0;

// helpers
            $toArr = function ($v): array {
                if (is_array($v)) {
                    $v = array_values($v);
                    return count($v) ? $v : ['-'];
                }
                if ($v === null || $v === '') return ['-'];
                return [(string)$v];
            };

            $padTo = function (array $arr, int $n, $pad = '-'): array {
                $arr = array_values($arr);
                while (count($arr) < $n) $arr[] = $pad;
                return $arr;
            };

            $repeatOrPad = function ($v, int $n, $pad = '-') use ($padTo): array {
                if (is_array($v)) return $padTo(array_values($v), $n, $pad);
                $v = ($v === null || $v === '') ? $pad : (string)$v;
                return array_fill(0, $n, $v);
            };

            foreach ($results as $key => $tableRes) {
                if ($key === 'count' || $key === 'name_table' || $key === 'no_compliance') {
                    continue;
                }

                // Сноска (один раз на показатель)
                $additionalTopIndex = '';
                if (!empty($tableRes['ugtp_desc'])) {
                    $topIndexNumber++;
                    $keyString = mb_str_split((string)$topIndexNumber);
                    foreach ($keyString as $digit) {
                        $additionalTopIndex .= $topIndexesArray[(int)$digit];
                    }
                    $additionalTopIndex .= ')';
                    $ugtp_desc_array[$topIndexNumber] = $tableRes['ugtp_desc'];
                }

                // --- НОРМАТИВКА: делим на строки ---
                $normdocArr = $toArr($tableRes['Normdoc'] ?? '-');
                $normvalArr = $toArr($tableRes['Normval'] ?? '-');

                // число строк = по нормативам
                $n = max(count($normdocArr), count($normvalArr));
                $normdocArr = $padTo($normdocArr, $n, '-');
                $normvalArr = $padTo($normvalArr, $n, '-');

                // SpecificationTU обычно одна => повторяем на все строки нормативки
                $specTuArr = $repeatOrPad($tableRes['SpecificationTU'] ?? '-', $n, '-');

                // Normdocmet тоже может быть массивом (обычно одинаковый) => повторяем/паддим
                $methodArr = $repeatOrPad($tableRes['Normdocmet'] ?? '-', $n, '-');
                $methodUnique   = array_values(array_unique(array_map('strval', $methodArr)));
                $methodIsSingle = (count($methodUnique) === 1);

                for ($i = 0; $i < $n; $i++) {

                    $table_result->addRow();

                    /**
                     * 1) Object — как было, но внутри разделения (i>0) всегда continue
                     */
                    if ($i === 0) {
                        if (($tableRes['id'] ?? null) != $curId) {
                            $curId = $tableRes['id'] ?? null;
                            $table_result->addCell(null, $cellRowSpan)
                                ->addText($tableRes['Object'], ['size' => 10], $cellAllCentered);
                        } else {
                            $table_result->addCell(null, $cellRowContinue);
                        }
                    } else {
                        $table_result->addCell(null, $cellRowContinue);
                    }

                    /**
                     * 2) Specification — как было, но внутри разделения (i>0) continue
                     */
                    if ($i === 0) {
                        if (($tableRes['Specification'] ?? '-') != $curSpec) {
                            $curSpec = $tableRes['Specification'] ?? '-';
                            $textCell = $table_result->addCell(null, $cellRowSpan);
                            $this->addTextWithUnicodeIndices($textCell, $curSpec, ['size' => 10], $cellAllCentered);
                        } else {
                            $table_result->addCell(null, $cellRowContinue);
                        }
                    } else {
                        $table_result->addCell(null, $cellRowContinue);
                    }

                    /**
                     * 3) Ed — как было, но внутри разделения (i>0) continue
                     */
                    if ($i === 0) {
                        if (($tableRes['Ed'] ?? '-') != $curMeas) {
                            $curMeas = $tableRes['Ed'] ?? '-';
                            $table_result->addCell(null, $cellRowSpan)
                                ->addText($curMeas, ['size' => 10], $cellAllCentered);
                        } else {
                            $table_result->addCell(null, $cellRowContinue);
                        }
                    } else {
                        $table_result->addCell(null, $cellRowContinue);
                    }

                    /**
                     * 4) Normdoc — ДЕЛИМ (каждая строка своя, без merge)
                     */
                    $table_result->addCell('auto', $cellAllCentered)
                        ->addText((string)$normdocArr[$i], ['size' => 10], $cellAllCentered);

                    /**
                     * 5) SpecificationTU — повторяем на каждую строку нормативки
                     */
                    $textCell = $table_result->addCell('auto', $cellAllCentered);
                    $this->addTextWithUnicodeIndices($textCell, (string)$specTuArr[$i], ['size' => 10], $cellAllCentered);

                    /**
                     * 6) Normval — ДЕЛИМ
                     */
                    $table_result->addCell('auto', $cellAllCentered)
                        ->addText((string)$normvalArr[$i], ['size' => 10], $cellAllCentered);

                    /**
                     * 7) Normdocmet — если один и тот же, показываем 1 раз и мерджим внутри разделения.
                     *    При n==1 оставляем старую логику склейки по $curNormDoc.
                     */
                    if ($methodIsSingle) {
                        $methodText = (string)$methodUnique[0];

                        if ($n === 1) {
                            // старое поведение: группировка между соседними строками
                            if ($methodText != $curNormDoc) {
                                $curNormDoc = $methodText;
                                $table_result->addCell(null, $cellRowSpan)
                                    ->addText($methodText, ['size' => 10], $cellAllCentered);
                            } else {
                                $table_result->addCell(null, $cellRowContinue);
                            }
                        } else {
                            // новое: мерджим только внутри этого показателя
                            if ($i === 0) {
                                $table_result->addCell(null, $cellRowSpan)
                                    ->addText($methodText, ['size' => 10], $cellAllCentered);
                            } else {
                                $table_result->addCell(null, $cellRowContinue);
                            }
                        }
                    } else {
                        // разные методы — печатаем построчно
                        $table_result->addCell('auto', $cellAllCentered)
                            ->addText((string)$methodArr[$i], ['size' => 10], $cellAllCentered);
                    }

                    /**
                     * 8) Values — показываем 1 раз, на остальных строках continue
                     */
                    if ($i === 0) {
                        $cell = $table_result->addCell('auto', $cellRowSpan);
                        $textRun = $cell->addTextRun($cellAllCentered);
                        $textRun->addText($tableRes['Values'] ?? '-', ['size' => 10]);
                        if ($additionalTopIndex !== '') {
                            $parts = explode(')', $additionalTopIndex);
                            foreach ($parts as $partIndex => $part) {
                                if ($part !== '') {
                                    $textRun->addText($part, ['size' => 10, 'superScript' => true]);
                                }
                                if ($partIndex < count($parts) - 1) {
                                    $textRun->addText(')', ['size' => 10, 'superScript' => true]);
                                }
                            }
                        }
                    } else {
                        $table_result->addCell('auto', $cellRowContinue);
                    }

                    /**
                     * 9) Result — показываем 1 раз, на остальных строках continue
                     */
                    if ($results['no_compliance'] != 1) {
                        if ($i === 0) {
                            $table_result->addCell('auto', $cellRowSpan)
                                ->addText($tableRes['Result'] ?? '-', ['size' => 10], $cellAllCentered);
                        } else {
                            $table_result->addCell('auto', $cellRowContinue);
                        }
                    }
                }
            }

            $indexesString = "";

            foreach ($ugtp_desc_array as $key => $value) {
                if (!$value) continue;

                $indexesString .= "\n<w:br/>$key. $value";
            }
            if (!empty($protocolInformation['dopInfo1'])) {
                if (substr($protocolInformation['dopInfo1'], -1) === "\n") {
                    $protocolInformation['dopInfo1'] = substr($protocolInformation['dopInfo1'], 0, -1);
                }
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" .
                        trim(str_replace(["\r\n", "\n", "\r", "<w:br/><w:br/>"], "\n<w:br/>", htmlspecialchars($protocolInformation['dopInfo1']))) . $indexesString, $FontStyle, $paragraphStyleTableInfo);
            } else if ($indexesString) {
                $table_result->addRow();
                $table_result->addCell(null, $results['no_compliance'] != 1 ? $cellColSpan9 : $cellColSpan8)
                    ->addText("" .
                        substr($indexesString, 8), $FontStyle, $paragraphStyleTableInfo);
            }
        }

        $result2 = $results;

        unset($result2['count']);
        unset($result2['name_table']);
        unset($result2['no_compliance']);

        if (!empty($result2)) {
            if (
                empty($tableAllZern) && ($protocolInformation['protocol_type'] != 0 || $protocolInformation['protocol_type'] != 1)
                || (!empty($tableAllZern)) && $protocolShort
            ) {
                $tableAllResult[] = $results;
            }
        }

        // Если есть при расчёте среднего отмечен чекбокс "Выводить единичные значения в протокол?" и протокол стандартный, еще одну таблицу с единичными значениями.
        if (!empty($tableData['sred_only']) && !$protocolShort) {
            $tableAllResult[] = $tableData['sred_only'];
        } else if (!empty($tableData['sred']) && !$protocolShort) {
            $tableAllResult[] = $tableData['sred'];
        }

        $countTable = count($tableAllResult);
        $replacement = [];
        $replacementPlot = [];
        if ($protocolShort || in_array($protocolInformation['protocol_type'], [55, 56, 57, 58, 70, 71, 73])) {
            $numTable = 1;
        } else {
            $numTable = 2;
        }

        foreach ($tableAllResult as $tab) {
            $replacement[] = [
                'numTable' => $numTable,
                'table_r' => $tab['name_table'],
            ];
            $numTablePre[] = $numTable;
            $numTable++;
        }

        // Неразрушающий контроль
        if (!empty($tableAllNk)) {
            $i = 0;
            foreach ($tableAllNk as $tab) {
                $tableName = $i ? '' : 'Таблица ' . $numTable;

                $replacement[] = [
                    'numTable' => $tableName,
                    'table_r' => $tab['name_table'],
                ];
                $i++;
            }
            $numTablePre[] = $numTable;
            $numTable++;
            $addTableName = 1;

            foreach ($gradationRepl as $k => $tableDataItem) {
                $tableName = 'Таблица А.' . $addTableName;

                $replacementPlot[] = [
                    'numTable' => $tableName,
                    'table_p' => $tableDataItem['name_table'],
                    'plot' => $plotBlocks[$k]['plot_name'] ?? '',
                ];

                $addTableName++;
            }
        }
        $tab4 = '';
        $tab5 = '';
        if (in_array($protocolInformation['protocol_type'], [3, 4, 5, 60, 72])) {
            $tab4 .= "– результаты исследований и испытаний относятся только к испытанной конструкции.\n<w:br/>";
        } else {
            $tab4 .= "– результаты исследований и испытаний относятся только к испытанной(ным) пробе(ам)/образцу(цам);\n<w:br/>";
        }

        if (!$results['no_compliance']) {
            $tab4 .= "– заключение о соответствии принято на основании документа «Правила принятия решений в ИЦ ООО «УралНИИстром»;\n<w:br/>";
            if (in_array($protocolInformation['protocol_type'], [73])) {
                $tab5 .= "\n<w:br/>– заключение о соответствии принято на основании документа «Правила принятия решений в ИЦ ООО «УралНИИстром»;";
            }
        }
        //if ((int)$protocolInformation['protocol_type'] != 60) {

        // 0 => заказчик, 1 => не заказчик (специалисты)
        // группируем по материалу, а внутри выводим шифры полностью, но компактно:
        // 353.1/26, 353.2/26, 353.5/26-353.7/26
        $bySel = [0 => [], 1 => []];

        foreach ($results as $k => $r) {
            if (!is_int($k)) continue; // пропускаем служебные ключи

            $sel = (int)($r['selection_type'] ?? 0); // null => 0
            if ($sel !== 1) $sel = 0;

            $cipher = trim((string)($r['cipher'] ?? ''));
            if ($cipher === '') continue;

            // парсим: 353.12/26 -> base=353, n=12, suf=26
            if (!preg_match('~^\s*(\d+)\.(\d+)\s*/\s*(\d+)\s*$~', $cipher, $m)) continue;
            $base = (int)$m[1];
            $n    = (int)$m[2];
            $suf  = $m[3]; // "26"

            // имя материала
            $name = trim((string)($r['custom_cipher'] ?? ''));
            if ($name === '') {
                $obj = (string)($r['Object'] ?? '');
                $name = trim(preg_replace('~\s*\(.*$~u', '', $obj));
            }
            if ($name === '') $name = 'Проба';

            // храним по base/suf, чтобы корректно собирать диапазоны
            $bySel[$sel][$name][$base . '/' . $suf][] = $n;
        }

        $hasCustomer = !empty($bySel[0]);
        $hasSpecial  = !empty($bySel[1]);

        $who = 'ООО "УралНИИстром"';

        // строим строку диапазонов из массива номеров (n)
        $numsToRanges = function(array $nums, int $base, string $suf): array {
            $nums = array_values(array_unique(array_map('intval', $nums)));
            sort($nums);

            $out = [];
            $start = null; $prev = null;

            foreach ($nums as $x) {
                if ($start === null) { $start = $prev = $x; continue; }

                if ($x === $prev + 1) { $prev = $x; continue; }

                // закрываем диапазон
                if ($start === $prev) {
                    $out[] = "{$base}.{$start}/{$suf}";
                } else {
                    $out[] = "{$base}.{$start}/{$suf}-{$base}.{$prev}/{$suf}";
                }

                $start = $prev = $x;
            }

            if ($start !== null) {
                if ($start === $prev) {
                    $out[] = "{$base}.{$start}/{$suf}";
                } else {
                    $out[] = "{$base}.{$start}/{$suf}-{$base}.{$prev}/{$suf}";
                }
            }

            return $out;
        };

        // helper: собрать строки вида "Арматура (822.1/26-822.2/26, 822.5/26)"
        $buildLines = function(array $group) use ($numsToRanges): string {
            $lines = [];

            foreach ($group as $name => $bases) {
                $parts = [];

                foreach ($bases as $baseSuf => $nums) {
                    [$baseStr, $suf] = explode('/', $baseSuf, 2);
                    $base = (int)$baseStr;

                    $ranges = $numsToRanges($nums, $base, $suf);
                    foreach ($ranges as $r) $parts[] = $r;
                }

                // чтобы было стабильно
                natsort($parts);
                $parts = array_values($parts);

                $lines[] = $name . ' (' . implode(', ', $parts) . ')';
            }

            return $lines ? (implode(";\n<w:br/>", $lines) . ";\n<w:br/>") : '';
        };

        // 1) как раньше: все пробы заказчика
        if (($hasCustomer && !$hasSpecial) && $protocolInformation['OtborProb'] != '') {
            $tab4 .= "– пробы отобраны и доставлены в ИЦ заказчиком;\n<w:br/>";
        } elseif (($hasSpecial && !$hasCustomer) && $protocolInformation['OtborProb'] == '') {
            $tab4 .= "– пробы отобраны специалистами {$who}:\n<w:br/>";
            $tab4 .= $buildLines($bySel[0]);
        } elseif ($hasCustomer && $hasSpecial) {

            $tab4 .= "– пробы отобраны и доставлены в ИЦ заказчиком:\n<w:br/>";
            $tab4 .= $buildLines($bySel[0]);

            $tab4 .= "– пробы отобраны специалистами {$who}:\n<w:br/>";
            $tab4 .= $buildLines($bySel[1]);
        } elseif((!$hasCustomer && !$hasSpecial) && $protocolInformation['OtborProb'] != '') {
            $tab4 .= "– пробы отобраны и доставлены в ИЦ заказчиком;\n<w:br/>";
        }
        // }

        $tab4 .= "*– информация предоставлена Заказчиком.";
        if (!empty($protocolInformation['user_appr_protocol'])) {
            if ($protocolInformation['user_appr_protocol'] == '-1') {
                if ($protocolInformation['user_appr_to_protocol'] == 9) {
                    $apprtab = "руководителя испытательного центра";
                } elseif ($protocolInformation['user_appr_to_protocol'] == 15) {
                    $apprtab = "руководителя лаборатории физико-механических испытаний";
                } elseif ($protocolInformation['user_appr_to_protocol'] == 11) {
                    $apprtab = "руководителя лаборатории физико-химический испытаний";
                } elseif ($protocolInformation['user_appr_to_protocol'] == 87) {
                    $apprtab = "руководителя лаборатории строительных материалов";
                } elseif ($protocolInformation['user_appr_to_protocol'] == 32) {
                    $apprtab = "руководителя дорожно-строительной лаборатории";
                }
                $number_command = $protocolInformation['number_command'];
                $number_date = date('d.m.Y', strtotime($protocolInformation['number_date']));
                if(!$protocolShort) {
                    $tab4 .= "\n<w:br/>– протокол исследований и испытаний утвержден лицом, исполняющим " . $apprtab . ",\n<w:br/> в соответствии с приказом № " . $number_command . " от " . $number_date . " г. «О временном исполнении обязанностей отсутствующего сотрудника»";
                } else {
                    $tab4 .= "\n<w:br/>– протокол исследований и испытаний утвержден лицом, исполняющим " . $apprtab . ", в соответствии с приказом № " . $number_command . " от " . $number_date . " г. «О временном исполнении обязанностей отсутствующего сотрудника»";
                }
            }
        }

        $template->setValue('tab4', $tab4);
        $template->setValue('tab5', $tab5);
        if ($protocolInformation['protocol_type'] == 56 || $protocolInformation['protocol_type'] == 58) {
            $template->setValue('oskSecondProcent', str_replace(".", ",", $oskSecondProcent) ?? '...');
        }


        $protocolInformation['numTabStr'] = implode(', ', $numTablePre);
        if (
            !empty($protocolInformation['numTabStr'])
            && $protocolInformation['numTabStr'] !== "2, 3"
            && strpos($protocolInformation['numTabStr'], ',') !== false
        ) {

            $numbers = array_map('intval', array_map('trim', explode(',', $protocolInformation['numTabStr'])));
            $isSequential = range($numbers[0], end($numbers)) == $numbers;

            if ($isSequential && count($numbers) > 1) {
                $protocolInformation['numTabStr'] = $numbers[0] . '-' . end($numbers);
            }
        }
        $template->cloneBlock('block_result', $countTable, true, false, $replacement);

        if (!empty($tableAllZern)) {
            if ($protocolInformation['protocol_type'] == 0 || $protocolInformation['protocol_type'] == 1 && !empty($complexQueue)) {
                foreach ($complexQueue as $q) {
                    $template->setComplexBlock($q['macro'], $q['table']);
                }
            } else {
                foreach ($tableAllZern as $key => $val) {
                    if ($table_deformation) {
                        $template->setComplexBlock($val['name_table'], $table_deformation[$key]);
                    } else {
                        if ($protocolInformation['protocol_type'] == 0 || $protocolInformation['protocol_type'] == 1) {
                            $template->setComplexBlock($val['name_table'], $table_zern[$key]);
                        } else {
                            $template->setComplexBlock($val['name_table'], $table_zern[$key]);
                        }
                    }
                }
            }
        }

        if (!empty($table_sred)) {
            $template->setComplexBlock('table_sred', $table_sred);
        }

        if (!empty($table_frost) && !$protocolShort) {
            $template->setComplexBlock('table_frost', $table_frost);
        } elseif (!empty($table_nk)) {
            $template->cloneBlock('block_plot', $countTable, true, false, $replacementPlot);
            $template->cloneBlock('block_drawing', $countTable, true, false, $replacementDrawing);

            foreach ($tableAllNk as $key => $val) {
                $template->setComplexBlock($val['name_table'], $table_nk[$key]);
            }

            foreach ($gradationRepl as $key => $replData) {
                $template->setComplexBlock($replData['name_table'], $gradationTables[$key]);

                // Вывод графика
                if (!str_ends_with($plotImages[$key], '.png')) {
                    $template->setValue($plotBlocks[$key]['plot_name'], '');
                    $template->setValue('${plotImages}', '');
                } else {
                    $template->setComplexBlock($plotBlocks[$key]['plot_name'], $plotTable[$key]);

                    $template->setImageValue('plotImages', [
                        'path' => $plotImages[$key],
                        'width' => 670,
                        'height' => 400,
                        'alignment' => \PhpOffice\PhpWord\SimpleType\Jc::CENTER,
                    ]);
                }
            }

            /*foreach ($gradationAllNk as $key => $val) {
                $template->setComplexBlock($val['name_table'], $gradation[$key]);
            }*/

            // Вывод графика
            /*foreach ($chartAllNk as $key => $val) {
                if (!str_ends_with($plot[$key], '.png')) {
                    $template->setValue($val['name_plot'], '');
                    $template->setValue('${myImage}', '');
                    continue;
                }

                $template->setComplexBlock($val['name_plot'], $plotTable[$key]);

                $template->setImageValue('myImage', [
                    'path' => $plot[$key],
                    'width' => 670,
                    //'width' => 680,
                    'height' => 400,
                    'alignment' => \PhpOffice\PhpWord\SimpleType\Jc::CENTER,
                ]);
            }*/

            // Вывод рисунка расположения участков проведения испытаний
            foreach ($replacementDrawing as $k => $rd) {
                $template->setComplexBlock($rd['table_d'], $tableDrawing[$k]);
                $template->setImageValue('imageDrawing', [
                    'path' => $tableData['drawing'][$k]['path'],
                    'width' => 680,
                    'height' => 400,
                    'alignment' => \PhpOffice\PhpWord\SimpleType\Jc::CENTER,
                ]);
            }
        } else {
            if (!empty($results)) {
                if (is_array($table_result) && count($table_result) === 1) {
                    $table_result = reset($table_result);
                }
                if (is_array($table_result)) {
                    $tables = $table_result;
                    foreach ($tables as $table) {
                        $template->setComplexBlock("table_result", $table);
                    }
                } else {
                    if (!empty($frost)) {
                        $template->setComplexBlock('table_frost', $table_result);
                    }
                    if ($table_zern[0] && empty($table_result)) {
                        $table_result = $table_zern[0];
                    }
                    $template->setComplexBlock("table_result", $table_result);
                }
            }
        }

        $protocolInformation['num_ps'] = $protocolInformation['inputInProtocol'] ? '8 ' : '7 ';

        //		$template->setComplexBlock('table_result', $table_result);
        $template->setComplexBlock('table_oborud', $table_oborud);

        //Условия проведения испытаний
        $section = $phpWord->addSection();
        if (in_array($protocolInformation['protocol_type'], [60])) {
            $conditionHeader = $protocolInformation['inputInProtocol'] ? "7 Условия проведения исследований и испытаний:" : "";
            $conditionText = $protocolInformation['inputInProtocol'] ? "– температура воздуха: {$protocolInformation['tIspit']}°C <w:br/>– относительная влажность воздуха: {$protocolInformation['vIspit']} %" : "";
        }
        if (in_array($protocolInformation['protocol_type'], [3, 4, 5, 72])) {
            $conditionHeader = $protocolInformation['inputInProtocol'] ? "7 Условия проведения исследований и испытаний:" : "";
            $conditionText = [
                ['Conditions' => "– температура воздуха: {$protocolInformation['tIspit']} °C;"],
                ['Conditions' => "– относительная влажность воздуха: {$protocolInformation['vIspit']} %;"],
            ];
            $conditionText = $protocolInformation['inputInProtocol'] ? $conditionText : [];
        } elseif ($protocolInformation['protocol_type'] != 60) {
            $conditionHeader = $protocolInformation['inputInProtocol'] ? "7 Условия проведения исследований и испытаний:" : "";
            $conditionText = $protocolInformation['inputInProtocol'] ? "– температура воздуха: {$protocolInformation['tIspit']} °C <w:br/>– относительная влажность воздуха: {$protocolInformation['vIspit']} %<w:br/>– атмосферное давление: {$protocolInformation['pIspit']} кПа" : "";
        }

        $conditionsTitle = $section->addText($conditionHeader, $FontStyleTitle, $paragraphStyleText1);
        $template->setComplexBlock('ConditionsTitle', $conditionsTitle);

        if (in_array($protocolInformation['protocol_type'], [3, 4, 5, 72])) {
            $template->cloneRowAndSetValues('Conditions', $conditionText);
        } else {
            $conditionsText = $section->addText($conditionText, $FontStyle, $paragraphStyleText1);
            $template->setComplexBlock('Conditions', $conditionsText);
        }

        //Подписи в протоколе
        $verifyStr = '';

        foreach ($varify as $var) {
            if ($protocolInformation['protocol_type'] == 33 || $protocolInformation['protocol_type'] == 44 || $protocolInformation['protocol_type'] == 57 || $protocolInformation['protocol_type'] == 58 || $protocolInformation['protocol_type'] == 60 || $protocolInformation['protocol_type'] == 70 || $protocolInformation['protocol_type'] == 71 || $protocolInformation['protocol_type'] == 73) {
                $verifyStr .= " {$var['WorkPos']} ООО «УралНИИстром» {$var['Ispolnitel']}\n<w:br/>";
            } elseif ($protocolInformation['protocol_type'] == 0) {
                $verifyStr .= "{$var['WorkPos']} ООО «УралНИИстром»____________________{$var['Ispolnitel']}\n<w:br/>";
            } else {
                $verifyStr .= "{$var['WorkPos']} ООО «УралНИИстром»__________{$var['Ispolnitel']}\n<w:br/>";
            }
        }

        if ($protocolInformation['protocol_type'] === '3') {
            $verifyStr = rtrim($verifyStr, "\n<w:br/>");
        }

        $protocolInformation['verify_protocol'] = $verifyStr;

        $styleTableInfo = array('borderSize' => 3, 'borderColor' => '000000');

        $clientName = '';

        if (!empty($protocolInformation['nZakazchikFull']) && !empty($protocolInformation['nZakazchik'])) {
            $clientName = "{$protocolInformation['nZakazchikFull']} ({$protocolInformation['nZakazchik']})";
        } elseif (!empty($protocolInformation['nZakazchikFull']) && empty($protocolInformation['nZakazchik'])) {
            $clientName = $protocolInformation['nZakazchikFull'];
        } elseif (empty($protocolInformation['nZakazchikFull']) && !empty($protocolInformation['nZakazchik'])) {
            $clientName = $protocolInformation['nZakazchik'];
        } else {
            $clientName = '-';
        }

        $allCharacteristics = [];

        $charResponse = $this->DB->Query("
        SELECT um.name
        FROM ulab_gost_to_probe ugtp
        LEFT JOIN ulab_methods um ON um.id = ugtp.method_id
        WHERE ugtp.protocol_id = '{$protocolInformation['id']}'
        GROUP BY um.name
        ");

        while ($row = $charResponse->Fetch()) {
            $allCharacteristics[] = $row['name'];
        }


        $rowHeight = 557;
        $section = $phpWord->addSection();
        $table_information = $section->addTable($styleTableInfo);

        $table_information->addRow($rowHeight);
        $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Основание для проведения исследований и испытаний', array('size' => 10), array('align' => 'both'));
        $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText($protocolInformation['nDogovor'], array('size' => 10), array('align' => 'both'));
        $table_information->addRow($rowHeight);
        $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Заказчик*', array('size' => 10), array('align' => 'both'));
        $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText($clientName, array('size' => 10), array('align' => 'both'));
        $table_information->addRow($rowHeight);
        $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText("Адрес\xC2\xA0заказчика юридический/фактический*", array('size' => 10), array('align' => 'both'));
        $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText($protocolInformation['aZakazchik'], array('size' => 10), array('align' => 'both'));
        $table_information->addRow($rowHeight);
        $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('ИНН/ОГРН Заказчика*', array('size' => 10), array('align' => 'both'));
        $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['innZakazchik']}/{$protocolInformation['ogrnZakazchik']}", array('size' => 10), array('align' => 'both'));
        if ($protocolInformation['protocol_type'] !== '3' && $protocolInformation['protocol_type'] !== '5' && $protocolInformation['protocol_type'] !== '60'  && $protocolInformation['protocol_type'] !== '72') {
            $table_information->addRow($rowHeight);
            $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Дата поступления проб/образцов (№ регистрации в ИЦ)', array('size' => 10), array('align' => 'both'));
            if(!empty($protocolInformation['dProbe2']))
                $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['dProbe2']}", array('size' => 10), array('align' => 'left'));
            else $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['dProbe']} ({$protocolInformation['nProbe_reg']})", array('size' => 10), array('align' => 'both'));
            $table_information->addRow($rowHeight);
            $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Место отбора; дата отбора проб/образцов' . ($protocolInformation['clientTaken'] ? '*' : ''), array('size' => 10), array('align' => 'both'));
            $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['mestoSboraProbe']}", array('size' => 10), array('align' => 'both'));
            if ($protocolInformation['career']) {
                $table_information->addRow($rowHeight);
                $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Наименование карьера*', array('size' => 10), array('align' => 'both'));
                $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['career']}", array('size' => 10), array('align' => 'both'));
            }
        }
        if (!empty($protocolInformation['oStroit'])) {
            //			$this->pre($protocolInformation['namesForProtocol']);
            $table_information->addRow($rowHeight);
            $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Объект строительства*', array('size' => 10), array('align' => 'both'));
            $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['oStroit']}", array('size' => 10), array('align' => 'both'));
        }
        if ($protocolInformation['determined_characteristics'] && $protocolInformation['protocol_type'] == '2') {
            $table_information->addRow($rowHeight);
            $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Определяемые характеристики', array('size' => 10), array('align' => 'both'));
            $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['determined_characteristics_list']}", array('size' => 10), array('align' => 'both'));
        }
        if (in_array($protocolInformation['protocol_type'], [3, 4, 5, 60, 72])) {
            if (in_array($protocolInformation['protocol_type'], [3, 5, 60, 72])) {
                $table_information->addRow($rowHeight);
                $protocolInformation['Description'] = preg_replace('~<w:(?:br|tab)\s*/>~iu', '',  $protocolInformation['Description']);
                $protocolInformation['Description'] = str_replace(["\r\n", "\n", "\r", "\t", "<w:br/>"], '', $protocolInformation['Description']);
                $protocolInformation['Description'] = preg_replace('~<w:i\b[^>]*/>~iu', '', $protocolInformation['Description']);
                $protocolInformation['Description'] = preg_replace('~<w:rPr\b[^>]*>.*?</w:rPr>~isu', '', $protocolInformation['Description']);
                $protocolInformation['Description'] = preg_replace('~<[^>]+>~', '', $protocolInformation['Description']);
                $protocolInformation['Description'] = str_replace(' Класс бетона', '. Класс бетона', $protocolInformation['Description']);

                //$protocolInformation['Description'] = str_replace("градуировочной зависимости.<w:br/>\n", 'градуировочной зависимости.', $protocolInformation['Description']);
                $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Объект исследований и испытаний*', array('size' => 10), array('align' => 'both'));
                $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['Description']}", array('size' => 10, 'italic' => false), array('align' => 'both'));
            } else {
                $table_information->addRow($rowHeight);
                $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Объект исследований и испытаний*', array('size' => 10), array('align' => 'both'));
                $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['namesForProtocol']}", array('size' => 10), array('align' => 'both'));
            }
            $table_information->addRow($rowHeight);
            $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Дата бетонирования*', array('size' => 10), array('align' => 'both'));
            $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['сoncretingDate']}", array('size' => 10), array('align' => 'both'));
        } else {
            $table_information->addRow($rowHeight);
            $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Объект исследований и испытаний* (шифр пробы/образца в ИЦ)', array('size' => 10), array('align' => 'both'));
            $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['oIspit']}", array('size' => 10), array('align' => 'both'));
        }
        $table_information->addRow($rowHeight);
        $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Дата проведения исследований и испытаний', array('size' => 10), $cellVCentered);
        $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("{$protocolInformation['d1Ispit']}{$protocolInformation['d2Ispit']}", array('size' => 10), array('align' => 'both'));
        $table_information->addRow($rowHeight);
        $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Результаты исследований и испытаний', array('size' => 10), $cellVCentered);
        $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("Приведены в таблице(ах) {$protocolInformation['numTabStr']}", array('size' => 10), array('align' => 'both'));
        if (in_array($protocolInformation['protocol_type'], [3, 4, 5, 60])) {
            $table_information->addRow($rowHeight);
            $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Градуировочная зависимость', array('size' => 10), array('align' => 'both'));
            $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("Приведена в Приложении А", array('size' => 10), array('align' => 'both'));
            $table_information->addRow($rowHeight);
            $table_information->addCell(self::percentToTwips(40), $cellBothCentered)->addText('Схема расположения контролируемых участков*', array('size' => 10), array('align' => 'both'));
            $table_information->addCell(self::percentToTwips(60), $cellBothCentered)->addText("Приведена в Приложении Б", array('size' => 10), array('align' => 'both'));
        }

        $section = $phpWord->addSection();
        $table_information_short = $section->addTable($styleTableInfo);

        $table_information_short->addRow();
        $table_information_short->addCell(4540, ['valign' => 'center'])
            ->addText('Основание для проведения исследований и испытаний', $FontStyle, $paragraphStyleTableInfo);

        if (
            $protocolInformation['protocol_type'] !== '55' && $protocolInformation['protocol_type'] !== '56'
            && $protocolInformation['protocol_type'] !== '57' && $protocolInformation['protocol_type'] !== '58'
            && $protocolInformation['protocol_type'] !== '70' && $protocolInformation['protocol_type'] !== '71' && $protocolInformation['protocol_type'] !== '73'
        ) {
            $table_information_short->addCell(5460, ['valign' => 'center'])
                ->addText($protocolInformation['nDogovor'], $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(600, ['valign' => 'center'])
                ->addText($protocolInformation['A'], $FontStyle, $paragraphStyleTableInfo);
        } else {
            $table_information_short->addCell(6060, ['valign' => 'center', 'gridSpan' => 2])
                ->addText($protocolInformation['nDogovor'], $FontStyle, $paragraphStyleTableInfo);
        }

        $table_information_short->addRow();
        if (
            $protocolInformation['protocol_type'] !== '55' && $protocolInformation['protocol_type'] !== '56'
            && $protocolInformation['protocol_type'] !== '57'  && $protocolInformation['protocol_type'] !== '58'
            && $protocolInformation['protocol_type'] !== '70' && $protocolInformation['protocol_type'] !== '71' && $protocolInformation['protocol_type'] !== '73'
        ) {
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Заказчик', $FontStyle, $paragraphStyleTableInfo);
        } else {
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Заказчик*', $FontStyle, $paragraphStyleTableInfo);
        }
        $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText($protocolInformation['nZakazchik'], $FontStyle, $paragraphStyleTableInfo);

        if (
            $protocolInformation['protocol_type'] !== '55' && $protocolInformation['protocol_type'] !== '56'
            && $protocolInformation['protocol_type'] !== '57'  && $protocolInformation['protocol_type'] !== '58'
            && $protocolInformation['protocol_type'] !== '70'
        ) {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Адрес Заказчика юридический/фактический*', $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText($protocolInformation['aZakazchik'], $FontStyle, $paragraphStyleTableInfo);
        }

        $table_information_short->addRow();
        if (
            $protocolInformation['protocol_type'] !== '55' && $protocolInformation['protocol_type'] !== '56'
            && $protocolInformation['protocol_type'] !== '57'  && $protocolInformation['protocol_type'] !== '58'
            && $protocolInformation['protocol_type'] !== '70' && $protocolInformation['protocol_type'] !== '71' && $protocolInformation['protocol_type'] !== '73'
        ) {
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('ИНН/ОГРН', $FontStyle, $paragraphStyleTableInfo);
        } else {
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('ИНН/ОГРН Заказчика*', $FontStyle, $paragraphStyleTableInfo);
        }
        $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['innZakazchik']}/{$protocolInformation['ogrnZakazchik']}", $FontStyle, $paragraphStyleTableInfo);

        if (
            $protocolInformation['protocol_type'] !== '55' && $protocolInformation['protocol_type'] !== '56'
            && $protocolInformation['protocol_type'] !== '57' && $protocolInformation['protocol_type'] !== '58'
            && $protocolInformation['protocol_type'] !== '70' && $protocolInformation['protocol_type'] !== '71' && $protocolInformation['protocol_type'] !== '73'
            && $protocolInformation['protocol_type'] !== '72'
        ) {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Дата поступления пробы (№ регистрации в ИЦ)', $FontStyle, $paragraphStyleTableInfo);
            if(!empty($protocolInformation['dProbe2']))
                $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['dProbe2']}", $FontStyle, $paragraphStyleTableInfo);
            else $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['dProbe']} ({$protocolInformation['nProbe_reg']})", $FontStyle, $paragraphStyleTableInfo);
            //$table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['dProbe']} ({$protocolInformation['nProbe_reg']})", $FontStyle, $paragraphStyleTableInfo);
        } elseif ($protocolInformation['protocol_type'] === '56') {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Дата поступления пробы', $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['dProbe']}", $FontStyle, $paragraphStyleTableInfo);
        } elseif ($protocolInformation['protocol_type'] === '73') {
            // дата поступления = дата отбора проб + 1 день
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Дата поступления пробы', $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['dateArrivalProbe']}", $FontStyle, $paragraphStyleTableInfo);
        } elseif ($protocolInformation['protocol_type'] === '58' || $protocolInformation['protocol_type'] === '70' || $protocolInformation['protocol_type'] === '71') {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Дата поступления пробы', $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['dateOtborProbe']}", $FontStyle, $paragraphStyleTableInfo);
        }

        if (
            $protocolInformation['protocol_type'] !== '55' && $protocolInformation['protocol_type'] !== '56'
            && $protocolInformation['protocol_type'] !== '57' && $protocolInformation['protocol_type'] !== '58'
            && $protocolInformation['protocol_type'] !== '70' && $protocolInformation['protocol_type'] !== '71' && $protocolInformation['protocol_type'] !== '73'
            && $protocolInformation['protocol_type'] !== '72'
        ) {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Место отбора и дата отбора' . ($protocolInformation['clientTaken'] ? '*' : ''), $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['mestoSboraProbe']}", $FontStyle, $paragraphStyleTableInfo);
        } elseif ($protocolInformation['protocol_type'] === '57' || $protocolInformation['protocol_type'] === '58') {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Место и дата отбора' . ($protocolInformation['clientTaken'] ? '*' : ''), $FontStyle, $paragraphStyleTableInfo);
            //$this->pre($protocolInformation['mestoSboraProbe2']);
            $protocolInformation['mestoSboraProbe2'] = str_replace("\n", "\n<w:br/>", $protocolInformation['mestoSboraProbe2']);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['mestoSboraProbe2']}", $FontStyle, $paragraphStyleTableInfo);
        } elseif ($protocolInformation['protocol_type'] === '70' || $protocolInformation['protocol_type'] === '71' || $protocolInformation['protocol_type'] === '73') {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Место и дата отбора' . ($protocolInformation['clientTaken'] ? '*' : ''), $FontStyle, $paragraphStyleTableInfo);
            //$this->pre($protocolInformation['mestoSboraProbe2']);
            $protocolInformation['mestoSboraProbe2'] = str_replace("\n", "\n<w:br/>", $protocolInformation['mestoSboraProbe2']);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['mestoSboraProbe2']}", $FontStyle, $paragraphStyleTableInfo);
        } else {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Место и дата отбора' . ($protocolInformation['clientTaken'] ? '*' : ''), $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText('Промзона, ул. Монтажников 11.' . "\n<w:br/>" . 'Блоки левых колец обделки AL, BL, CL, DL, EL, FL, KL' . "\n<w:br/>" . 'Блоки правых колец обделки AR, BR, CR, DR, ER, FR, KR ...', $FontStyle, $paragraphStyleTableInfo);
        }

        if ($protocolInformation['career']) {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Наименование карьера*', $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['career']}", $FontStyle, $paragraphStyleTableInfo);
        }

        if (!empty($protocolInformation['oStroit'])) {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Объект строительства*', $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['oStroit']}", $FontStyle, $paragraphStyleTableInfo);
        }

        if (
            $protocolInformation['protocol_type'] !== '55' && $protocolInformation['protocol_type'] !== '56'
            && $protocolInformation['protocol_type'] !== '57' && $protocolInformation['protocol_type'] !== '58'
            && $protocolInformation['protocol_type'] !== '70' && $protocolInformation['protocol_type'] !== '71' && $protocolInformation['protocol_type'] !== '73'
        ) {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Объект испытаний, маркировка заказчика* (Шифр пробы в ИЦ)', $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['oIspit']}. {$protocolInformation['Description']}", $FontStyle, $paragraphStyleTableInfo);
        } else {
            if ($protocolInformation['protocol_type'] == '55') {
                $table_information_short->addRow();
                $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Объект испытаний, маркировка заказчика* (Шифр пробы в ИЦ)', $FontStyle, $paragraphStyleTableInfo);
                $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText('БСТ В45 П4 F(1)200 W12 ГОСТ 7473-2010.' . "\n<w:br/>" . 'БСТ В45 П3 F(1)200 W12 ГОСТ 7473-2010.' . "\n<w:br/>" . 'Производитель: ООО «БЕТОТЕК БЕТОН».' . "\n<w:br/>" . 'Документ о качестве бетонной смеси №... от ...', $FontStyle, $paragraphStyleTableInfo);
            } elseif ($protocolInformation['protocol_type'] == '57' || $protocolInformation['protocol_type'] == '70' || $protocolInformation['protocol_type'] == '71' || $protocolInformation['protocol_type'] == '73') {
                $protocolInformation['Description2'] = str_replace("\n", "\n<w:br/>", $protocolInformation['Description2']);
                $table_information_short->addRow();
                $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Объект испытаний, маркировка заказчика*', $FontStyle, $paragraphStyleTableInfo);
                $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText($protocolInformation['Description2'], $FontStyle, $paragraphStyleTableInfo);
            } elseif ($protocolInformation['protocol_type'] == '58') {
                $protocolInformation['Description2'] = str_replace("\n", "\n<w:br/>", $protocolInformation['Description2']);
                $table_information_short->addRow();
                $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Информация об объекте испытаний', $FontStyle, $paragraphStyleTableInfo);
                $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText($protocolInformation['Description2'], $FontStyle, $paragraphStyleTableInfo);
            } elseif ($protocolInformation['protocol_type'] == '70') {
                $desc = $protocolInformation['Description2'];

                // 1) нормализуем переносы строк
                $desc = str_replace(["\r\n", "\r"], "\n<w:br/>", $desc);

                // 2) вставляем перенос перед "№" (если перед ним НЕ начало строки и НЕ \n)
                //    + съедаем пробелы перед №
                $desc = preg_replace('/(?<!^)(?<!\n)[\h\x{00A0}]*№/u', "\n<w:br/>№", $desc);

                // 3) конвертация переносов в Word-брейки
                $desc = str_replace("\n", "\n<w:br/>", $desc);

                $table_information_short->addRow();
                $table_information_short->addCell(4540, ['valign' => 'center'])
                    ->addText('Объект испытаний, маркировка заказчика* (Шифр пробы в ИЦ)', $FontStyle, $paragraphStyleTableInfo);
                $table_information_short->addCell(6060, ['valign' => 'center', 'gridSpan' => 2])
                    ->addText($desc, $FontStyle, $paragraphStyleTableInfo);
            } else {
                $table_information_short->addRow();
                $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Объект испытаний, маркировка заказчика* (Шифр пробы в ИЦ)', $FontStyle, $paragraphStyleTableInfo);
                $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText('Бетонные образцы-кубы с размером ребра 100 мм в количестве двух штук.' . "\n<w:br/>" . 'Проектный класс бетона по прочности на сжатие – В45.' . "\n<w:br/>" . 'Требуемая прочность бетона на сжатие в проектном возрасте – МПа.' . "\n<w:br/>" . 'Документы о качестве бетонной смеси, партии №....' . "\n<w:br/>" . 'Возраст образцов-кубов – 7/28 суток. Акт отбора проб (образцов) б/н. от ...', $FontStyle, $paragraphStyleTableInfo);
            }
        }

        $table_information_short->addRow();
        $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Дата проведения исследований и испытаний', $FontStyle, $paragraphStyleTableInfo);
        $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("{$protocolInformation['d1Ispit']}{$protocolInformation['d2Ispit']}", $FontStyle, $paragraphStyleTableInfo);

        if (
            $protocolInformation['protocol_type'] !== '55' && $protocolInformation['protocol_type'] !== '56'
            && $protocolInformation['protocol_type'] !== '57' && $protocolInformation['protocol_type'] !== '58'
            && $protocolInformation['protocol_type'] !== '70' && $protocolInformation['protocol_type'] !== '71' && $protocolInformation['protocol_type'] !== '73'
        ) {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Адрес места осуществления деятельности', $FontStyle, $paragraphStyleTableInfo);
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("ИЦ ООО \"УралНИИстром\", 454047, РОССИЯ, Челябинская обл, г.о. Челябинский, вн. р-н Металлургический, г. Челябинск, ул. Сталеваров, д 5, строение 5", $FontStyle, $paragraphStyleTableInfo);
        } else {
            $table_information_short->addRow();
            $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Место проведения испытаний', $FontStyle, $paragraphStyleTableInfo);
            if ($protocolInformation['protocol_type'] === '57') {
                $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText($protocolInformation['osk_1_place'] ?? 'г. Челябинск, Промзона, ул. Монтажников 11.', $FontStyle, $paragraphStyleTableInfo);
            } else {
                $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("г. Челябинск, ул. Сталеваров 5, корпус 5", $FontStyle, $paragraphStyleTableInfo);
            }
        }

        $table_information_short->addRow();
        $table_information_short->addCell(4540, array('valign' => 'center'))->addText('Результаты исследований и испытаний', $FontStyle, $paragraphStyleTableInfo);
        if (!empty($tableAllZern)) {
            $countShort = !empty($tableAllResult) ? count($tableAllResult) : 0;
            if ($countShort === 1) {
                $text = "Приведены в таблице 1";
            } elseif ($countShort === 2) {
                $text = "Приведены в таблице(ах) 1, 2";
            } else {
                $text = "Приведены в таблице(ах) 1-" . ($countShort);
            }
            $table_information_short
                ->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))
                ->addText($text, $FontStyle, $paragraphStyleTableInfo);
        } else {
            $table_information_short->addCell(6060, array('valign' => 'center', 'gridSpan' => 2))->addText("Приведены в таблице 1", $FontStyle, $paragraphStyleTableInfo);
        }

        $strCountTable = "таблице(ах) {$protocolInformation['numTabStr']}";
        $template->setValue('countTable', $strCountTable);
        $template->setComplexBlock('table_info', $table_information);
        $template->setComplexBlock('table_info_short', $table_information_short);
        if (isset($protocolInformation['verify_arr']) && is_array($protocolInformation['verify_arr'])) {
            $protocolInformation['verify_arr'] = implode(', ', array_map(
                static fn($value) => is_array($value)
                    ? json_encode($value, JSON_UNESCAPED_UNICODE)
                    : (string)$value,
                $protocolInformation['verify_arr']
            ));
        }

        $template->setValues($protocolInformation);
        //		$template->setComplexBlock('tableVeryfy', $table_verify);
        if (in_array($protocolInformation['protocol_type'], [33, 55, 56, 57, 58, 70, 71, 73])) {
            $verifyStr = rtrim($verifyStr, "\n<w:br/>");
            if (!empty($createProtocolUserStr)) {
                $verifyStr .= "\n<w:br/>" . $createProtocolUserStr;
            }

            $template->setValue('WorkPosNew', $verifyStr);
        } elseif ($protocolInformation['protocol_type'] == 1 || $protocolInformation['protocol_type'] == 44) {
            $template->cloneRowAndSetValues('WorkPos', $varify);
        }
        if (in_array($protocolInformation['protocol_type'], [0, 43])) {
            //$createNormProtocolUser = 'Нормоконтроль:' .  "\n<w:br/>". 'Специалист по качеству ООО «УралНИИстром»_____________________ Е.Э. Апанович';
            $template->setValue('norm_protocol', $createNormProtocolUserStr);
        }
        $protocolInformation['resTables'] = "приведены в таблице(ах) {$protocolInformation['numTabStr']}";
        $template->setValues($protocolInformation);

        $template->saveAs($pathDocCurdate);

        $templateTmp = new \PhpOffice\PhpWord\TemplateProcessor($pathDocCurdate);

        $templateTmp->saveAs($forSign);

        if (!empty($protocolInformation['number']) && is_numeric($protocolInformation['number'])) {

            $qrPath = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive/{$protocolInformation['tz_id']}{$protocolInformation['protocolYear']}/{$protocolInformation['id']}/qrNEW.png";

            QRcode::png("http://niistrom.pro/check/?NUMP=" . $protocolInformation['number'] . "&DATE=" . date('d.m.Y', strtotime($protocolInformation['dProtocol'])), $qrPath);

            $this->addQrCode($qrPath, $pathDocCurdate);
        }



        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $nameProtocol . '".docx"');
        readfile($pathDocCurdate);

        //        $this->generateProtocol();
    }

    /**
     * Формирование таблицы phpword для КП
     * @param $info
     * @param $arrGost
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function createCommercialOfferDocument($info, $arrGost, $dealId, $dealInfo)
    {
        $ndsRate = $this->getNdsPercent($dealInfo);
        $ndsRateMultiplier = $ndsRate / 100;
        $ndsMultiplier = 1 + $ndsRateMultiplier;
        $result = [];
        //		$arrGost = $this->normalizeGostNumericRows($arrGost);
        //        foreach ($arrGost as $key => $val) {
        //			$result[$val['material_id']]['material_name'] = $val['material_name'];
        //			$result[$val['material_id']]['gosts'][] = [
        //				'method_name' => $val['method_name'],
        //				'gost_name' => $val['gost_name'],
        //				'price' => $val['price_numeric'],
        //				'tech_condition' => $val['tech_condition'],
        //				'sum' => $val['sum_numeric'],
        //				'amount' => $val['amount'],
        //			];
        //		}
        //
        $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/CommercialOffer.docx';

        $type = 'kp';

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $template = new \PhpOffice\PhpWord\TemplateProcessor($template_doc);
        //
        //		$styleTable = array('borderSize' => 3, 'borderColor' => '000000');
        //		$cellRowSpan = array('vMerge' => 'restart', 'valign' => 'center');
        //		$cellRowContinue = array('vMerge' => 'continue');
        //		$cellColSpan2 = array('gridSpan' => 2, 'valign' => 'center');
        //		$cellColSpan3 = array('gridSpan' => 3, 'valign' => 'center');
        //		$cellColSpan4 = array('gridSpan' => 4, 'valign' => 'center');
        //		$cellColSpan6 = array('gridSpan' => 6, 'valign' => 'center');
        //
        //		$cellHCentered = array('align' => 'center');
        //		$cellVCentered = array('valign' => 'center');
        //
        //		$section = $phpWord->addSection();
        //		$table = $section->addTable($styleTable);
        //		$table->addRow(null, array('tblHeader' => true));
        //		$table->addCell(2000, $cellRowSpan)->addText('Наименование объекта испытаний', array('bold' => false), $cellHCentered);
        //		$table->addCell(500, $cellRowSpan)->addText('Кол-во испытаний', array('bold' => false), $cellHCentered);
        //		$table->addCell(3000, $cellRowSpan)->addText('Определяемые характеристики', array('bold' => false), $cellHCentered);
        //		$table->addCell(2000, $cellRowSpan)->addText('Нормативный документ на метод испытаний', array('bold' => false), $cellHCentered);
        //		$table->addCell(1480, $cellRowSpan)->addText('Стоимость испытания, руб.', array('bold' => false), $cellHCentered);
        //		$table->addCell(1480, $cellRowSpan)->addText('Общая стоимость, руб.', array('bold' => false), $cellHCentered);
        //		$i = 1;
        //		$sumTotal = 0;
        //		foreach ($result as $itemMater) {
        //			foreach ($itemMater['gosts'] as $k => $value) {
        //				$table->addRow();
        //				if ($k == 0) {
        //					$table->addCell(null, $cellRowSpan)->addText($itemMater['material_name'], array('size' => 11), $cellHCentered);
        //				} else {
        //					$table->addCell(null, $cellRowContinue);
        //				}
        //				$table->addCell()->addText($value['amount'], array('size' => 11), $cellHCentered);
        //				$table->addCell()->addText($value['method_name'], array('size' => 11), $cellHCentered);
        //				$table->addCell()->addText($value['gost_name'], array('size' => 11), $cellHCentered);
        //				$table->addCell()->addText($value['price'], array('size' => 11), $cellHCentered);
        //				$table->addCell()->addText($value['sum'], array('size' => 11), $cellHCentered);
        //			}
        //		}

        //        $this->pre($arrGost, true);

        //        $this->pre($arrGost);


        $arrGost = $this->normalizeGostNumericRows($arrGost);
        foreach ($arrGost as $key => $val) {
            if ($dealInfo['group_type'] == 1 || !$dealInfo['group_type']) {
                $result[$val['material_id']]['material_name'] = $val['material_name'];
                $result[$val['material_id']]['material_id'] = $val['material_id'];
                $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];

                if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['material_id']]['gosts'] ?? [])) {
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 2) {
                $result[$val['name_for_protocol']]['material_name'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol']]['material_id'] = $val['material_id'];
                $result[$val['name_for_protocol']]['nfp'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol']]['is_only_name_for_protocol'] = 1;

                if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['name_for_protocol']]['gosts'] ?? [])) {
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['name_for_protocol']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 3) {
                $result[$val['name_for_protocol'] . $val['material_id']]['material_name'] = $val['material_name'] . " ({$val['name_for_protocol']})";
                $result[$val['name_for_protocol'] . $val['material_id']]['material_id'] = $val['material_id'];
                $result[$val['name_for_protocol'] . $val['material_id']]['nfp'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = 1;

                if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['name_for_protocol'] . $val['material_id']]['gosts'] ?? [])) {
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 4) {
                if (!$val['group_id']) {
                    $result[$val['material_id']]['material_name'] = $val['material_name'];
                    $result[$val['material_id']]['material_id'] = $val['material_id'];
                    $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['material_id']]['gosts'] ?? [])) {
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                } else {
                    $result[$val['group_id']]['material_name'] = $val['material_name']; //  . " ({$val['group']})"
                    $result[$val['group_id']]['material_id'] = $val['material_id'];
                    $result[$val['group_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['group_id']]['group'] = $val['group_id'];
                    $result[$val['group_id']]['group_name'] = $val['group'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['group_id']]['gosts'] ?? [])) {
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['group_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                }
            } else {
                if (!$val['group_id']) {
                    $result[$val['name_for_protocol'] . $val['material_id']]['material_name'] = $val['material_name'] . ($val['name_for_protocol'] ? " ({$val['name_for_protocol']})" : "");
                    $result[$val['name_for_protocol'] . $val['material_id']]['material_id'] = $val['material_id'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = 1;

                    if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['name_for_protocol'] . $val['material_id']]['gosts'] ?? [])) {
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                } else {
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['material_name'] = $val['material_name'] . ($val['name_for_protocol'] ? " ({$val['name_for_protocol']})" : ""); //  . " ({$val['group']})"
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['material_id'] = $val['material_id'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['group'] = $val['group_id'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['group_name'] = $val['group'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'] ?? [])) {
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                }
            }
        }


        $styleTable = array('borderSize' => 3, 'cellMarginLeft' => 0, 'cellMarginRight' => 0, 'borderColor' => '000000', 'leftFromText' => 0, 'rightFromText' => 0, 'bottomFromText' => 0);
        $cellRowSpan = array('vMerge' => 'restart', 'valign' => 'center');

        //        $styleTable = array('alignment' => 'center', 'borderSize' => 5, 'borderColor' => '000000');
        //        $styleTable1 = array('alignment' => 'center', 'borderSize' => 5, 'borderColor' => '000000', 'width' => '100%', 'ident' => 0);
        //        $cellRowSpan = array('vMerge' => 'continue', 'valign' => 'center');
        $cellRowContinue = array('vMerge' => 'continue');
        $cellColSpan2 = array('gridSpan' => 2, 'valign' => 'center');
        $cellColSpan3 = array('gridSpan' => 3, 'valign' => 'center');
        $cellColSpan4 = array('gridSpan' => 4, 'valign' => 'center');
        $cellColSpan6 = array('gridSpan' => 6, 'valign' => 'center');
        $cellColSpan9 = array('gridSpan' => 9, 'valign' => 'center');
        $cellColSpan8 = array('gridSpan' => 7, 'valign' => 'center');

        $cellHCentered = array('align' => 'center');
        $cellVCentered = array('valign' => 'center');
        $cellHRight = array('align' => 'right', 'valign' => 'center');
        $cellHLeft = array('align' => 'left');

        $width = 9250;
        $width1 = '100%';

        if ($info['nds']) {
            $count = 6;
            $spanCount = 6;
        } else {
            $count = 5;
            $spanCount = 5;
        }

        $section = $phpWord->addSection();

        $table = $section->addTable($styleTable);
        $table->addRow(null, array('tblHeader' => true));
        //        $table->addCell($columnWidth, $cellRowSpan)->addText('Наименование объекта испытаний (пробы/образца)', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(4.74), $cellRowSpan)->addText('Определяемые характеристики', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(2.5), $cellRowSpan)->addText('НД на метод испытания', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(2.61), $cellRowSpan)->addText('НД на требования к объекту испытаний', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(1.89), $cellRowSpan)->addText('Цена за пробу (образец), руб.', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        if ($info['nds']) {
            $table->addCell(self::centimeterSizeToTwips(2), $cellRowSpan)->addText(($ndsRate > 0 ? 'Цена за пробу (образец) с НДС (' . $ndsRate . '%), руб.' : 'Цена за пробу (образец) без НДС, руб.'), array('size' => 9, 5, 'bold' => true), $cellHCentered);
        }
        $table->addCell(self::centimeterSizeToTwips(1.55), $cellRowSpan)->addText('Количество проб (образцов), шт.', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $lastCellText = 'Стоимость за испытание';
        if ($info['nds']) {
            $lastCellText .= ($ndsRate > 0 ? ' с учетом НДС (' . $ndsRate . '%)' : '');
        }
        $lastCellText .= ', руб.';

        $table->addCell(self::centimeterSizeToTwips(2.45), $cellRowSpan)->addText($lastCellText, array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $i = 1;
        $sumTotal = 0;
        $mat_id = '';
        $group_id = '';
        $nfp_id = '';

        //			$this->pre($result);
        foreach ($result as $itemMater) {
            $table->addRow(600);
            $table->addCell('auto', $info['nds'] ? $cellColSpan8 : $cellColSpan6)->addText(strtoupper($itemMater['material_name']), array('size' => 10, 5, 'bold' => true), $cellHCentered);

            foreach ($itemMater['gosts'] as $k => $value) {

                $table->addRow();

                $textCell = $table->addCell(self::centimeterSizeToTwips(4.74));
                $this->addTextWithUnicodeIndices($textCell, $value['method_name'], array('size' => 10), $cellHCentered);
                $table->addCell(self::centimeterSizeToTwips(2.5))->addText($value['gost_name'], array('size' => 10), $cellHCentered);
                $table->addCell(self::centimeterSizeToTwips(2.61))->addText($value['tech_condition'], array('size' => 10), $cellHCentered);
                $table->addCell(self::centimeterSizeToTwips(1.89))->addText(number_format((float)$value['price'], 2, ',', ' '), array('size' => 10), $cellHCentered);
                if ($info['nds']) {
                    $table->addCell(self::centimeterSizeToTwips(2))->addText(number_format($value['price'] * $ndsMultiplier, 2, ',', ' '), array('size' => 10), $cellHCentered);
                }
                $table->addCell(self::centimeterSizeToTwips(1.55))->addText($value['amount'], array('size' => 10), $cellHCentered);
                if ($info['nds']) {
                    $table->addCell(self::centimeterSizeToTwips(2.45))->addText(number_format((float)$value['sum'] * $ndsMultiplier, 2, ',', ' '), array('size' => 10), $cellHCentered);
                } else {
                    $table->addCell(self::centimeterSizeToTwips(2.45))->addText(number_format($value['sum'], 2, ',', ' '), array('size' => 10), $cellHCentered);
                }
            }
        }

        $table->addRow(100);
        $table->addCell('auto', array('gridSpan' => $spanCount + 1, 'valign' => 'center', 'borderLeftSize' => 0, 'borderRightSize' => 0, 'borderBottomSize' => 0, 'borderColor' => 'FFFFFF'))->addText('', array('size' => 10), $cellHRight);

        if ($info['nds'] || $dealInfo['DISCOUNT']) {
            $table->addRow();
            $table->addCell('auto', array('gridSpan' => $spanCount, 'valign' => 'center', 'borderSize' => 0, 'borderColor' => 'FFFFFF'))->addText('Итого:', array('size' => 10), $cellHRight);
            $table->addCell('auto', array('valign' => 'center', 'borderSize' => 0, 'borderColor' => 'FFFFFF'))->addText(number_format((float)$dealInfo['PRICE_FL'], 2, ',', ' '), array('size' => 10), $cellHRight);
        }
        if ($dealInfo['DISCOUNT']) {
            $table->addRow();
            $table->addCell('auto', array('gridSpan' => $spanCount, 'valign' => 'center', 'borderSize' => 0, 'borderColor' => 'FFFFFF'))->addText("Итого с учетом скидки {$dealInfo['DISCOUNT']} %:", array('size' => 10), $cellHRight);
            $table->addCell('auto', array('valign' => 'center', 'borderSize' => 0, 'borderColor' => 'FFFFFF'))->addText(number_format((float)($dealInfo['price_discount'] ?? 0), 2, ',', ' '), array('size' => 10), $cellHRight);
        }
        if ($info['nds']) {
            $table->addRow();

            $ndsPercent = $ndsRate . '%';
            $ndsValue = $dealInfo['price_discount'] * $ndsRateMultiplier;

            $table->addCell('auto', array('gridSpan' => $spanCount, 'valign' => 'center', 'borderSize' => 0, 'borderColor' => 'FFFFFF'))->addText('НДС ' . $ndsPercent . ':', array('size' => 10), $cellHRight);
            $table->addCell('auto', array('valign' => 'center', 'borderSize' => 0, 'borderColor' => 'FFFFFF'))->addText(number_format($ndsValue, 2, ',', ' '), array('size' => 10), $cellHRight);
        }
        $table->addRow();
        $totalText = 'Всего к оплате с';
        if ($info['nds']) {
            $totalText .= ' НДС ' . $ndsRate . '%:';
        }

        if ($info['nds']) {
            $totalAmount = number_format($dealInfo['price_discount'] * $ndsMultiplier, 2, ',', ' ');
        } else {
            $totalAmount = $dealInfo['price_discount'] . ' руб.';
        }

        $table->addCell('auto', array('gridSpan' => $spanCount, 'valign' => 'center', 'borderSize' => 0, 'borderColor' => 'FFFFFF'))->addText($totalText, array('size' => 10, 'bold' => true), $cellHRight);
        $table->addCell('auto', array('valign' => 'center', 'borderSize' => 0, 'borderColor' => 'FFFFFF'))->addText($totalAmount, array('size' => 10, 'bold' => true), $cellHRight);

        $this->generateDocumentWithTable($table, $info, $template_doc, $type);
    }

    /**
     * Формирование таблицы phpword для Приложения к договору
     * @param $info
     * @param $arrGost
     * @throws \NcJoes\OfficeConverter\OfficeConverterException
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function createTechnicalSpecificationDocument($info, $arrGost, $dealId, $dealInfo)
    {
        $ndsRate = $this->getNdsPercent($dealInfo);
        $ndsRateMultiplier = $ndsRate / 100;
        $ndsMultiplier = 1 + $ndsRateMultiplier;

        if($dealInfo['ID'] > 1) {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/TechSpecification_NEW.docx';
        } else {
            $template_doc = $_SERVER["DOCUMENT_ROOT"] . '/TechSpecification.docx';
        }

        // SUDA!!!

        $type = 'tz';
        $result = [];

        $needSequence = false;
        $additionalPx = 2.49;

        //        $this->pre($dealInfo);

        $arrGost = $this->normalizeGostNumericRows($arrGost);
        foreach ($arrGost as $key => $val) {
            if ($dealInfo['group_type'] == 1 || !$dealInfo['group_type']) {
                $result[$val['material_id']]['material_name'] = $val['material_name'];
                $result[$val['material_id']]['material_id'] = $val['material_id'];
                $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];

                if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['material_id']]['gosts'] ?? [])) {
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 2) {
                $result[$val['name_for_protocol']]['material_name'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol']]['material_id'] = $val['material_id'];
                $result[$val['name_for_protocol']]['nfp'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol']]['is_only_name_for_protocol'] = 1;

                if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['name_for_protocol']]['gosts'] ?? [])) {
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['name_for_protocol']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['name_for_protocol']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 3) {
                $result[$val['name_for_protocol'] . $val['material_id']]['material_name'] = $val['material_name'] . " ({$val['name_for_protocol']})";
                $result[$val['name_for_protocol'] . $val['material_id']]['material_id'] = $val['material_id'];
                $result[$val['name_for_protocol'] . $val['material_id']]['nfp'] = $val['name_for_protocol'];
                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = 1;

                if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['name_for_protocol'] . $val['material_id']]['gosts'] ?? [])) {
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                } else {
                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                        'method_name' => $val['method_name'],
                        'gost_name' => $val['gost_name'],
                        'price' => $val['price_numeric'],
                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                        'sum' => $val['sum_numeric'],
                        'amount' => $val['amount'],
                    ];
                }

                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            } else if ($dealInfo['group_type'] == 4) {
                if (!$val['group_id']) {
                    $result[$val['material_id']]['material_name'] = $val['material_name'];
                    $result[$val['material_id']]['material_id'] = $val['material_id'];
                    $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['material_id']]['gosts'] ?? [])) {
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                } else {
                    $result[$val['group_id']]['material_name'] = $val['material_name']; //  . " ({$val['group']})"
                    $result[$val['group_id']]['material_id'] = $val['material_id'];
                    $result[$val['group_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['group_id']]['group'] = $val['group_id'];
                    $result[$val['group_id']]['group_name'] = $val['group'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['group_id']]['gosts'] ?? [])) {
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['group_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                }
            } else {
                if (!$val['group_id']) {
                    $result[$val['name_for_protocol'] . $val['material_id']]['material_name'] = $val['material_name'] . ($val['name_for_protocol'] ? " ({$val['name_for_protocol']})" : "");
                    $result[$val['name_for_protocol'] . $val['material_id']]['material_id'] = $val['material_id'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = 1;

                    if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['name_for_protocol'] . $val['material_id']]['gosts'] ?? [])) {
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                } else {
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['material_name'] = $val['material_name'] . ($val['name_for_protocol'] ? " ({$val['name_for_protocol']})" : ""); //  . " ({$val['group']})"
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['material_id'] = $val['material_id'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['nfp'] = $val['name_for_protocol'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['group'] = $val['group_id'];
                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['group_name'] = $val['group'];

                    if (array_key_exists($val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition'], $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'] ?? [])) {
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['amount'] += $val['amount'];
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']]['sum'] += $val['sum_numeric'];
                    } else {
                        $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price'] . '|' . $val['tech_condition']] = [
                            'method_name' => $val['method_name'],
                            'gost_name' => $val['gost_name'],
                            'price' => $val['price_numeric'],
                            'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
                            'sum' => $val['sum_numeric'],
                            'amount' => $val['amount'],
                        ];
                    }

                    $result[$val['name_for_protocol'] . $val['material_id'] . $val['group_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
                }
            }

            //            if (!empty($val['group_id'])) {
            //                $result[$val['group_id']]['material_name'] = $val['material_name'];
            //                $result[$val['group_id']]['material_id'] = $val['material_id'];
            //                $result[$val['group_id']]['nfp'] = $val['name_for_protocol'];
            //                $result[$val['group_id']]['group'] = $val['group_id'];
            //                $result[$val['group_id']]['group_name'] = $val['group'];
            //
            //                if(array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['group_id']]['gosts'])) {
            //                    $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['amount'] += $val['amount'];
            //                    $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['sum'] += $val['sum_numeric'];
            //                }else {
            //                    $result[$val['group_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
            //                        'method_name' => $val['method_name'],
            //                        'gost_name' => $val['gost_name'],
            //                        'price' => $val['price_numeric'],
            //                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
            //                        'sum' => $val['sum_numeric'],
            //                        'amount' => $val['amount'],
            //                    ];
            //                }
            //
            //                $result[$val['group_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            //            } else if($val['is_only_name_for_protocol'] == 1) {
            //                $result[$val['name_for_protocol'] . $val['material_id']]['material_name'] = $val['material_name'];
            //                $result[$val['name_for_protocol'] . $val['material_id']]['material_id'] = $val['material_id'];
            //                $result[$val['name_for_protocol'] . $val['material_id']]['nfp'] = $val['name_for_protocol'];
            //                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = 1;
            //
            //                if(array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['name_for_protocol'] . $val['material_id']]['gosts'])) {
            //                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['amount'] += $val['amount'];
            //                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['sum'] += $val['sum_numeric'];
            //                }else {
            //                    $result[$val['name_for_protocol'] . $val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
            //                        'method_name' => $val['method_name'],
            //                        'gost_name' => $val['gost_name'],
            //                        'price' => $val['price_numeric'],
            //                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
            //                        'sum' => $val['sum_numeric'],
            //                        'amount' => $val['amount'],
            //                    ];
            //                }
            //
            //                $result[$val['name_for_protocol'] . $val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            //            }
            //            else {
            //                $result[$val['material_id']]['material_name'] = $val['material_name'];
            //                $result[$val['material_id']]['material_id'] = $val['material_id'];
            //                $result[$val['material_id']]['nfp'] = $val['name_for_protocol'];
            //
            //                if(array_key_exists($val['method_id'] . '|' . $val['price'], $result[$val['material_id']]['gosts'])) {
            //                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['amount'] += $val['amount'];
            //                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']]['sum'] += $val['sum_numeric'];
            //                }else {
            //                    $result[$val['material_id']]['gosts'][$val['method_id'] . '|' . $val['price']] = [
            //                        'method_name' => $val['method_name'],
            //                        'gost_name' => $val['gost_name'],
            //                        'price' => $val['price_numeric'],
            //                        'tech_condition' => $val['tech_condition'] ? $val['tech_condition'] : '-',
            //                        'sum' => $val['sum_numeric'],
            //                        'amount' => $val['amount'],
            //                    ];
            //                }
            //
            //                $result[$val['material_id']]['is_only_name_for_protocol'] = $val['is_only_name_for_protocol'];
            //            }
        }
        //		$this->pre($result);
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $template = new \PhpOffice\PhpWord\TemplateProcessor($template_doc);

        $styleTable = array('alignment' => 'center', 'borderSize' => 5, 'borderColor' => '000000', 'width' => '100%');
        $styleTable1 = array('alignment' => 'center', 'borderSize' => 5, 'borderColor' => '000000', 'width' => '100%', 'ident' => 0);
        $cellRowSpan = array('vMerge' => 'restart', 'valign' => 'center');
        $cellRowContinue = array('vMerge' => 'continue');
        $cellColSpan2 = array('gridSpan' => 2, 'valign' => 'center');
        $cellColSpan3 = array('gridSpan' => 3, 'valign' => 'center');
        $cellColSpan4 = array('gridSpan' => 4, 'valign' => 'center');
        $cellColSpan5 = array('gridSpan' => 5, 'valign' => 'center');
        $cellColSpan6 = array('gridSpan' => 6, 'valign' => 'center');
        $cellColSpan9 = array('gridSpan' => 9, 'valign' => 'center');
        $cellColSpan8 = array('gridSpan' => 8, 'valign' => 'center');
        $cellColSpan7 = array('gridSpan' => 7, 'valign' => 'center');

        $cellHCentered = array('align' => 'center');
        $cellHRight = array('align' => 'right', 'valign' => 'center');
        $cellHLeft = array('align' => 'left', 'valign' => 'center');
        $cellVCentered = array('valign' => 'center');

        $width = 10150;
        $width1 = '100%';

        $section = $phpWord->addSection();

        if ($info['nds']) {
            $count = 7;
            $spanCount = 6;
        } else {
            $count = 6;
            $spanCount = 5;
        }

        if (!$needSequence) {
            $count--;
            $spanCount--;
            $cellColSpan7['gridSpan'] -= 1;
            $cellColSpan8['gridSpan'] -= 1;
            $additionalPx += 2.25;
        }

        $columnWidth = $width / $count;
        $mat_id = '';
        $nfp_id = '';
        $group_id = '';

        //        $this->pre($dealID);

        $table = $section->addTable($styleTable);
        $table->addRow(null, array('tblHeader' => true));
        //        $table->addCell($width / $count, $cellRowSpan)->addText('Наименование объекта испытаний (пробы/образца)', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips($additionalPx), $cellRowSpan)->addText('Определяемые характеристики*', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        if ($needSequence) {
            $table->addCell(self::centimeterSizeToTwips(2.25), $cellRowSpan)->addText('Очередность выдачи протоколов', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        }
        $table->addCell(self::centimeterSizeToTwips(4), $cellRowSpan)->addText('Нормативный документ на метод испытания*', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(1.25), $cellRowSpan)->addText('Количество проб (образцов), шт.*', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $table->addCell(self::centimeterSizeToTwips(2.50), $cellRowSpan)->addText('Цена за пробу (образец, партию), руб.', array('size' => 9, 5, 'bold' => true), $cellHCentered);
        if ($info['nds']) {
            $table->addCell(self::centimeterSizeToTwips(2.25), $cellRowSpan)->addText(($ndsRate > 0 ? 'Стоимость за пробу (образец, партию) с НДС (' . $ndsRate . '%), руб.' : 'Стоимость за пробу (образец, партию) без НДС, руб.'), array('size' => 9, 5, 'bold' => true), $cellHCentered);
        }

        $costText = 'Стоимость за испытание';
        if ($info['nds']) {
            $costText .= ' с учетом НДС (' . $ndsRate . '%)';
        }
        $costText .= ', руб.';

        $table->addCell(self::centimeterSizeToTwips(2.5), $cellRowSpan)->addText($costText, array('size' => 9, 5, 'bold' => true), $cellHCentered);
        $i = 1;
        $sumTotal = 0;
        //		$this->pre($result);
        foreach ($result as $itemMater) {
            //			if ($itemMater['group']) {
            //				if ($group_id != $itemMater['group']) {
            //					if ($itemMater['is_only_name_for_protocol'] == 1) {
            //						$obj = $itemMater['nfp'];
            //					} else {
            //                        if($itemMater['nfp']) {
            //                            $obj = $itemMater['material_name'] . " ({$itemMater['nfp']})";
            //                        }else {
            //                            $obj = $itemMater['material_name'] . " ({$itemMater['nfp']})";
            //                        }
            //					}
            //					$table->addRow(600);
            //					$table->addCell($columnWidth, $info['nds'] ? $cellColSpan8 : $cellColSpan7)->addText(strtoupper($obj), array('size' => 10, 5, 'bold' => true), $cellHCentered);
            //					$group_id = $itemMater['group'];
            //				}
            //			} else if($itemMater['nfp']) {
            //                if ($nfp_id != $itemMater['nfp']) {
            //                    if ($itemMater['is_only_name_for_protocol'] == 1) {
            //                        $obj = $itemMater['nfp'];
            //                    } else {
            //                        if($itemMater['nfp']) {
            //                            $obj = $itemMater['material_name'] . " ({$itemMater['nfp']})";
            //                        }else {
            //                            $obj = $itemMater['material_name'] . " ({$itemMater['nfp']})";
            //                        }
            //                    }
            //                    $table->addRow(600);
            //                    $table->addCell($columnWidth, $info['nds'] ? $cellColSpan8 : $cellColSpan7)->addText(strtoupper($obj), array('size' => 10, 5, 'bold' => true), $cellHCentered);
            //                    $nfp_id = $itemMater['nfp'];
            //                }
            //            }
            //            else {
            //
            //				if ($mat_id != $itemMater['material_id']) {
            //					if ($itemMater['is_only_name_for_protocol'] == 1) {
            //						$obj = $itemMater['nfp'];
            //					} else {
            //                        if($itemMater['nfp']) {
            //                            $obj = $itemMater['material_name'] . " ({$itemMater['nfp']})";
            //                        }else {
            //                            $obj = $itemMater['material_name'] . " ({$itemMater['nfp']})";
            //                        }
            //					}
            //					$table->addRow(600);
            //					$table->addCell($columnWidth, $info['nds'] ? $cellColSpan8 : $cellColSpan7)->addText(strtoupper($obj), array('size' => 10, 5, 'bold' => true), $cellHCentered);
            //					$mat_id = $itemMater['material_id'];
            //				}
            //			}

            //            if ($itemMater['group']) {
            //                if ($group_id != $itemMater['group']) {
            //                    if ($itemMater['is_only_name_for_protocol'] == 1) {
            //                        $obj = $itemMater['nfp'];
            //                    } else {
            //                        $obj = $itemMater['material_name'];
            //                    }
            //                    $table->addRow(600);
            //                    $table->addCell('auto', $info['nds'] ? $cellColSpan8 : $cellColSpan6)->addText(strtoupper($obj), array('size' => 10, 5, 'bold' => true), $cellHCentered);
            //                    $group_id = $itemMater['group'];
            //                }
            //            } else if($itemMater['is_only_name_for_protocol'] == 1) {
            //                $obj = $itemMater['material_name'];
            //
            //                $table->addRow(600);
            //                $table->addCell('auto', $info['nds'] ? $cellColSpan8 : $cellColSpan6)->addText(strtoupper($obj), array('size' => 10, 5, 'bold' => true), $cellHCentered);
            //                $nfp_id = $itemMater['nfp'];
            //            }
            //            else {
            //                if ($mat_id != $itemMater['material_id']) {
            //                    if ($itemMater['is_only_name_for_protocol'] == 1) {
            //                        $obj = $itemMater['nfp'];
            //                    } else {
            //                        $obj = $itemMater['material_name'];
            //                    }
            //                    $table->addRow(600);
            //                    $table->addCell('auto', $info['nds'] ? $cellColSpan8 : $cellColSpan6)->addText(strtoupper($obj), array('size' => 10, 5, 'bold' => true), $cellHCentered);
            //                    $mat_id = $itemMater['material_id'];
            //                }
            //            }

            $table->addRow(600);
            $table->addCell('auto', $info['nds'] ? $cellColSpan7 : $cellColSpan5)->addText(strtoupper($itemMater['material_name']), array('size' => 10, 5, 'bold' => true), $cellHCentered);

            foreach ($itemMater['gosts'] as $k => $value) {
                $table->addRow();

                $textCell = $table->addCell(self::centimeterSizeToTwips($additionalPx));
                $this->addTextWithUnicodeIndices($textCell, $value['method_name'], array('size' => 10), $cellHCentered);
                if ($needSequence) {
                    $table->addCell(self::centimeterSizeToTwips(2.25))->addText($value['sequence'], array('size' => 10), $cellHCentered);
                }
                $table->addCell(self::centimeterSizeToTwips(3))->addText($value['gost_name'], array('size' => 10), $cellHCentered);
                $table->addCell(self::centimeterSizeToTwips(1.25))->addText($value['amount'], array('size' => 10), $cellHCentered);
                $table->addCell(self::centimeterSizeToTwips(2.25))->addText(number_format((float)$value['price'], 2, ',', ' '), array('size' => 10), $cellHCentered);
                if ($info['nds']) {
                    $priceWithNds = (float)$value['price'] * $ndsMultiplier;
                    $table->addCell(self::centimeterSizeToTwips(2.25))->addText(number_format($priceWithNds, 2, ',', ' '), array('size' => 10), $cellHCentered);
                }

                if ($info['nds']) {
                    $sumWithNds = (float)$value['sum'] * $ndsMultiplier;
                } else {
                    $sumWithNds = $value['sum'];
                }

                $table->addCell(self::centimeterSizeToTwips(3.5))->addText(number_format($sumWithNds, 2, ',', ' '), array('size' => 10), $cellHCentered);
            }
        }

        if ($info['nds'] || $dealInfo['DISCOUNT']) {
            $table->addRow();
            $table->addCell('auto', array('gridSpan' => $spanCount, 'valign' => 'center'))->addText('Стоимость услуг (работ)', array('size' => 10), $cellHRight);
            $table->addCell('auto', array('valign' => 'center'))->addText(number_format((float)$dealInfo['PRICE_FL'], 2, ',', ' '), array('size' => 10), $cellHRight);
        }
        if ($dealInfo['DISCOUNT']) {
            $table->addRow();
            $table->addCell('auto', array('gridSpan' => $spanCount, 'valign' => 'center'))->addText("Стоимость услуг (работ) с учетом скидки {$dealInfo['DISCOUNT']} %", array('size' => 10), $cellHRight);
            $table->addCell('auto', array('valign' => 'center'))->addText(number_format((float)($dealInfo['price_discount'] ?? 0), 2, ',', ' '), array('size' => 10), $cellHRight);
        }
        if ($info['nds']) {
            $table->addRow();

            $ndsPercent = $ndsRate . '%';
            $ndsAmount = $dealInfo['price_discount'] * $ndsRateMultiplier;

            $table->addCell('auto', array('gridSpan' => $spanCount, 'valign' => 'center'))->addText('Сумма НДС (' . $ndsPercent . ')', array('size' => 10), $cellHRight);
            $table->addCell('auto', array('valign' => 'center'))->addText(number_format($ndsAmount, 2, ',', ' '), array('size' => 10), $cellHRight);
        }

        $table->addRow();

        $totalText = 'Итоговая стоимость услуг(работ)';
        if ($info['nds']) {
            $totalText .= ' с учетом НДС (' . $ndsRate . '%)';
            $totalAmount = number_format($dealInfo['price_discount'] * $ndsMultiplier, 2, ',', ' ');
        } else {
            $totalAmount = $dealInfo['price_discount'] . ' руб.';
        }

        $table->addCell('auto', array('gridSpan' => $spanCount, 'valign' => 'center'))->addText($totalText, array('size' => 10, 'bold' => true), $cellHRight);
        $table->addCell('auto', array('valign' => 'center'))->addText($totalAmount, array('size' => 10, 'bold' => true), $cellHRight);

        $table->addRow();
        $table->addCell('auto', array('gridSpan' => $spanCount + 1, 'valign' => 'center'))->addText('* - для заполнения Заказчиком', array('size' => 10), $cellHLeft);

        $this->generateDocumentWithTable($table, $info, $template_doc, $type);
    }

    /**
     * @param $table
     * @param $info
     * @param $templateDoc
     * @throws \NcJoes\OfficeConverter\OfficeConverterException
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function generateDocumentWithTable($table, $info, $templateDoc, $type, $priceTable = null)
    {
        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $template = new \PhpOffice\PhpWord\TemplateProcessor($templateDoc);

        if ($type == 'dog') {
            $info['curDateEn'] = str_replace("СО", "SO", $info['curDateEn']);
        }
        $interimPath = "interim_archive_{$type}/" . $info['id'] . "/" . $info['curDateEn'] . ".docx";
        $interimPathPDF = "interim_archive_{$type}/" . $info['id'] . "/" . $info['curDateEn'] . ".PDF";
        $outputFile = $info['curDate'] . ".pdf";
        $outputPath = "archive_{$type}/" . $info['id'] . "/";



        $fullPathDocx = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $interimPath;
        $fullPathPDF = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $outputPath;

        $file = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $interimPath;
        $filePDF = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $interimPathPDF;

        $newDirectory = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/interim_archive_{$type}/" . $info['id'];

        if (!is_dir($newDirectory)) {
            mkdir($newDirectory, 0777, true);
        }

        $template->setValues($info);

        $template->setComplexBlock('table', $table);
        if (is_array($priceTable)) {
            // В шаблоне счета-оферты есть два макроса ${price_t}.
            // Для каждого макроса создаём блок шириной, рассчитанной по этому шаблону.
            $template->setComplexBlock('price_t', $this->createPriceSummaryTable($priceTable, $templateDoc));
            $template->setComplexBlock('price_t', $this->createPriceSummaryTable($priceTable, $templateDoc));
        } elseif ($priceTable instanceof Table) {
            $template->setComplexBlock('price_t', $priceTable);
            $template->setComplexBlock('price_t', $priceTable);
        }

        $template->saveAs($file);

        // Обрабатываем весь DOCX, включая значения из шаблона и сложных таблиц.
        $this->normalizeUnicodeIndicesInDocx($file);
        $this->keepTableHeadersTogetherInDocx($file);

        if ($type === 'kp') {
            $name_file = 'КП';
        } elseif ($type === 'tz') {
            $name_file = 'ТЗ';
        } elseif ($type === 'dog') {
            $name_file = 'CO';
        }

        $fullPathDocx = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $interimPath;
        $fullPathPDF = $_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/' . $outputPath;

        if (!is_dir($fullPathPDF)) {
            mkdir($fullPathPDF, 0777, true);
        }

        $converter = new OfficeConverter($fullPathDocx, $fullPathPDF);
        $converter->convertTo($outputFile);

        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $name_file . ' №' . $info['id'] . ' от ' . date('d.m.Y', strtotime($info['date'])) . '.docx"');
        readfile($file);
    }

    /**
     * @param $qrPath
     * @param $pathDoc
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function addQrCode($qrPath, $pathDoc)
    {
        $newTemplate = new \PhpOffice\PhpWord\Template($pathDoc);
        $newTemplate->setImageValue('image2.png', $qrPath);
        $newTemplate->saveAs($pathDoc); // Сохранение документа
    }

    /**
     * @param $dealID
     * @throws \Bitrix\Main\IO\FileNotFoundException
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function actSampleGenerator($dealID)
    {
        $companyModel = new Company();
        $dealModel = new Request();
        $orderModel = new Order();

        $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/Act1.docx';
        $signPath = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive_client/{$dealID}/sign.png";
        $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/Act.docx';
        $newTemplate = new \PhpOffice\PhpWord\Template($pathDoc);
        $newTemplate->setImageValue('image1.png', $signPath);
        $newTemplate->saveAs($fileDoc);


        $fileDocx = new Bitrix\Main\IO\File($fileDoc);
        $document = new Bitrix\DocumentGenerator\Body\Docx($fileDocx->getContents());
        $document->normalizeContent();

        $actBase = $this->DB->Query("SELECT * FROM `ACT_BASE` WHERE `ID_Z`= {$dealID}")->Fetch();

        $company = $companyModel->getRequisiteByDealId($dealID);
        $deal = $dealModel->getDealById($dealID);

        $deliveryman = $actBase['deliveryman'];
        $zakaz_man = $deal['COMPANY_TITLE'];
        $num_request = explode(' ', $deal['TITLE'])[1];
        $dogovor = $orderModel->getOrderByDealId($dealID);
        $date = $actBase['ACT_DATE'] ? date("d.m.Y", strtotime($actBase['ACT_DATE'])) : date("d.m.Y");

        if ($dealID < DEAL_START_NEW_AREA) {
            $probe_arr = [];
            $probeinf = $this->DB->Query("SELECT mtr.`NAME_MATERIAL`, mtr.`ID_MATERIAL`, mtr.`OBIEM`, ptm.`cipher`, 
										(SELECT GROUP_CONCAT(`SPECIFICATION` SEPARATOR ', ') FROM `ba_gost` bg, `gost_to_probe` gtp 
										WHERE bg.`ID` = gtp.`gost_method` AND gtp.`probe_id` = ptm.`ID`) gtp 
										FROM `MATERIALS_TO_REQUESTS` mtr, `probe_to_materials` ptm 
										WHERE mtr.`ID` = ptm.`material_request_id` AND `ID_DEAL`={$dealID}");

            while ($arrProbe = $probeinf->Fetch()) {
                $probe_arr[] = [
                    'Number' => $arrProbe['cipher'],
                    'Name' => $arrProbe['NAME_MATERIAL'],
                ];
                $gosts_str[] = $arrProbe['gtp'];
            }
            $gostStr = implode(', ', $gosts_str);
        } else {
            $probeinf = $this->DB->Query("SELECT m.`NAME`, umtr.`material_id`, umtr.`cipher`, um.name, um.`is_selection`
										FROM `ulab_material_to_request` umtr
										LEFT JOIN `ulab_gost_to_probe` ugtp ON umtr.`id` = ugtp.`material_to_request_id`																				
										LEFT JOIN `ulab_methods` um ON ugtp.`new_method_id` = um.`id`																				
										LEFT JOIN `MATERIALS` m ON umtr.`material_id` = m.`ID`
										WHERE umtr.`deal_id`={$dealID}");

            while ($arrProbe = $probeinf->Fetch()) {
                $probe_arr[$arrProbe['cipher']] = [
                    'Number' => $arrProbe['cipher'],
                    'Name' => $arrProbe['NAME'],
                ];
                if ($arrProbe['is_selection'] == 0) {
                    continue;
                }
                $gosts_str[] = $arrProbe['name'];
            }

            $gostStr = implode(', ', array_unique($gosts_str));
        }

        $document->setValues([
            'Number' => $actBase['ACT_NUM'],
            'DogovorNum' => $dogovor,
            'DatePost' => $date,
            'ZakazMan' => $zakaz_man,
            'deliveryman' => $deliveryman,
            'mesto' => $actBase['PLACE_PROBE'],
            'dateProbe' => !empty($actBase['DATE_PROBE']) ? ' от ' . date('d.m.Y', strtotime($actBase['DATE_PROBE'])) : '',
            'probe_proizv' => $actBase['PROBE_PROIZV'],
            'SPECIFICATION' => !empty($gostStr) ? 'Определяемые показатели: ' . $gostStr : '',
            //			'DESCRIPTION' => !empty($sql['DESCRIPTION']) ? $sql['DESCRIPTION'] : '',
            //	'QUARRY' => !empty($sql['QUARRY_ID']) ? 'Карьер: ' . $quarList['NAME'] : '',
            //--'Вставка №Заявки в шаблоны' начало--//
            'num_request' => !empty($num_request) ? 'по заявке ' . $num_request : '',
            'Probe' => new Bitrix\DocumentGenerator\DataProvider\ArrayDataProvider(
                $probe_arr,
                [
                    'ITEM_NAME' => 'Item',
                    'ITEM_PROVIDER' => Bitrix\DocumentGenerator\DataProvider\HashDataProvider::class,
                ]
            ),
            'ProbeItemName' => 'Probe.Item.Name',
            'ProbeItemNumber' => 'Probe.Item.Number',
        ]);

        $result = $document->process();
        $content = $document->getContent();

        // вывод непосредственно в браузер
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header("Content-Disposition: attachment;filename=\"Акт приемки проб {$actBase['ACT_NUM']} от {$date}.docx\"");
        header('Cache-Control: max-age=0');
        echo $content;
    }

    /**
     * @param $dealID
     * @throws \Bitrix\Main\IO\FileNotFoundException
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function actSampleGeneratorNew($dealID)
    {
        $companyModel = new Company();
        $dealModel = new Request();
        $orderModel = new Order();
        $userModel = new User();

        $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/ActNew.docx';
        $signPath = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive_client/{$dealID}/sign.png";
        $signAct = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive_client/{$dealID}/Act.docx";

        $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/ActNew.docx';
        $newTemplate = new \PhpOffice\PhpWord\Template($pathDoc);
        if (file_exists($signPath)) {
            $newTemplate->setImageValue('image1.png', $signPath);
            $newTemplate->saveAs($signAct);
            $fileDoc = $signAct;
        }

        $fileDocx = new Bitrix\Main\IO\File($fileDoc);
        $document = new Bitrix\DocumentGenerator\Body\Docx($fileDocx->getContents());
        $document->normalizeContent();

        $actBase = $this->DB->Query("SELECT * FROM `ACT_BASE` WHERE `ID_Z`= {$dealID}")->Fetch();

        $company = $companyModel->getRequisiteByDealId($dealID);
        $deal = $dealModel->getDealById($dealID);

        $deliveryman = $actBase['deliveryman'];
        $zakaz_man = $deal['COMPANY_TITLE'];
        $num_request = explode(' ', $deal['TITLE'])[1];
        $dogovor = $orderModel->getOrderByDealId($dealID);
        $createrArr = $userModel->getUserShortById($actBase['creater']);
        $createrStr = $createrArr['work_position'] . ' ' . $createrArr['short_name'];

        $date = $actBase['ACT_DATE'] ? date("d.m.Y", strtotime($actBase['ACT_DATE'])) : date("d.m.Y");

        $probeinf = $this->DB->Query("SELECT m.`NAME`, umtr.`material_id`, umtr.`cipher`, umtr.`name_for_protocol`,
       									umtr.`group`, um.name, mg.name as group_name
										FROM `ulab_material_to_request` umtr
										LEFT JOIN `ulab_gost_to_probe` ugtp ON umtr.`id` = ugtp.`material_to_request_id`																				
										LEFT JOIN `materials_groups` mg ON umtr.`group` = mg.`id`																				
										LEFT JOIN `ulab_methods` um ON ugtp.`new_method_id` = um.`id`																				
										LEFT JOIN `MATERIALS` m ON umtr.`material_id` = m.`ID`
										WHERE umtr.`deal_id`={$dealID} and umtr.in_act = 1
										ORDER BY umtr.material_number, umtr.id ");

        while ($arrProbe = $probeinf->Fetch()) {
            $probe_arr[$arrProbe['cipher']] = [
                'Number' => $arrProbe['cipher'],
                'Name' => $arrProbe['NAME'] . ' ' . $arrProbe['group_name'] ?? '',
                'Marker' => $arrProbe['name_for_protocol'],
            ];
            $gosts_str[] = $arrProbe['name'];
        }

        $gostStr = implode(', ', array_unique($gosts_str));

        $document->setValues([
            'Number' => $actBase['ACT_NUM'],
            'DogovorNum' => $dogovor,
            'DatePost' => $date,
            'ZakazMan' => $zakaz_man,
            'deliveryman' => $deliveryman,
            'mesto' => $actBase['PLACE_PROBE'],
            'dateProbe' => !empty($actBase['DATE_PROBE']) ? ' от ' . date('d.m.Y', strtotime($actBase['DATE_PROBE'])) : '',
            'probe_proizv' => $actBase['PROBE_PROIZV'],
            'SPECIFICATION' => !empty($gostStr) ? 'Определяемые показатели: ' . $gostStr : '',
            'creater' => $createrStr,
            //			'DESCRIPTION' => !empty($sql['DESCRIPTION']) ? $sql['DESCRIPTION'] : '',
            //	'QUARRY' => !empty($sql['QUARRY_ID']) ? 'Карьер: ' . $quarList['NAME'] : '',
            //--'Вставка №Заявки в шаблоны' начало--//
            'num_request' => !empty($num_request) ? 'по заявке ' . $num_request : '',
            'Probe' => new Bitrix\DocumentGenerator\DataProvider\ArrayDataProvider(
                $probe_arr,
                [
                    'ITEM_NAME' => 'Item',
                    'ITEM_PROVIDER' => Bitrix\DocumentGenerator\DataProvider\HashDataProvider::class,
                ]
            ),
            'ProbeItemName' => 'Probe.Item.Name',
            'ProbeItemNumber' => 'Probe.Item.Number',
            'ProbeItemMarker' => 'Probe.Item.Marker',
        ]);

        $result = $document->process();
        $content = $document->getContent();

        // вывод непосредственно в браузер
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header("Content-Disposition: attachment;filename=\"Акт приемки проб {$actBase['ACT_NUM']} от {$date}.docx\"");
        header('Cache-Control: max-age=0');
        echo $content;
    }

    /**
     * @param $dealID
     * @throws \Bitrix\Main\IO\FileNotFoundException
     * @throws \PhpOffice\PhpWord\Exception\CopyFileException
     * @throws \PhpOffice\PhpWord\Exception\CreateTemporaryFileException
     */
    public function actSampleGeneratorNewWithAct($actId, $dealID)
    {
        $companyModel = new Company();
        $dealModel = new Request();
        $orderModel = new Order();
        $userModel = new User();

        $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/ActNew.docx';
        $signPath = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive_client/{$dealID}/{$actId}/sign.png";
        $signAct = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive_client/{$dealID}/{$actId}/Act.docx";

        $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/ActNew.docx';
        $newTemplate = new \PhpOffice\PhpWord\Template($pathDoc);
        if (file_exists($signPath)) {
            $newTemplate->setImageValue('image1.png', $signPath);
            $newTemplate->saveAs($signAct);
            $fileDoc = $signAct;
        }

        $fileDocx = new Bitrix\Main\IO\File($fileDoc);
        $document = new Bitrix\DocumentGenerator\Body\Docx($fileDocx->getContents());
        $document->normalizeContent();

        $actBase = $this->DB->Query("SELECT * FROM `ACT_BASE` WHERE `ID`= {$actId}")->Fetch();

        $company = $companyModel->getRequisiteByDealId($dealID);
        $deal = $dealModel->getDealById($dealID);

        $deliveryman = $actBase['deliveryman'];
        $zakaz_man = $deal['COMPANY_TITLE'];
        $num_request = explode(' ', $deal['TITLE'])[1];
        $dogovor = $orderModel->getOrderByDealId($dealID);
        $createrArr = $userModel->getUserShortById($actBase['creater']);
        $createrStr = $createrArr['work_position'] . ' ' . $createrArr['short_name'];

        $date = $actBase['ACT_DATE'] ? date("d.m.Y", strtotime($actBase['ACT_DATE'])) : date("d.m.Y");

        $probeinf = $this->DB->Query("SELECT m.`NAME`, umtr.`material_id`, umtr.`cipher`, umtr.`name_for_protocol`,
       									umtr.`group`, um.name, mg.name as group_name
										FROM `ulab_material_to_request` umtr
										LEFT JOIN `ulab_gost_to_probe` ugtp ON umtr.`id` = ugtp.`material_to_request_id`																				
										LEFT JOIN `materials_groups` mg ON umtr.`group` = mg.`id`																				
										LEFT JOIN `ulab_methods` um ON ugtp.`new_method_id` = um.`id`																				
										LEFT JOIN `MATERIALS` m ON umtr.`material_id` = m.`ID`
										WHERE umtr.`deal_id`={$dealID} and umtr.in_act = 1 and umtr.cipher LIKE '{$actBase['ACT_NUM']}.%'
										ORDER BY umtr.material_number, umtr.id ");

        while ($arrProbe = $probeinf->Fetch()) {
            $probe_arr[$arrProbe['cipher']] = [
                'Number' => $arrProbe['cipher'],
                'Name' => $arrProbe['NAME'] . ' ' . $arrProbe['group_name'] ?? '',
                'Marker' => $arrProbe['name_for_protocol'],
            ];
            $gosts_str[] = $arrProbe['name'];
        }

        $gostStr = implode(', ', array_unique($gosts_str));

        $document->setValues([
            'Number' => $actBase['ACT_NUM'],
            'DogovorNum' => $dogovor,
            'DatePost' => $date,
            'ZakazMan' => $zakaz_man,
            'deliveryman' => $deliveryman,
            'mesto' => $actBase['PLACE_PROBE'],
            'dateProbe' => !empty($actBase['DATE_PROBE']) ? ' от ' . date('d.m.Y', strtotime($actBase['DATE_PROBE'])) : '',
            'probe_proizv' => $actBase['PROBE_PROIZV'],
            'SPECIFICATION' => !empty($gostStr) ? 'Определяемые показатели: ' . $gostStr : '',
            'creater' => $createrStr,
            //			'DESCRIPTION' => !empty($sql['DESCRIPTION']) ? $sql['DESCRIPTION'] : '',
            //	'QUARRY' => !empty($sql['QUARRY_ID']) ? 'Карьер: ' . $quarList['NAME'] : '',
            //--'Вставка №Заявки в шаблоны' начало--//
            'num_request' => !empty($num_request) ? 'по заявке ' . $num_request : '',
            'Probe' => new Bitrix\DocumentGenerator\DataProvider\ArrayDataProvider(
                $probe_arr,
                [
                    'ITEM_NAME' => 'Item',
                    'ITEM_PROVIDER' => Bitrix\DocumentGenerator\DataProvider\HashDataProvider::class,
                ]
            ),
            'ProbeItemName' => 'Probe.Item.Name',
            'ProbeItemNumber' => 'Probe.Item.Number',
            'ProbeItemMarker' => 'Probe.Item.Marker',
        ]);

        $result = $document->process();
        $content = $document->getContent();

        // вывод непосредственно в браузер
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header("Content-Disposition: attachment;filename=\"Акт приемки проб {$actBase['ACT_NUM']} от {$date}.docx\"");
        header('Cache-Control: max-age=0');
        echo $content;
    }

    /**
     * @param $year
     * @param $type
     * @param null $oa
     * @param null $month
     */
    public function VerificationGraph($year, $type, $oa = null, $month = null)
    {
        $oborudModel = new Oborud();
        //		$spreadsheet = new Spreadsheet();


        switch ($type) {
            case '1':
                $type_control = 'POVERKA';
                $type_oborud = 'SI';
                $doc_name = "План графика поверки, калибровки СИ за {$year} год.docx";
                $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/poverkaSINew.docx';
                $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/poverkaSINewTest.docx';
                break;
            case '2':
                $type_control = 'TECH_CHAR';
                $type_oborud = 'VO';
                $doc_name = "План графика проверки ВО за {$year}.docx";
                $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/poverkaVONew.docx';
                $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/poverkaVONewTest.docx';
                break;
            case '3':
                $type_control = 'ATTESTATION';
                $type_oborud = 'IO';
                $doc_name = "План графика атестации ИО за {$year}.docx";
                $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/attestatIONew.docx';
                $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/attestatIONewTest.docx';
                break;
            case '4':
                $type_control = 'TECH_CHAR';
                $type_oborud = 'TS';
                $doc_name = 'Проведения измерений значений нормированных параметров технических средств (вспомогательное оборудование)';
                break;
        }

        $where = '';

        if ($oa) {
            $where .= "bo.IN_AREA = 1 and ";
        }

        if ($month) {
            $where .= "(boc.date_end - interval 2 month) <= NOW() and ";
        }

        $where .= 1;

        $newTemplate = new \PhpOffice\PhpWord\Template($pathDoc);

        $result = [];
        $k = 1;

        $res = $this->DB->Query("SELECT bo.*, r.NAME as rName, r.Number as rNumber, 
       						boc.date_end as pLast, boc.date_start as pNow FROM `ba_oborud` as bo 
							left join ROOMS as r on bo.roomnumber = r.ID
							left join ba_oborud_certificate as boc on boc.oborud_id = bo.ID and boc.is_actual = 1
							where `IDENT`='{$type_oborud}' AND `METR_CONTROL`='{$type_control}'
                            AND `roomnumber` != '9' AND `roomnumber` != '10' AND `roomnumber` != '11'
                            AND LONG_STORAGE = 0 AND is_decommissioned = 0 and NO_METR_CONTROL != 1
                            /*AND `is_vagon` != 1*/ and year(boc.date_end/* - interval 2 month*/) = {$year} 
							and {$where}
							order by boc.date_end");


        while ($row = $res->fetch()) {
            $result[] = [
                'num' => $k,
                'object' => $row['OBJECT'],
                'type_oborud' => $row['TYPE_OBORUD'],
                'gosreestr' => $row['GOSREESTR'],
                'reg_num' => $row['REG_NUM'],
                'factory_number' => $row['FACTORY_NUMBER'],
                'year' => $row['YEAR'],
                'class' => $row['сlass_precision_and_accuracy'],
                'measuring_range' => $row['measuring_range'],
                'mc_interval' => $row['MC_INTERVAL'],
                'poverka_last' => date('d.m.Y', strtotime($row['pNow'])),
                'poverka_place' => $row['POVERKA_PLACE'],
                'poverka' => date("d.m.Y", strtotime($row['pLast'])),
                'place' => "{$row['rName']} {$row['rNumber']}"
            ];
            $k++;
        }

        $newTemplate->cloneRowAndSetValues('num', $result);
        $newTemplate->setValue('year_graph', $year);
        $newTemplate->saveAs($fileDoc);

        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $doc_name . '"');
        readfile($fileDoc);
    }

    public function VerificationGraph2($year, $type, $oa = null, $month = null)
    {
        $oborudModel = new Oborud();
        //		$spreadsheet = new Spreadsheet();


        switch ($type) {
            case '1':
                $type_control = 'POVERKA';
                $type_oborud = 'SI';
                $doc_name = "План графика поверки, калибровки СИ за {$year} год.docx";
                $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/poverkaSINew.docx';
                $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/poverkaSINewTest.docx';
                break;
            case '2':
                $type_control = 'TECH_CHAR';
                $type_oborud = 'VO';
                $doc_name = "План графика проверки ВО за {$year}.docx";
                $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/poverkaVONew.docx';
                $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/poverkaVONewTest.docx';
                break;
            case '3':
                $type_control = 'ATTESTATION';
                $type_oborud = 'IO';
                $doc_name = "План графика атестации ИО за {$year}.docx";
                $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/attestatIONew.docx';
                $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/attestatIONewTest.docx';
                break;
            case '4':
                $type_control = 'TECH_CHAR';
                $type_oborud = 'TS';
                $doc_name = 'Проведения измерений значений нормированных параметров технических средств (вспомогательное оборудование)';
                break;
        }

        $where = '';

        if ($oa) {
            $where .= "bo.IN_AREA = 1 and ";
        }

        if ($month) {
            $where .= "(boc.date_end - interval 2 month) <= NOW() and ";
        }

        $where .= 1;

        $newTemplate = new \PhpOffice\PhpWord\Template($pathDoc);

        $result = [];
        $k = 1;

        $res = $this->DB->Query("SELECT bo.*, r.NAME as rName, r.Number as rNumber, 
       						boc.date_end as pLast, boc.date_start as pNow FROM `ba_oborud` as bo 
							left join ROOMS as r on bo.roomnumber = r.ID
							left join ba_oborud_certificate as boc on boc.oborud_id = bo.ID and boc.is_actual = 1
							where `IDENT`='{$type_oborud}' AND `METR_CONTROL`='{$type_control}'
                            AND `roomnumber` != '9' AND `roomnumber` != '10' AND `roomnumber` != '11'
                            AND LONG_STORAGE = 0 AND is_decommissioned = 0 and NO_METR_CONTROL != 1
                            and place_of_installation_or_storage = 19
                            /*AND `is_vagon` != 1*/ and year(boc.date_end/* - interval 2 month*/) = {$year} 
							and {$where}
							order by boc.date_end");


        while ($row = $res->fetch()) {
            $result[] = [
                'num' => $k,
                'object' => $row['OBJECT'],
                'type_oborud' => $row['TYPE_OBORUD'],
                'gosreestr' => $row['GOSREESTR'],
                'reg_num' => $row['REG_NUM'],
                'factory_number' => $row['FACTORY_NUMBER'],
                'year' => $row['YEAR'],
                'class' => $row['сlass_precision_and_accuracy'],
                'measuring_range' => $row['measuring_range'],
                'mc_interval' => $row['MC_INTERVAL'],
                'poverka_last' => date('d.m.Y', strtotime($row['pNow'])),
                'poverka_place' => $row['POVERKA_PLACE'],
                'poverka' => date("d.m.Y", strtotime($row['pLast'])),
                'place' => "{$row['rName']} {$row['rNumber']}"
            ];
            $k++;
        }

        $newTemplate->cloneRowAndSetValues('num', $result);
        $newTemplate->setValue('year_graph', $year);
        $newTemplate->saveAs($fileDoc);

        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $doc_name . '"');
        readfile($fileDoc);
    }

    /**
     * @param $year
     * @param $type
     * @param null $oa
     * @param null $month
     */
    public function InventoryList($inform, $oa = '0')
    {
        $oborudModel = new Oborud();
        //		$spreadsheet = new Spreadsheet();
        $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/testBD/inventoryList.docx';
        $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/testBD/inventoryListDoc.docx';


        $styleTable = array('borderSize' => 3, 'cellMarginLeft' => 0, 'cellMarginRight' => 0, 'borderColor' => '000000', 'leftFromText' => 0, 'rightFromText' => 0, 'bottomFromText' => 0);
        $cellRowSpan = array('vMerge' => 'restart', 'valign' => 'center');
        $cellRowContinue = array('vMerge' => 'continue');
        $cellColSpan2 = array('gridSpan' => 2, 'valign' => 'center');
        $cellColSpan3 = array('gridSpan' => 3, 'valign' => 'center');
        $cellColSpan4 = array('gridSpan' => 4, 'valign' => 'center');
        $cellColSpan6 = array('gridSpan' => 6, 'valign' => 'center');
        $cellColSpan5 = array('gridSpan' => 5, 'valign' => 'center');
        $cellColSpan8 = array('gridSpan' => 8, 'valign' => 'center');
        $cellColSpan9 = array('gridSpan' => 9, 'valign' => 'center');
        $FontStyle = [
            'size' => 10,
            'name' => 'Times New Roman'
        ];
        $FontStyleTitle = [
            'size' => 10,
            'name' => 'Times New Roman',
            'bold' => true
        ];
        $paragraphStyle = [
            'spaceAfter' => 0,
            'spaceBefore' => 0,
            'space' => ['after' => 0],
            'spacing' => 10,
            'lineHeight' => 1,
            'align' => 'center',
            'indentation' => ['left' => 0, 'right' => 0]
        ];
        $paragraphStyleText = [
            'indentation' => ['left' => 700]
        ];
        $paragraphStyleText1 = [
            'indentation' => ['left' => 825]
        ];

        $cellHCentered = array('align' => 'center');
        $cellAllCentered = array('align' => 'center', 'valign' => 'center');
        $cellVCentered = array('valign' => 'center');

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $template = new \PhpOffice\PhpWord\Template($pathDoc);

        $result = [];
        $k = 1;

        $info = [
            'date_inv' => date('d.m.Y', strtotime($inform['dateInv'])),
            'dateStart' => date('d.m.Y', strtotime($inform['dateInvStart'])),
            'directive_date' => date('d.m.Y', strtotime($inform['directive_date'])),
            'directive' => $inform['directive'],
            'date' => date('d.m.Y')
        ];

        $in_oa = $oa == 1 ? 'and bo.IN_AREA = 1' : '';


        $res = $this->DB->Query("SELECT bo.id, bo.NAME, bo.IDENT, FACTORY_NUMBER, REG_NUM, OBJECT, TYPE_OBORUD, place_of_installation_or_storage as lab_id, 
										ID_ASSIGN1, bl.short_name,concat(u.LAST_NAME, ' ', left(u.NAME, 1), '.', left(u.SECOND_NAME, 1)) as assigna, u.WORK_POSITION,
										bo.roomnumber,
                                        r.NAME as room_name,
                                        r.NUMBER as room_number
       									from ba_oborud as bo
										left join ba_laba as bl on bo.place_of_installation_or_storage = bl.ID
										left join b_uts_iblock_5_section as lab on lab.VALUE_ID = bl.id_dep
										left join b_user as u on lab.UF_HEAD = u.ID
       									left join ROOMS as r on r.ID = bo.roomnumber
										where `IDENT` IN ('SI','VO','IO') and (SPISANIE is null or SPISANIE = '') and
										LONG_STORAGE = 0 and bo.place_of_installation_or_storage != '' {$in_oa} 
										and bo.is_vagon = 0
 										ORDER BY `place_of_installation_or_storage`");
        $i = 1;
        while ($row = $res->fetch()) {
            $result[$row['lab_id']]['lab_name'] = $row['short_name'];
            $result[$row['lab_id']]['boss_name'] = $row['assigna'];
            $result[$row['lab_id']]['boss_position'] = $row['WORK_POSITION'];
            $result[$row['lab_id']][] = $row;
        }
        //		$this->pre($result);
        $styleTable = array('alignment' => 'center', 'borderSize' => 5, 'borderColor' => '000000', 'width' => '100%');
        $section = $phpWord->addSection();
        $table_oborud = $section->addTable($styleTable);

        $table_oborud->addRow(null, array('tblHeader' => true));
        $table_oborud->addCell(self::percentToTwips(5), $cellAllCentered)->addText('№п/п', array('bold' => true, 'size' => 12), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(40), $cellAllCentered)->addText('Наименование', array('bold' => true, 'size' => 12), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(15), $cellAllCentered)->addText('Зав. №', array('bold' => true, 'size' => 12), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(15), $cellAllCentered)->addText('Инв.№', array('bold' => true, 'size' => 12), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(25), $cellAllCentered)->addText('Место установки или хранения', array('bold' => true, 'size' => 12), $cellHCentered);

        foreach ($result as $val) {
            $table_oborud->addRow();
            $table_oborud->addCell(null, $cellColSpan5)->addText($val['lab_name'], array('bold' => true, 'size' => 11), $cellHCentered);
            foreach ($val as $key => $oborud) {
                if (in_array($key, ['lab_name', 'boss_name', 'boss_position'])) {
                    continue;
                }

                $roomText = trim((string)($oborud['room_name'] ?? '') . ' ' . (string)($oborud['room_number'] ?? ''));
                if ($roomText === '') {
                    $roomText = '';
                }

                $table_oborud->addRow();
                $table_oborud->addCell(self::percentToTwips(5))->addText($i, array('size' => 11), $cellHCentered);
                $table_oborud->addCell(self::percentToTwips(40))->addText("{$oborud['OBJECT']} {$oborud['TYPE_OBORUD']}", array('size' => 11));
                $table_oborud->addCell(self::percentToTwips(15))->addText($oborud['FACTORY_NUMBER'], array('size' => 11), $cellHCentered);
                $table_oborud->addCell(self::percentToTwips(15))->addText($oborud['REG_NUM'], array('size' => 11), $cellHCentered);
                $table_oborud->addCell(self::percentToTwips(25))->addText($roomText, array('size' => 11), $cellHCentered);
                $i++;
            }
            $table_oborud->addRow();
            $table_oborud->addCell(null, $cellColSpan5)->addText("Материально ответственное лицо: {$val['boss_position']} <w:br/>
			<w:br/>{$val['boss_name']}", array('bold' => true, 'size' => 11));
        }

        $countStr = StringHelper::numberToRussian($i - 1);

        $info['countStr'] = $countStr;

        $template->setComplexBlock('table_oborud', $table_oborud);
        $template->setValues($info);

        $template->saveAs($fileDoc);

        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename=Инвентарная ведомость.docx');
        readfile($fileDoc);
    }

    public function InventoryList2($inform, $oa = '0')
    {
        $oborudModel = new Oborud();
        //		$spreadsheet = new Spreadsheet();
        $pathDoc = $_SERVER['DOCUMENT_ROOT'] . '/testBD/inventoryList.docx';
        $fileDoc = $_SERVER['DOCUMENT_ROOT'] . '/testBD/inventoryListDoc.docx';


        $styleTable = array('borderSize' => 3, 'cellMarginLeft' => 0, 'cellMarginRight' => 0, 'borderColor' => '000000', 'leftFromText' => 0, 'rightFromText' => 0, 'bottomFromText' => 0);
        $cellRowSpan = array('vMerge' => 'restart', 'valign' => 'center');
        $cellRowContinue = array('vMerge' => 'continue');
        $cellColSpan2 = array('gridSpan' => 2, 'valign' => 'center');
        $cellColSpan3 = array('gridSpan' => 3, 'valign' => 'center');
        $cellColSpan4 = array('gridSpan' => 4, 'valign' => 'center');
        $cellColSpan6 = array('gridSpan' => 6, 'valign' => 'center');
        $cellColSpan5 = array('gridSpan' => 5, 'valign' => 'center');
        $cellColSpan8 = array('gridSpan' => 8, 'valign' => 'center');
        $cellColSpan9 = array('gridSpan' => 9, 'valign' => 'center');
        $FontStyle = [
            'size' => 10,
            'name' => 'Times New Roman'
        ];
        $FontStyleTitle = [
            'size' => 10,
            'name' => 'Times New Roman',
            'bold' => true
        ];
        $paragraphStyle = [
            'spaceAfter' => 0,
            'spaceBefore' => 0,
            'space' => ['after' => 0],
            'spacing' => 10,
            'lineHeight' => 1,
            'align' => 'center',
            'indentation' => ['left' => 0, 'right' => 0]
        ];
        $paragraphStyleText = [
            'indentation' => ['left' => 700]
        ];
        $paragraphStyleText1 = [
            'indentation' => ['left' => 825]
        ];

        $cellHCentered = array('align' => 'center');
        $cellAllCentered = array('align' => 'center', 'valign' => 'center');
        $cellVCentered = array('valign' => 'center');

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $template = new \PhpOffice\PhpWord\Template($pathDoc);

        $result = [];
        $k = 1;

        $info = [
            'date_inv' => date('d.m.Y', strtotime($inform['dateInv'])),
            'dateStart' => date('d.m.Y', strtotime($inform['dateInvStart'])),
            'directive_date' => date('d.m.Y', strtotime($inform['directive_date'])),
            'directive' => $inform['directive'],
            'date' => date('d.m.Y')
        ];

        $in_oa = $oa == 1 ? 'and bo.IN_AREA = 1' : '';


        $res = $this->DB->Query("SELECT bo.id, bo.NAME, bo.IDENT, FACTORY_NUMBER, REG_NUM, OBJECT, TYPE_OBORUD, place_of_installation_or_storage as lab_id, 
										ID_ASSIGN1, bl.short_name,concat(u.LAST_NAME, ' ', left(u.NAME, 1), '.', left(u.SECOND_NAME, 1)) as assigna, u.WORK_POSITION,
										bo.roomnumber,
                                        r.NAME as room_name,
                                        r.NUMBER as room_number
       									from ba_oborud as bo
										left join ba_laba as bl on bo.place_of_installation_or_storage = bl.ID
										left join b_uts_iblock_5_section as lab on lab.VALUE_ID = bl.id_dep
										left join b_user as u on lab.UF_HEAD = u.ID
       									left join ROOMS as r on r.ID = bo.roomnumber
										where `IDENT` IN ('SI','VO','IO') and (SPISANIE is null or SPISANIE = '') and
										LONG_STORAGE = 0 and bo.place_of_installation_or_storage = '19' {$in_oa} 
										and bo.is_vagon = 0
 										ORDER BY `place_of_installation_or_storage`");
        $i = 1;
        while ($row = $res->fetch()) {
            $result[$row['lab_id']]['lab_name'] = $row['short_name'];
            $result[$row['lab_id']]['boss_name'] = $row['assigna'];
            $result[$row['lab_id']]['boss_position'] = $row['WORK_POSITION'];
            $result[$row['lab_id']][] = $row;
        }
        //		$this->pre($result);
        $styleTable = array('alignment' => 'center', 'borderSize' => 5, 'borderColor' => '000000', 'width' => '100%');
        $section = $phpWord->addSection();
        $table_oborud = $section->addTable($styleTable);

        $table_oborud->addRow(null, array('tblHeader' => true));
        $table_oborud->addCell(self::percentToTwips(5), $cellAllCentered)->addText('№п/п', array('bold' => true, 'size' => 12), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(40), $cellAllCentered)->addText('Наименование', array('bold' => true, 'size' => 12), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(15), $cellAllCentered)->addText('Зав. №', array('bold' => true, 'size' => 12), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(15), $cellAllCentered)->addText('Инв.№', array('bold' => true, 'size' => 12), $cellHCentered);
        $table_oborud->addCell(self::percentToTwips(25), $cellAllCentered)->addText('Место установки или хранения', array('bold' => true, 'size' => 12), $cellHCentered);

        foreach ($result as $val) {
            $table_oborud->addRow();
            $table_oborud->addCell(null, $cellColSpan5)->addText($val['lab_name'], array('bold' => true, 'size' => 11), $cellHCentered);
            foreach ($val as $key => $oborud) {
                if (in_array($key, ['lab_name', 'boss_name', 'boss_position'])) {
                    continue;
                }

                $roomText = trim((string)($oborud['room_name'] ?? '') . ' ' . (string)($oborud['room_number'] ?? ''));
                if ($roomText === '') {
                    $roomText = '';
                }

                $table_oborud->addRow();
                $table_oborud->addCell(self::percentToTwips(5))->addText($i, array('size' => 11), $cellHCentered);
                $table_oborud->addCell(self::percentToTwips(40))->addText("{$oborud['OBJECT']} {$oborud['TYPE_OBORUD']}", array('size' => 11));
                $table_oborud->addCell(self::percentToTwips(15))->addText($oborud['FACTORY_NUMBER'], array('size' => 11), $cellHCentered);
                $table_oborud->addCell(self::percentToTwips(15))->addText($oborud['REG_NUM'], array('size' => 11), $cellHCentered);
                $table_oborud->addCell(self::percentToTwips(25))->addText($roomText, array('size' => 11), $cellHCentered);
                $i++;
            }
            $table_oborud->addRow();
            $table_oborud->addCell(null, $cellColSpan5)->addText("Материально ответственное лицо: {$val['boss_position']} <w:br/>
			<w:br/>{$val['boss_name']}", array('bold' => true, 'size' => 11));
        }

        $countStr = StringHelper::numberToRussian($i - 1);

        $info['countStr'] = $countStr;

        $template->setComplexBlock('table_oborud', $table_oborud);
        $template->setValues($info);

        $template->saveAs($fileDoc);

        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename=Инвентарная ведомость.docx');
        readfile($fileDoc);
    }

    /**
     * @param $protocolId
     * @return array
     */
    public function sigProtocol($protocolId)
    {
        $protocolModel = new Protocol();
        $userModel = new User();

        $userId = $_SESSION['SESS_AUTH']['USER_ID'];

        $protocolInfo = $protocolModel->getProtocolById($protocolId);
        $userInfo = $userModel->getUserShortById($userId);

        if (empty($protocolInfo)) {
            return [
                'success' => false,
                'error' => 'Не удалось получить данные о протоколе.'
            ];
        }

        //     $yearProtocol = substr($protocolInformation['protocolYear'],-2);
        //     $numDeal = str_replace('/', '.', $protocolInformation['dealNum']);
        //     $att = !empty($protocolInformation['Attestat']) ? ' С' : '';
        //     $nameProtocol = "ПИ {$protocolInformation['number']}.{$yearProtocol}{$att} {$numDeal}";

        $qrPath =
            $protocolInfo['full_protocol_path']
            . 'qrNEW.png';

        QRcode::png(
            "https://niistrom.pro/check/index.php?NUMP="
            . $protocolInfo['NUMBER']
            . "&DATE="
            . $protocolInfo['DATE'],
            $qrPath
        );

        $pathDoc =
            $protocolInfo['full_protocol_path']
            . 'forsign.docx';

        try {

            /*
             * Заполняем данные в исходном документе
             */
            $template =
                new \PhpOffice\PhpWord\TemplateProcessor($pathDoc);

            $template->setValue(
                'work_position',
                $userInfo['work_position']
            );

            $template->setValue(
                'header',
                $userInfo['short_name']
            );

            $template->setValue(
                'date_sign',
                date(
                    "d.m.Y",
                    strtotime($protocolInfo['DATE'])
                )
            );

            $template->saveAs($pathDoc);

            $pathFile2 = $_SERVER['DOCUMENT_ROOT'] . "/sign_" . $_SESSION['SESS_AUTH']['USER_ID'] . ".png";


            /*
             * Добавляем QR и подпись
             */
            $newTemplate =
                new \PhpOffice\PhpWord\Template($pathDoc);

            $newTemplate->setImageValue(
                'image2.png',
                $qrPath
            );

            $newTemplate->setImageValue(
                'image3.jpg',
                $pathFile2
            );

            $newTemplate->setImageValue(
                'image3.png',
                $pathFile2
            );


            /*
             * Сохраняем подписанный DOCX
             */
            $signedDocxPath =
                $protocolInfo['full_protocol_path']
                . 'signed.docx';

            $newTemplate->saveAs(
                $signedDocxPath
            );


            if (
                !file_exists($signedDocxPath)
                || filesize($signedDocxPath) <= 0
            ) {
                throw new \RuntimeException(
                    'Не удалось создать signed.docx: '
                    . $signedDocxPath
                );
            }


            // ONLYOFFICE получает уже нормализованный DOCX с явными w:vertAlign.
            $this->normalizeUnicodeIndicesInDocx($signedDocxPath);
            $this->keepTableHeadersTogetherInDocx($signedDocxPath);


            /*
             * =========================================
             * DOCX -> PDF через ONLYOFFICE
             * =========================================
             */

            $finalPdfPath =
                $protocolInfo['full_protocol_path']
                . DIRECTORY_SEPARATOR
                . $protocolInfo['pdf_name'];


            /*
             * Не используем escapeshellarg() и shell.
             *
             * Это позволяет нормально передать кириллицу
             * в имени файла:
             *
             * ПИ 2095.25 240.25.pdf
             */
            $command = [
                '/usr/bin/sudo',
                '-n',
                '/usr/local/bin/onlyoffice-convert',
                $signedDocxPath,
                $finalPdfPath
            ];


            $descriptorspec = [
                0 => [
                    'pipe',
                    'r'
                ],
                1 => [
                    'pipe',
                    'w'
                ],
                2 => [
                    'pipe',
                    'w'
                ]
            ];


            $pipes = [];

            $process = proc_open(
                $command,
                $descriptorspec,
                $pipes
            );


            if (!is_resource($process)) {
                throw new \RuntimeException(
                    'Не удалось запустить ONLYOFFICE converter.'
                );
            }


            /*
             * stdin не используется
             */
            fclose($pipes[0]);


            /*
             * Получаем stdout
             */
            $stdout =
                stream_get_contents(
                    $pipes[1]
                );

            fclose($pipes[1]);


            /*
             * Получаем stderr
             */
            $stderr =
                stream_get_contents(
                    $pipes[2]
                );

            fclose($pipes[2]);


            /*
             * Ждём завершения
             */
            $returnCode =
                proc_close($process);


            if ($returnCode !== 0) {

                $errorText =
                    trim(
                        $stdout
                        . "\n"
                        . $stderr
                    );

                if ($errorText === '') {
                    $errorText =
                        'Код возврата: '
                        . $returnCode;
                }

                throw new \RuntimeException(
                    'Ошибка конвертации ONLYOFFICE: '
                    . $errorText
                );
            }


            /*
             * Проверяем наличие PDF
             */
            if (
                !file_exists($finalPdfPath)
                || filesize($finalPdfPath) <= 0
            ) {
                throw new \RuntimeException(
                    'ONLYOFFICE не создал PDF: '
                    . $finalPdfPath
                );
            }


            /*
             * Проверяем, что это действительно PDF
             */
            $pdfHandle =
                fopen(
                    $finalPdfPath,
                    'rb'
                );

            if ($pdfHandle === false) {
                throw new \RuntimeException(
                    'Не удалось открыть созданный PDF.'
                );
            }

            $pdfSignature =
                fread(
                    $pdfHandle,
                    5
                );

            fclose($pdfHandle);


            if ($pdfSignature !== '%PDF-') {
                throw new \RuntimeException(
                    'ONLYOFFICE создал некорректный PDF.'
                );
            }


        } catch (Exception $e) {

            return [
                'success' => false,
                'error' =>
                    'Не удалось изменить документ: '
                    . $e->getMessage()
            ];
        }


        /*
         * Получаем Base64 PDF
         */
        $base64 =
            $protocolModel->getBase64EncodeFile(
                $protocolInfo['full_protocol_path'],
                $protocolInfo['pdf_name']
            );


        if (empty($base64)) {
            return [
                'success' => false,
                'error' => 'Не удалось получить base64.'
            ];
        }


        /*
         * Возвращаем результат
         */
        return [
            'success' => true,

            'file_base64' => $base64,

            'url_file' =>
                PROTOCOL_GENERATOR_URL
                . $protocolInfo['protocol_path']
                . $protocolInfo['pdf_name'],

            'pdf_file_name' =>
                $protocolInfo['pdf_name'],
        ];
    }

    /**
     *
     */
    public function getPriceList()
    {

        $methodModel = new Methods();
        $lab = $_POST['lab'];
        $stage = $_POST['stage'];
        if (!empty($_POST['stage'])) {
            $filter['search']['stage'] = $_POST['stage'];
        }
        if (!empty($_POST['lab'])) {
            $filter['search']['lab'] = $_POST['lab'];
        }
        $filter['order']['by']  = 'gost_id';
        $filter['order']['dir'] = 'ASC';

        $data = $methodModel->getJournalList($filter);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'ID')
            ->setCellValue('B1', '№ ОА')
            ->setCellValue('C1', 'Документ')
            ->setCellValue('D1', 'Пункт')
            ->setCellValue('E1', 'Год')
            ->setCellValue('F1', 'Определяемая характеристика')
            ->setCellValue('G1', 'Метод')
            ->setCellValue('H1', 'Цена текущая')
            ->setCellValue('I1', 'Цена Актуальная');

        $i = 2;
        foreach ($data as $val) {
            $sheet->setCellValue("A{$i}", $val['method_id'])
                ->setCellValue("B{$i}", $val['num_oa'])
                ->setCellValue("C{$i}", $val['reg_doc'])
                ->setCellValue("D{$i}", $val['clause'])
                ->setCellValue("E{$i}", $val['year'])
                ->setCellValue("F{$i}", $val['name'])
                ->setCellValue("G{$i}", $val['test_method'])
                ->setCellValue("H{$i}", $val['price']);
            $i++;
        }
        for ($a = 'A'; $a < 'I'; $a++) {
            $sheet->getColumnDimension($a)->setAutoSize(true);
        }

        $filename = 'priceList.xlsx';
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        $writer = new Xlsx($spreadsheet);
        ob_end_clean();
        $writer->save('php://output');
        exit();
    }

    public function formatTemperature($temperature)
    {
        $temperature = trim($temperature);

        if (str_starts_with($temperature, '-')) {
            return 'минус ' . ltrim($temperature, '-');
        } elseif (str_starts_with($temperature, '+')) {
            return 'плюс ' . ltrim($temperature, '+');
        }

        return 'плюс ' . $temperature;
    }

    /**
     * @param $dealId
     */
    public function actVrGenerate($dealId, $paydocs, $actNumber, $currentActDate)
    {
        //Реквизиты
        $companyModel = new Company();
        $company = $companyModel->getRequisiteByDealId($dealId);

        $requestModel = new Request();

        // Создаем запись об УПД
        $actVrModel = new Requirement();
        $tzId = $actVrModel->getTzIdByDealId($dealId);
        $order = $actVrModel->getDogovor($dealId);

        $existingAct = $this->DB->Query("SELECT NUMBER FROM `AKT_VR` WHERE `TZ_ID` = {$tzId} LIMIT 1")->Fetch();
        $actNum = $this->DB->ForSql($existingAct['NUMBER'] ?? '');
        $actDate = $this->DB->ForSql($existingAct['DATE'] ?? '');
        $currentDateTime = date("d-m-Y_H-i-s");
        $currentTime = date("H-i-s");

        $fileNames = [
            'ru' => "Упд_{$actNum}_{$currentDateTime}",
            'en' => "UPD_{$actNum}_{$currentDateTime}"
        ];



        //Данные документа
        $actVr = $actVrModel->getActVr($tzId);
        $dateUpdRu = StringHelper::getMonthGen($actVr['DATE']);
        $dateUpd = date('d.m.Y', strtotime($actVr['DATE']));

        $currentDate = date('Y-m-d', strtotime($currentActDate));

        $desiredFilename = "УПД №{$actVr['NUMBER']} от {$dateUpdRu} г";

        $params = [
            'ACTUAL_VER' => $this->DB->ForSql($desiredFilename),
            'NUMBER' => $actNum ?: 'Ждем ответ от 1С',
            'DATE' => $actDate,
            'TZ_ID' => $tzId
        ];

        if ($existingAct) {
            if (!$actNumber) $actNumber = '--';

            $this->DB->Query("UPDATE `AKT_VR` SET
                 ACTUAL_VER = '{$desiredFilename}', NUMBER = '{$actNumber}', paydocs = '{$paydocs}', DATE = '{$currentDate}'
                 WHERE TZ_ID = {$params['TZ_ID']}");
        } else {
            $this->DB->Query("INSERT INTO `AKT_VR`
                 (TZ_ID, ACTUAL_VER, NUMBER, DATE)
                 VALUES (
                    {$params['TZ_ID']},
                    '{$params['ACTUAL_VER']}',
                    '{$params['NUMBER']}',
                    '{$currentDate}'
                 )");
        }

        //Данные о счете
        $invoice = $requestModel->getInvoice1С($tzId);

        //Данные о протоколах
        $protocolModel = new Protocol();
        $protocolArr = $protocolModel->getProtocolsByDealId($dealId);
        $protocolStringArr = [];
        foreach ($protocolArr as $protocolValue) {
            $protocolDate = date('d.m.Y', strtotime($protocolValue['DATE']));
            $protocolStringArr[] = "{$protocolValue['NUMBER_AND_YEAR']} от {$protocolDate} г.";
        }

        //Отправляем массив в 1С
        if ($order['CONTRACT_TYPE'] === 'Счет-оферта') {
            $typeOrder = 'cчет-оферта ';
        }

        $arr_data_1c = [
            "fl" => 1,
            "number" => $invoice['NUMBER'],
            "date" => date('d.m.Y', strtotime($invoice['DATE'])),
            "inn" => $company['RQ_INN'],
            "p_number" => $protocolStringArr,
            "n_dogovor" => "{$typeOrder}{$order['NUMBER']}",
            "d_dogovor" => date('d.m.Y', strtotime($order['DATE'])),
            "kpp" => $company['RQ_KPP'],
        ];
        if (empty($existingAct['NUMBER'])) {
            $this->saveRequestTo1C($arr_data_1c);
        }
        // Путь к шаблону
        $templatePath = $_SERVER['DOCUMENT_ROOT'] . '/upd.xlsx';

        // Загрузка шаблона
        $spreadsheet = PhpOffice\PhpSpreadsheet\IOFactory::load($templatePath);

        // Получение активного листа (исправлено на getActiveSheet)
        $sheet = $spreadsheet->getActiveSheet();
        // Устанавливаем русскую локаль
        setlocale(LC_TIME, 'ru_RU.UTF-8', 'rus_RUS.UTF-8', 'russian');


        //НомерУПД
        $sheet->getCell('P1')->setValue($actVr['NUMBER']);

        //Дата УПД
        $sheet->getCell('Y1')->setValue($dateUpdRu);

        list($day, $month, $year) = explode(' ', $dateUpdRu);
        $sheet->getCell('O31')->setValue("« {$day} »   {$month}  {$year}  года");

        //К платежно-расчетному документу №
        $sheet->getCell('R9')->setValue($paydocs);

        //Документ об отгрузке
        $sheet->getCell('R10')->setValue("Универсальный передаточный документ, № {$actVr['NUMBER']} от {$dateUpd} г.");


        //Название компании
        $sheet->getCell('BE4')->setValue($company['NAME']);
        //Адрес компании
        $sheet->getCell('BE5')->setValue($company['RQ_ACCOUNTANT']);
        //ИНН/КПП
        $sheet->getCell('BE6')->setValue("{$company['RQ_INN']}/{$company['RQ_KPP']}");

        $sheet->getCell('AS40')->setValue("{$company['NAME']}, ИНН/КПП {$company['RQ_INN']}/{$company['RQ_KPP']}");

        //Получение договора
        $order = $actVrModel->getDogovor($dealId);
        if (!empty($order['number_client'])) {
            $order['NUMBER'] = $order['number_client'];
        }
        $orderDate = date('d.m.Y', strtotime($order['DATE']));
        $orderStr = "{$order['CONTRACT_TYPE']} {$order['NUMBER']} {$orderDate}";

        $sheet->getCell('T22')->setValue($orderStr);

        // Получение значения из ячейки наименование товара


        $protocolString = implode(', ', $protocolStringArr);

        $nameSale = "Лабораторные испытания строительных материалов. по протоколам {$protocolString}";
        $sheet->getCell('J15')->setValue($nameSale);

        //Данные о стоимости
        $requestData = $requestModel->getTzByDealId($dealId);

        //Цена (тариф) за единицу измерения
        $sheet->getCell('AD15')->setValue(number_format($requestData['price_discount'], 2, ',', ''));

        //Стоимость товаров (работ, услуг), имущественных прав без налога - всего
        $sheet->getCell('AN15')->setValue(number_format($requestData['price_discount'], 2, ',', ' '));
        $sheet->getCell('AN16')->setValue(number_format($requestData['price_discount'], 2, ',', ' '));

        //Сумма налога, предъявляемая покупателю
        $ndsRate = $this->getNdsPercent($requestData);
        $nds_mult = $ndsRate / 100;
        $NDS = $requestData['price_discount'] * $nds_mult;
        $sheet->getCell('BB15')->setValue(number_format($NDS, 2, ',', ''));
        $sheet->getCell('BB16')->setValue(number_format($NDS, 2, ',', ''));

        //Стоимость товаров (работ, услуг), имущественных прав с налогом всего
        $summNDS = $requestData['price_discount'] * (1 + $nds_mult);
        $sheet->getCell('BF15')->setValue(number_format($summNDS, 2, ',', ' '));
        $sheet->getCell('BF16')->setValue(number_format($summNDS, 2, ',', ' '));


        // Сохранение файла

        $writer = new Xlsx($spreadsheet);
        $fullPathFile = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/interim_archive_aktvr/{$dealId}/{$fileNames['en']}.xlsx";

        $dir = dirname($fullPathFile);
        if (!file_exists($dir)) {
            mkdir($dir, 0777, true);
        }

        $writer->save($fullPathFile);

        $fullPathPDFFile = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive_aktvr/{$dealId}/{$fileNames['en']}.pdf";
        $fullPathPDF = $_SERVER['DOCUMENT_ROOT'] . "/protocol_generator/archive_aktvr/{$dealId}/";

        if ($actNum != '' && $actNum != 'Ждем ответ от 1С') {

            $dir = dirname($fullPathPDFFile);
            if (!file_exists($dir)) {
                mkdir($dir, 0777, true);
            }

            // Сохранение в PDF
            $command = "libreoffice --headless --convert-to pdf --outdir " . escapeshellarg($fullPathPDF) . " " . escapeshellarg($fullPathFile);

            // Выполнение команды
            exec($command, $output, $returnCode);

            $originalFilename = pathinfo($fullPathFile, PATHINFO_FILENAME);
            $tempPdfPath = $fullPathPDF . DIRECTORY_SEPARATOR . $originalFilename . '.pdf';

            // Желаемое имя конечного файла (без расширения .pdf)

            $finalPdfPath = $fullPathPDF . DIRECTORY_SEPARATOR . $desiredFilename . '.pdf';

            // Переименовываем файл
            if (file_exists($tempPdfPath)) {
                rename($tempPdfPath, $finalPdfPath);
            }
        }

        //Скачиваем Excel
        if (file_exists($fullPathFile)) {
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . basename($fullPathFile) . '"');
            header('Content-Length: ' . filesize($fullPathFile));
            readfile($fullPathFile);
            exit;
        }
    }


    /**
     * @param $value - Одиночное значение или массив значений
     * @param int|null $decimals - Количество знаков после запятой (если null — без форматирования через number_format)
     * @return array|string|string[]
     */
    /**
     * Normdoc: собирается из списка условий (conditions_list).
     * Одно условие -> строка (как раньше), несколько -> массив строк по условиям.
     */
    public function buildNormDocValue(array $condList, array $condition = [])
    {
        if (empty($condList) && !empty($condition)) {
            $condList = [$condition];
        }
        $list = [];
        foreach ($condList as $c) {
            if (empty($c['reg_doc'])) {
                $list[] = '-';
                continue;
            }
            $list[] = $c['reg_doc']
                . (!empty($c['year']) ? '-' . $c['year'] : '')
                . (!empty($c['clause']) ? ' ' . $c['clause'] : '');
        }
        if (empty($list)) {
            return '-';
        }
        return count($list) === 1 ? $list[0] : $list;
    }

    /**
     * SpecificationTU: название показателя по каждому условию (conditions_list).
     * Одно условие -> строка (как раньше), несколько -> массив, выровненный с Normdoc.
     */
    public function buildSpecTuValue(array $condList, array $condition = [])
    {
        $single = !empty($condition['measured_properties_name']) ? $condition['measured_properties_name'] : '-';
        if (count($condList) < 2) {
            return $single;
        }
        $list = [];
        foreach ($condList as $c) {
            $list[] = !empty($c['measured_properties_name']) ? $c['measured_properties_name'] : '-';
        }
        return $list;
    }

    /**
     * Normval: нормативное значение по каждому условию (conditions_list).
     * Логика как в списочных ветках. Одно условие -> прежний $normval без изменений.
     */
    public function buildNormValValue(array $condList, $val, $key, $protocol, $resultValue, $normval)
    {
        if (count($condList) < 2) {
            return $normval;
        }

        $normativeValue = !empty($resultValue['normative_value'])
            ? trim(htmlspecialchars_decode($resultValue['normative_value']))
            : '-';
        $defaultNormval = ($protocol['DEAL_ID'] >= 1)
            ? ($val['normative_val'][$key] ?? '-')
            : $normativeValue;
        if (is_array($defaultNormval)) {
            $defaultNormval = $defaultNormval[0] ?? '-';
        }

        $raw = $val['normative_val_list'][$key] ?? [];
        if (empty($raw) && !empty($val['normative_val'][$key])) {
            $raw = $val['normative_val'][$key];
        }
        if (is_array($raw) && count($raw) === 1 && is_array($raw[0])) {
            $raw = $raw[0];
        }
        if (is_string($raw)) {
            $raw = [$raw];
        }
        if (!is_array($raw)) {
            $raw = [];
        }

        $list = [];
        foreach (array_values($condList) as $i => $c) {
            if (empty($c['is_manual']) && !empty($c['is_output'])) {
                $nv = !empty($c['norm_comment']) ? $c['norm_comment'] : '-';
            } else {
                $nv = $raw[$i] ?? $defaultNormval;
                $nv = ($nv === null || $nv === '') ? '-' : $nv;
            }
            $list[] = $nv;
        }
        return $list;
    }

    /** Normdoc для прямого вывода в ячейку: массив склеиваем переносами. */
    public function normDocToText($v)
    {
        if (is_array($v)) {
            $v = array_values(array_filter(array_map('strval', $v), static fn($x) => $x !== ''));
            return $v ? implode('<w:br/>', $v) : '-';
        }
        return ($v === null || $v === '') ? '-' : $v;
    }

    /**
     * Join document values while accepting either an array or a single scalar.
     * Some result types store one measurement as a scalar and others as a list.
     */
    private function joinDocumentValues($values, string $separator): string
    {
        if ($values === null || $values === '' || $values === []) {
            return '-';
        }

        if (is_array($values)) {
            $values = array_values(array_filter($values, static function ($value) {
                return $value !== null && $value !== '';
            }));
            return $values ? implode($separator, array_map('strval', $values)) : '-';
        }

        return is_scalar($values) ? (string)$values : '-';
    }

    public function formatNumber($value, ?int $decimals = null)
    {
        if (is_array($value)) {
            return array_map(function ($item) use ($decimals) {
                return $this->formatNumber($item, $decimals);
            }, $value);
        }

        if (is_numeric($value)) {
            $floatValue = (float)$value;
            if ($decimals !== null) {
                return number_format($floatValue, $decimals, ',', '');
            }
            return str_replace('.', ',', (string)$value);
        }

        // Если значение не распознано как число, но может содержать числа в виде строки (например: "1,234.56")
        $normalized = str_replace(',', '.', (string)$value);
        if (is_numeric($normalized)) {
            $floatValue = (float)$normalized;
            if ($decimals !== null) {
                return number_format($floatValue, $decimals, ',', '');
            }
            return str_replace('.', ',', (string)$normalized);
        }

        return str_replace('.', ',', (string)$value);
    }

    /**
     * @param array $requestData
     */
    public function saveRequestTo1C(array $requestData)
    {
        // Получаем текущие запросы
        $currentRequest = $this->DB->Query("SELECT REQ FROM `REQUESTS_FOR_1C` WHERE `ID` = 1")->Fetch();

        // Подготавливаем массив запросов
        $requests = [];
        if (!empty($currentRequest['REQ'])) {
            $requests = unserialize($currentRequest['REQ']);
        }

        // Добавляем новый запрос
        if (!isset($requests['requests'])) {
            $requests['requests'] = [];
        }

        $requests['requests'][] = $requestData;

        // Сохраняем обновленные данные
        //        $this->pre($requests);
        $serializedData = $this->DB->ForSql(serialize($requests));
        $this->DB->Query("UPDATE `REQUESTS_FOR_1C` SET `REQ` = '{$serializedData}' WHERE `ID` = 1");
    }
}