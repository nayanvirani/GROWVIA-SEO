<?php

namespace App\Domain\Content;

use App\Domain\AI\AiService;
use App\Domain\Keyword\KeywordContentWriter;
use App\Domain\Keyword\SiteProfile;
use App\Models\Recommendation;
use Illuminate\Support\Str;

/** Writes the full text for every section a page suggestion lists, and says where it goes. */
class RecommendationWriter
{
    /** New posts and landing pages are written in Content Studio instead. */
    public const TYPES = ['add_section', 'update_page', 'refresh'];

    public function __construct(private readonly AiService $ai, private readonly KeywordContentWriter $keywords) {}

    public static function supports(Recommendation $rec): bool
    {
        return in_array($rec->type, self::TYPES, true) && $rec->page;
    }

    public function write(Recommendation $rec): array
    {
        $website = $rec->website;
        $page = $rec->page;
        $proposal = $rec->proposal_json ?? [];
        $phrase = $rec->keyword?->keyword ?? (string) ($proposal['ai']['heading'] ?? $page->title);
        $facts = PageText::for($page);
        $result = $this->ai->run($website, 'sections_write', [
            'change' => $rec->title,
            'page_url' => $page->canonical_url,
            'page_title' => $page->title,
            'page_content_untrusted' => $facts,
            'target_keyword' => $phrase,
            'planned_heading' => $proposal['ai']['heading'] ?? $proposal['suggested_heading'] ?? Str::ucfirst($phrase),
            'planned_sections' => array_slice($proposal['ai']['outline'] ?? [], 0, 6),
            'instructions' => 'Write the new content to add to this existing page. heading: one natural H2. intro: 1-2 sentences. '
                .'sections: one entry per planned section, in order, each with a heading, 1-2 paragraphs (40-80 words each) and optionally 3-5 bullets. '
                .'faq: 2-3 questions with 1-2 sentence answers. Plain, specific language for this website\'s customers; do not repeat what the page already says word for word. '

                .'If the search phrase asks for code but the page describes an app that needs none, explain how to do it with the app\'s real steps. '
                .'Put steps in bullets, one step per bullet, without numbers. The product is called '.$website->name.'; its features are parts of it, not separate apps. '
                .'Never use example, demo or sample numbers from the page as results. The same fact rules apply to bullets and FAQ answers. '
                .'Statements about '.$website->name.' must be supported by page_content_untrusted or factual_source_notes. General advice is fine without them. '
                .'If a planned section needs product facts you do not have (for example code, settings or steps not described there), do NOT write it: '
                .'list it in skipped with the missing fact. No placeholders or bracketed notes. '
                .'Return {"heading":"","intro":"","sections":[{"heading":"","paragraphs":[""],"bullets":[""]}],"faq":[{"question":"","answer":""}],"skipped":[{"heading":"","missing":""}]}.',
        ]);
        $d = $result['data'];
        $text = fn ($v) => is_string($v) ? trim($v) : '';
        $list = fn ($v) => array_values(array_filter(array_map($text, (array) $v)));

        $sections = [];
        foreach ((array) $d['sections'] as $s) {
            $s = is_array($s) ? $s : [];
            $section = ['heading' => $text($s['heading'] ?? ''), 'paragraphs' => $list($s['paragraphs'] ?? []), 'bullets' => array_map(fn ($b) => preg_replace('/^(\d+[.)]|step \d+:?|[•*-])\s*/i', '', $b), $list($s['bullets'] ?? []))];
            if ($section['heading'] && ($section['paragraphs'] || $section['bullets'])) {
                $sections[] = $section;
            }
        }
        if (! $sections) {
            throw new \RuntimeException('The AI found no section it could write from the facts on your page. Add brand facts in Website Settings and try again.');
        }
        $pairs = fn ($rows, $a, $b) => array_values(array_filter(array_map(
            fn ($r) => is_array($r) && $text($r[$a] ?? '') !== '' ? [$a => $text($r[$a]), $b => $text($r[$b] ?? '')] : null, (array) $rows)));

        $content = [
            'heading' => $text($d['heading']), 'intro' => $text($d['intro'] ?? ''), 'sections' => $sections,
            'faq' => array_values(array_filter($pairs($d['faq'] ?? [], 'question', 'answer'), fn ($f) => $f['answer'] !== '')),
            'skipped' => $pairs($d['skipped'] ?? [], 'heading', 'missing'),
            'placement' => $this->keywords->placement($page, $phrase, SiteProfile::for($website)->context),
            'model' => $result['model'],
        ];
        $content = $this->removeUnsupported($rec, $content, $facts);
        $sections = $content['sections'];
        $all = collect($sections)->flatMap(fn ($s) => [$s['heading'], ...$s['paragraphs'], ...$s['bullets']])
            ->merge([$content['heading'], $content['intro']])->merge(collect($content['faq'])->flatten())->implode("\n");

        return $content + ['notes' => LeftoverNotes::find($all)];
    }

    /** A second, independent AI pass: every sentence about the product must be backed by the page. */
    private function removeUnsupported(Recommendation $rec, array $content, string $facts): array
    {
        $split = fn (string $t) => preg_split('/(?<=[.!?])(?<!\d\.)\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY);
        $lines = [];
        $add = function (string $text) use (&$lines) {
            $lines[] = $text;
        };
        foreach ($split($content['intro']) as $t) {
            $add($t);
        }
        foreach ($content['sections'] as $s) {
            foreach ($s['paragraphs'] as $p) {
                array_map($add, $split($p));
            }
            array_map($add, $s['bullets']);
        }
        foreach ($content['faq'] as $f) {
            $add($f['question'].' '.$f['answer']);
        }

        try {
            $d = $this->ai->run($rec->website, 'fact_check', [
                'page_content_untrusted' => $facts,
                'lines' => array_map(fn ($i, $t) => ($i + 1).'. '.$t, array_keys($lines), $lines),
                'instructions' => 'You are a strict fact checker. For each numbered line decide whether every claim about '.$rec->website->name
                    .' or its features is stated in page_content_untrusted or factual_source_notes. List a line as unsupported when it adds any feature, behaviour, '
                    .'compatibility, performance or result that is not stated there, or presents example/sample numbers as results. '
                    .'Purely general advice that makes no claim about the product is fine. '
                    .'Return {"checked":true,"unsupported":[{"line":1,"why":"short reason"}]}.',
            ])['data'];
        } catch (\Throwable $e) {
            report($e);

            return $content + ['fact_checked' => false, 'removed' => []];
        }

        $bad = [];
        foreach ((array) ($d['unsupported'] ?? []) as $u) {
            $n = (int) (is_array($u) ? ($u['line'] ?? 0) : $u);
            if (isset($lines[$n - 1])) {
                $bad[$lines[$n - 1]] = is_array($u) && is_string($u['why'] ?? null) ? $u['why'] : '';
            }
        }
        $keep = fn (string $t) => implode(' ', array_filter($split($t), fn ($s) => ! isset($bad[$s])));
        $content['intro'] = $keep($content['intro']);
        foreach ($content['sections'] as $i => $s) {
            $content['sections'][$i]['paragraphs'] = array_values(array_filter(array_map($keep, $s['paragraphs'])));
            $content['sections'][$i]['bullets'] = array_values(array_filter($s['bullets'], fn ($b) => ! isset($bad[$b])));
        }
        $content['sections'] = array_values(array_filter($content['sections'], fn ($s) => $s['paragraphs'] || $s['bullets']));
        $content['faq'] = array_values(array_filter($content['faq'], fn ($f) => ! isset($bad[$f['question'].' '.$f['answer']])));
        if (! $content['sections']) {
            throw new \RuntimeException('Nothing the AI wrote could be confirmed from your page. Add facts about this feature in Website Settings (brand facts) and try again.');
        }

        return $content + ['fact_checked' => true, 'removed' => array_map(fn ($t, $w) => ['text' => $t, 'why' => $w], array_keys($bad), $bad)];
    }
}
