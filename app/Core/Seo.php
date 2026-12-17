<?php

/**
 * Search-result (SEO) rules for product pages, in one place so the page, the server and CSV import agree.
 *
 * Lengths are counted in CHARACTERS (not words):
 *  - Google shows about 60 characters of a page title and about 160 of a description; more is cut off with "...".
 *  - Shopify itself refuses a title over 70 and a description over 320 characters, so those are the hard limits here.
 *  Between the two numbers you get a warning (the text still saves); above the hard limit it is an error and does not save.
 */
final class Seo
{
    public const TITLE_MIN = 30,  TITLE_WARN = 60,  TITLE_MAX = 70;
    public const DESC_MIN  = 70,  DESC_WARN  = 160, DESC_MAX  = 320;

    public static function limits(): array
    {
        return [
            'titleMin' => self::TITLE_MIN, 'titleWarn' => self::TITLE_WARN, 'titleMax' => self::TITLE_MAX,
            'descMin'  => self::DESC_MIN,  'descWarn'  => self::DESC_WARN,  'descMax'  => self::DESC_MAX,
        ];
    }

    /** @return array{level: string, message: string, length: int}  level: empty | short | good | long | over */
    public static function check(string $text, string $kind): array
    {
        $length = mb_strlen($text);
        [$min, $warn, $max, $name] = $kind === 'title'
            ? [self::TITLE_MIN, self::TITLE_WARN, self::TITLE_MAX, 'title']
            : [self::DESC_MIN, self::DESC_WARN, self::DESC_MAX, 'description'];

        if ($length === 0) {
            return ['level' => 'empty', 'length' => 0, 'message' => "No meta $name yet. Search engines will make one up."];
        }
        if ($length > $max) {
            return ['level' => 'over', 'length' => $length, 'message' => "Over the limit by " . ($length - $max) . " characters (max $max). Shorten it to save."];
        }
        if ($length > $warn) {
            return ['level' => 'long', 'length' => $length, 'message' => "Too long: Google will cut it off after $warn characters (" . ($length - $warn) . " extra)."];
        }
        if ($length < $min) {
            return ['level' => 'short', 'length' => $length, 'message' => "A bit short: aim for $min to $warn characters."];
        }

        return ['level' => 'good', 'length' => $length, 'message' => 'Good length.'];
    }

    /** 0 to 100: 25 points each for a title, a title of good length, a description, a description of good length. */
    public static function score(?string $title, ?string $description): int
    {
        $t = self::check((string) $title, 'title')['level'];
        $d = self::check((string) $description, 'description')['level'];

        return ($t !== 'empty' ? 25 : 0) + ($t === 'good' ? 25 : 0) + ($d !== 'empty' ? 25 : 0) + ($d === 'good' ? 25 : 0);
    }

    /** How many things need attention (empty, too short, too long, over). */
    public static function issues(?string $title, ?string $description): int
    {
        return (self::check((string) $title, 'title')['level'] !== 'good' ? 1 : 0)
             + (self::check((string) $description, 'description')['level'] !== 'good' ? 1 : 0);
    }

    /** A web address piece: "Cotton Romper (Blue)" becomes "cotton-romper-blue". */
    public static function handle(string $text): string
    {
        $text = strtolower(trim($text));
        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';

        return mb_substr(trim($text, '-'), 0, 200);
    }

    /** Cuts text at a word boundary so it fits, adding "..." only when something was removed. */
    public static function cut(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($text)) ?? '');

        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $short = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($short, ' ');

        return rtrim(($space !== false && $space > $max * 0.6 ? mb_substr($short, 0, $space) : $short), " ,.;:-") . '…';
    }

    /** Draft meta title: product name plus the store name, kept within the good length. */
    public static function suggestTitle(string $name, string $store): string
    {
        $name = trim($name);
        $full = $store !== '' ? "$name | $store" : $name;

        return mb_strlen($full) <= self::TITLE_WARN ? $full : self::cut($name, self::TITLE_WARN);
    }

    /** Draft meta description from the product description (or the name when there is none). */
    public static function suggestDescription(string $description, string $name, string $store): string
    {
        $base = trim(strip_tags($description));
        if ($base === '') {
            $base = "Buy $name" . ($store !== '' ? " from $store" : '') . '. Quality you can trust, delivered to your door.';
        }

        return self::cut($base, self::DESC_WARN);
    }
}
