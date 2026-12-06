<?php

declare(strict_types=1);

/**
 * Formatierter Text der Notizen (Seitenleiste): HTML aus dem Editor auf eine kleine Auswahl bereinigen.
 * Erlaubt: Absätze/Zeilen (p, div, br), fett, kursiv, unterstrichen, durchgestrichen, Listen und Links (http, https, mailto).
 * Unbekannte Elemente werden ausgepackt (ihr Text bleibt), Skripte und Ähnliches samt Inhalt entfernt, alle Attribute
 * außer href an Links verworfen.
 */
final class NoteHtml
{
    public const MAX_BYTES = 200_000;

    private const KEEP = ['p', 'div', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'ul', 'ol', 'li', 'a'];
    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'head', 'title', 'template', 'svg', 'math',
                          'noscript', 'textarea', 'select', 'button', 'input', 'img', 'video', 'audio', 'form', 'link', 'meta'];

    public static function clean(string $html): string
    {
        if (strlen($html) > self::MAX_BYTES) throw new HttpError(422, 'Die Notiz ist zu lang');
        if (trim($html) === '') return '';

        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="note-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $dom->getElementById('note-root');
        if (!$root) return '';
        self::walk($root);

        $out = '';
        foreach ($root->childNodes as $child) $out .= $dom->saveHTML($child);
        // nur Leerraum bzw. leere Absätze: als leer speichern
        return trim(strip_tags($out)) === '' ? '' : $out;
    }

    private static function walk(DOMNode $node): void
    {
        // rückwärts, weil Kinder entfernt bzw. ausgepackt werden
        for ($child = $node->lastChild; $child; $child = $prev) {
            $prev = $child->previousSibling;
            if ($child instanceof DOMText) continue;
            if (!$child instanceof DOMElement) { $node->removeChild($child); continue; }   // Kommentare, Anweisungen
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP, true)) { $node->removeChild($child); continue; }
            self::walk($child);
            if (!in_array($tag, self::KEEP, true)) {
                while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                $node->removeChild($child);
                continue;
            }
            $href = $tag === 'a' ? trim($child->getAttribute('href')) : '';
            while ($child->attributes->length) $child->removeAttribute($child->attributes->item(0)->nodeName);
            if ($tag === 'a') {
                if (preg_match('~^(https?://|mailto:)~i', $href)) $child->setAttribute('href', $href);
                else { while ($child->firstChild) $node->insertBefore($child->firstChild, $child); $node->removeChild($child); }
            }
        }
    }
}
