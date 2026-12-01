<?php

namespace App\Domain\Content;

use App\Domain\Crawl\CrawlSignature;
use App\Models\WebsitePage;
use App\Support\Security\SafeFetcher;
use Illuminate\Support\Str;

/**
 * The readable content of a page, without menus and footers. The stored crawl excerpt starts with the
 * whole navigation, so an AI given only its first part never sees what the page actually says.
 */
final class PageText
{
    public static function for(WebsitePage $page, int $limit = 5000): string
    {
        $res = SafeFetcher::get($page->canonical_url, ownSiteHeaders: $page->website ? CrawlSignature::headers($page->website) : []);
        $text = $res['status'] === 200 && $res['html'] ? self::extract($res['html']) : '';

        return Str::limit(str_word_count($text) >= 40 ? $text : (string) $page->text_excerpt, $limit);
    }

    public static function extract(string $html): string
    {
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($doc);
        foreach (iterator_to_array($xpath->query('//script|//style|//noscript|//template|//svg|//form|//nav|//footer|//body/header|//body/*/header|//*[@role="navigation" or @aria-hidden="true"]')) as $node) {
            $node->parentNode?->removeChild($node);
        }
        $root = $xpath->query('//main')->item(0) ?? $xpath->query('//body')->item(0);
        if (! $root) {
            return '';
        }
        // Keep words of neighbouring blocks apart and headings recognisable.
        foreach (iterator_to_array($xpath->query('.//h1|.//h2|.//h3|.//p|.//li|.//div|.//section|.//td|.//br', $root)) as $node) {
            $node->parentNode?->insertBefore($doc->createTextNode(in_array($node->nodeName, ['h1', 'h2', 'h3'], true) ? "\n## " : "\n"), $node);
        }

        return trim(preg_replace(['/[^\S\n]+/u', '/\s*\n\s*/u'], [' ', "\n"], $root->textContent));
    }
}
