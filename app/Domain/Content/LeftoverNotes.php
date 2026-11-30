<?php

namespace App\Domain\Content;

/** Notes the AI leaves for the editor ("[Human Review Required: ...]"). They must never reach readers. */
final class LeftoverNotes
{
    private const PHRASES = 'human review|needs human|editor(ial|\'s)? note|insert (verified|approved|your|actual|specific|real)|to be (verified|confirmed)|approved documentation|verified documentation|offline demo text';

    /** @return list<string> */
    public static function find(string $markdown): array
    {
        // Code and real links/images/footnotes/checkboxes may legitimately contain brackets.
        $text = preg_replace(['/```.*?```/s', '/`[^`\n]*`/', '/!?\[[^\]\n]*\]\([^)\n]*\)/'], ' ', $markdown);
        $found = [];
        if (preg_match_all('/\[(?!\^|\d+\]|[ xX]\])[^\]\n]{3,}\](?![\[:])/', $text, $m)) {
            $found = $m[0];
        }
        foreach (preg_split('/\n+/', $text) as $line) {
            if (preg_match('/\b('.self::PHRASES.')\b/i', $line)) {
                $found[] = trim($line);
            }
        }

        return array_values(array_unique(array_map(fn ($f) => mb_substr($f, 0, 160), $found)));
    }

    /** Remove paragraphs that are nothing but such a note. Notes inside a sentence stay for a person to fix. */
    public static function strip(string $markdown): string
    {
        $note = '/^[>\s*_]*(\[[^\]\n]*\b('.self::PHRASES.')\b[^\]\n]*\]|editor(ial|\'s)? note:[^\n]*)[\s*_.]*$/im';

        return trim(preg_replace("/\n{3,}/", "\n\n", preg_replace($note, '', $markdown)));
    }
}
