<?php

namespace App\Support\Security;

use Illuminate\Support\Facades\Cache;

/** robots.txt check for pages fetched from Laravel (longest matching rule wins, RFC 9309). */
final class Robots
{
    public static function allows(string $url): bool
    {
        $p = parse_url($url);
        $origin = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
        $robots = Cache::remember('robots:'.md5($origin), now()->addDay(), function () use ($origin) {
            $res = SafeFetcher::get($origin.'/robots.txt', respectRobots: false);
            if (($res['status'] ?? 0) >= 500) {
                return "User-agent: *\nDisallow: /"; // server error: stay away for now
            }

            return $res['status'] === 200 ? (string) $res['body'] : '';
        });
        $agent = strtolower(explode('/', (string) config('seo.crawler.user_agent'))[0]);

        return self::permits($robots, ($p['path'] ?? '/').(isset($p['query']) ? '?'.$p['query'] : ''), $agent);
    }

    public static function permits(string $robots, string $path, string $agent): bool
    {
        $groups = [];
        $current = [];
        $inRules = false;
        foreach (preg_split('/\r?\n/', $robots) as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line));
            if (! preg_match('/^(user-agent|allow|disallow)\s*:\s*(.*)$/i', $line, $m)) {
                continue;
            }
            $key = strtolower($m[1]);
            if ($key === 'user-agent') {
                $current = $inRules ? [] : $current;
                $inRules = false;
                $current[] = strtolower($m[2]);

                continue;
            }
            $inRules = true;
            foreach ($current as $ua) {
                $groups[$ua][] = [$key === 'allow', $m[2]];
            }
        }

        $best = [0, true];
        foreach ($groups[strtolower($agent)] ?? $groups['*'] ?? [] as [$allow, $rule]) {
            if ($rule === '') {
                continue;
            }
            $regex = '#^'.str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '#')).'#';
            if (preg_match($regex, $path) && (strlen($rule) > $best[0] || (strlen($rule) === $best[0] && $allow))) {
                $best = [strlen($rule), $allow];
            }
        }

        return $best[1];
    }
}
