<?php

/**
 * @copyright HELPLINE
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use DOMDocument;
use DOMXPath;
use GlpiPlugin\Uxconnector\Application\Sync\Transform\FieldTransformInterface;

/** Preserve readable ticket text without importing active HTML or inline media. */
final class IvantiTextTransform implements FieldTransformInterface
{
    public function name(): string
    {
        return 'ivanti_text';
    }

    public function apply(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '';
        }

        $document = new DOMDocument();
        // Keep the parser offline. The UTF-8 declaration also preserves non-Latin text.
        if (!$document->loadHTML(
            '<?xml encoding="UTF-8"><html><body>' . $value . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        )) {
            throw new \RuntimeException('Unreadable Ivanti text.');
        }
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('//script|//style|//iframe|//object|//embed|//template|//svg|//math|//img|//video|//audio') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach ($xpath->query('//br|//p|//div|//li|//tr') ?: [] as $node) {
            $node->appendChild($document->createTextNode("\n"));
        }
        $text = trim($document->textContent);
        return $text === '' ? '' : nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }
}
