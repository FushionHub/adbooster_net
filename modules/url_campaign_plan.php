<?php
declare(strict_types=1);

/**
 * URL-to-Campaign plan builder ("magic onboarding", spec §4.1).
 *
 * Turns scraped brand context (title / description / page text, or text
 * extracted from an uploaded PDF brief) into a reviewable draft pack:
 * one multi-channel ad draft (headline, primary text, CTA, landing URL),
 * a 30-day organic calendar of captions, and a WhatsApp / comment-to-DM
 * lead script. Deterministic templates over the scraped words — never
 * invented metrics, prices or claims; the user edits everything before
 * launching through Zernio. When AIEngine text is configured the
 * onboarding page may polish copy, but this module works without it.
 */
final class UrlCampaignPlan
{
    private const STOPWORDS = [
        'the','and','for','with','you','your','are','our','this','that','from','have','will','can','all','any',
        'https','http','www','com','net','org','youre','they','them','then','than','into','over','under','more',
        'most','best','when','what','which','while','about','there','their','been','were','was','has','had','not',
        'but','also','just','like','made','make','get','got','one','two','new','now','via','per','shows','show',
    ];

    /** Top content keywords (length >= 4, stopwords removed). */
    public static function keywords(string $text, int $limit = 8): array
    {
        $words = preg_split('/[^a-z]+/', strtolower($text)) ?: [];
        $counts = [];
        foreach ($words as $w) {
            if (strlen($w) < 4 || in_array($w, self::STOPWORDS, true)) {
                continue;
            }
            $counts[$w] = ($counts[$w] ?? 0) + 1;
        }
        arsort($counts);
        return array_slice(array_keys($counts), 0, max(1, $limit));
    }

    /**
     * Best-effort text extraction from a PDF brief (no ZipArchive needed):
     * inflates FlateDecode streams and pulls Tj/TJ text-showing strings.
     * Returns '' when the file cannot be read as text — callers must
     * report that honestly instead of pretending to parse it.
     */
    public static function extractPdfText(string $path): string
    {
        if ($path === '' || !is_readable($path)) {
            return '';
        }
        $raw = (string)file_get_contents($path);
        if ($raw === '' || !str_contains($raw, '%PDF')) {
            return '';
        }
        $texts = [];
        if (preg_match_all('/stream\r?\n(.*?)endstream/s', $raw, $m)) {
            foreach ($m[1] as $stream) {
                $decoded = @gzuncompress($stream);
                if ($decoded === false) {
                    $decoded = @gzinflate($stream);
                }
                if ($decoded === false) {
                    $decoded = $stream;
                }
                if (preg_match_all('/\((?:[^()\\\\]|\\\\.)*\)\s*(?:Tj|\')/', $decoded, $tm)) {
                    foreach ($tm[0] as $t) {
                        $s = trim((string)(substr($t, 1, strpos($t, ')') - 1) ?? ''));
                        $s = str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $s);
                        if ($s !== '') {
                            $texts[] = $s;
                        }
                    }
                }
            }
        }
        $text = trim(implode(' ', $texts));
        return mb_strlen($text) > 20000 ? mb_substr($text, 0, 20000) : $text;
    }

    /**
     * Build the draft pack from scraped context.
     *
     * @return array{source_url:string,brand_title:string,keywords:string[],
     *   headline:string,primary_text:string,call_to_action:string,
     *   calendar:array<int,array{day:int,date:string,caption:string}>,
     *   whatsapp_script:string,comment_dm_keywords:string[]}
     */
    public static function buildPlan(string $url, string $title, string $description, string $content): array
    {
        $brand = trim($title) !== '' ? trim($title) : (parse_url($url, PHP_URL_HOST) ?: 'Your brand');
        $desc = trim($description);
        $keywords = self::keywords($desc . ' ' . $content);
        $kwPhrase = $keywords !== [] ? implode(', ', array_slice($keywords, 0, 3)) : 'your offer';
        $promise = $desc !== '' ? mb_substr($desc, 0, 180) : "Discover {$kwPhrase} built for people who want results without the stress.";

        $headline = mb_substr("{$brand}: " . ucfirst($kwPhrase) . ", done right", 0, 150);
        $primary = mb_substr($promise . ' Tap to learn more and get started today.', 0, 500);

        $hooks = [
            "Stop scrolling — {$kwPhrase} that actually works. Here's how {$brand} does it:",
            "Three things nobody tells you about {$kwPhrase} (number 2 will surprise you):",
            "We built {$brand} for people tired of guessing. Start with this:",
            "POV: you finally found {$kwPhrase} that fits your life. This is that:",
            "Don't choose {$kwPhrase} until you read this:",
            "A quick honest look at {$kwPhrase} from {$brand} — what works, what doesn't:",
            "Your week called — it wants better {$kwPhrase}. Here's the plan:",
        ];
        $calendar = [];
        for ($day = 1; $day <= 30; $day++) {
            $caption = $hooks[($day - 1) % count($hooks)]
                . ' ' . mb_substr($promise, 0, 140)
                . ' Link in bio to learn more.';
            $calendar[] = [
                'day' => $day,
                'date' => date('Y-m-d', strtotime("+{$day} days")),
                'caption' => mb_substr($caption, 0, 600),
            ];
        }

        return [
            'source_url' => $url,
            'brand_title' => $brand,
            'keywords' => $keywords,
            'headline' => $headline,
            'primary_text' => $primary,
            'call_to_action' => 'LEARN_MORE',
            'calendar' => $calendar,
            'whatsapp_script' => "Hi! Thanks for your interest in {$brand}. {$kwPhrase} — happy to help. What would you like to know first: pricing, availability, or how it works?",
            'comment_dm_keywords' => ['PRICE', 'LINK', 'INFO'],
        ];
    }
}
