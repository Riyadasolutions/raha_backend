<?php

namespace App\Support;

/**
 * English wording for the texts the SERVER writes (messages of refusals and validation, notification titles, audit actions and record
 * types), so the English interface needs no per-wording update in the app.
 *
 * Arabic stays the stored source of truth; English is looked up when a row or a response is presented. A text carrying a value
 * (a letter number, a count, a nested reason) is matched by a template with {x} in database/seed-data/i18n_en.json; the captured
 * values are translated too when they are Arabic. Unknown text yields null: the caller keeps the Arabic and the interface falls back
 * to its own dictionary.
 */
class Translator
{
    /** @var array<string, string>|null exact + normalised keys */
    private static ?array $exact = null;

    /** @var list<array{0: string, 1: string}>|null [regex, english template] */
    private static ?array $templates = null;

    /** Lower-noise form of a text: no diacritics / tatweel / invisible marks, one dash kind, one space kind, no final punctuation. */
    public static function normalise(string $t): string
    {
        $t = preg_replace('/[\x{064B}-\x{065F}\x{0640}\x{200B}-\x{200F}\x{061C}]/u', '', $t) ?? $t;
        $t = str_replace(['—', '–', '‑'], '-', $t);
        $t = preg_replace('/[\s.!،؛:…]+$/u', '', $t) ?? $t;

        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    private static function load(): void
    {
        if (self::$exact !== null) {
            return;
        }
        self::$exact = [];
        self::$templates = [];
        foreach ((array) raha('i18n_en', []) as $ar => $en) {
            if (str_contains($ar, '{x}')) {
                $re = '/^'.str_replace(preg_quote('{x}', '/'), '(.+?)', preg_quote(self::normalise($ar), '/')).'$/u';
                self::$templates[] = [$re, $en];

                continue;
            }
            self::$exact[$ar] = $en;
            self::$exact[self::normalise($ar)] ??= $en;
        }
        // Longer (more specific) templates first.
        usort(self::$templates, fn ($a, $b) => strlen($b[0]) <=> strlen($a[0]));
    }

    /** English for an Arabic server text, or null when none is known. */
    public static function en(?string $ar): ?string
    {
        if ($ar === null || trim($ar) === '' || ! preg_match('/\p{Arabic}/u', $ar)) {
            return null;
        }
        self::load();
        if (isset(self::$exact[$ar])) {
            return self::$exact[$ar];
        }
        $n = self::normalise($ar);
        if (isset(self::$exact[$n])) {
            return self::$exact[$n];
        }
        foreach (self::$templates as [$re, $en]) {
            if (preg_match($re, $n, $m)) {
                array_shift($m);
                $i = 0;

                return preg_replace_callback('/\{x\}/', function () use (&$i, $m) {
                    $v = $m[$i++] ?? '';

                    return self::en($v) ?? $v;
                }, $en);
            }
        }

        return null;
    }

    public static function forget(): void
    {
        self::$exact = self::$templates = null;
    }
}
