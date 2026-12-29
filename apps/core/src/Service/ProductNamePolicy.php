<?php
namespace App\Service;

final class ProductNamePolicy
{
    public static function forbidden(string $name, string $allowed = '-/.,()%+'): string
    {
        preg_match_all('/[^\p{L}\p{N}\s'.preg_quote($allowed, '/').']/u', $name, $matches);
        return implode(' ', array_unique($matches[0]));
    }
    public static function fingerprint(string $name): string
    {
        $name = \Normalizer::normalize(mb_strtolower($name), \Normalizer::FORM_D) ?: $name;
        $name = preg_replace('/\p{Mn}/u', '', $name);
        $words = preg_split('/[^\p{L}\p{N}]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        sort($words, SORT_STRING);
        return implode(' ', $words);
    }
    public static function similarity(string $left, string $right): int
    {
        $left = mb_substr(self::fingerprint($left), 0, 200);
        $right = mb_substr(self::fingerprint($right), 0, 200);
        if ($left === '' || $right === '') return 0;
        if ($left === $right) return 100;
        similar_text($left, $right, $score);
        return (int) round($score);
    }
}
