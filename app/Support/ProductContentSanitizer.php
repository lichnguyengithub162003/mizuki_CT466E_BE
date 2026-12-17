<?php

namespace App\Support;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;

class ProductContentSanitizer
{
    /** @var list<string> */
    private const ALLOWED_TAGS = [
        'img', 'a', 'u', 'blockquote',
        'p',
        'br',
        'strong',
        'b',
        'em',
        'i',
        'ul',
        'ol',
        'li',
        'h2',
        'h3',
        'h4',
        'table',
        'thead',
        'tbody',
        'tr',
        'th',
        'td',
    ];

    /** @var list<string> */
    private const REMOVED_WITH_CONTENT = [
        'script',
        'style',
        'iframe',
        'object',
        'embed',
    ];

    public function sanitize(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return $html;
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="mizuki-import-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementById('mizuki-import-root');

        if (! $root instanceof DOMElement) {
            return null;
        }

        $this->sanitizeChildren($root);
        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $document->saveHTML($child);
        }

        return trim($output);
    }

    private function sanitizeChildren(DOMNode $parent): void
    {
        foreach (iterator_to_array($parent->childNodes) as $child) {
            if ($child instanceof DOMComment) {
                $parent->removeChild($child);

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::REMOVED_WITH_CONTENT, true)) {
                $parent->removeChild($child);

                continue;
            }

            $this->sanitizeChildren($child);

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                while ($child->firstChild !== null) {
                    $parent->insertBefore($child->firstChild, $child);
                }

                $parent->removeChild($child);

                continue;
            }

            $attributes = [];
            if ($tag === 'img') {
                $url = trim($child->getAttribute('src'));
                if (! preg_match('~^https?://~i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
                    $parent->removeChild($child);

                    continue;
                }
                $attributes = ['src' => $url, 'alt' => mb_substr($child->getAttribute('alt'), 0, 255)];
                $width = $child->getAttribute('width');
                if (in_array($width, ['25%', '50%', '75%', '100%'], true)) {
                    $attributes['width'] = $width;
                }
                $align = $child->getAttribute('data-align');
                if (in_array($align, ['left', 'center', 'right'], true)) {
                    $attributes['data-align'] = $align;
                }
            }
            if ($tag === 'a' && preg_match('~^(https?://|mailto:|tel:)~i', trim($child->getAttribute('href')))) {
                $attributes['href'] = $child->getAttribute('href');
            }
            $class = $child->getAttribute('class');
            if (in_array($class, ['ql-align-center', 'ql-align-right', 'ql-align-justify'], true)) {
                $attributes['class'] = $class;
            }
            while ($child->attributes->length > 0) {
                $attribute = $child->attributes->item(0);

                if ($attribute !== null) {
                    $child->removeAttributeNode($attribute);
                }
            }
            foreach ($attributes as $name => $value) {
                $child->setAttribute($name, $value);
            }
        }
    }
}
