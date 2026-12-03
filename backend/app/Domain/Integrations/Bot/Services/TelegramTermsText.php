<?php

namespace App\Domain\Integrations\Bot\Services;

/** The same small Telegram terms entity set used by the bot and editor preview. */
class TelegramTermsText
{
    public static function plain(string $source): ?string
    {
        preg_match_all('~</?(?:b|i)>|<blockquote expandable>|</blockquote>~', $source, $matches);
        $stack = [];
        foreach ($matches[0] as $tag) {
            $name = str_contains($tag, 'blockquote') ? 'blockquote' : trim($tag, '</>');
            if (str_starts_with($tag, '</')) {
                if (array_pop($stack) !== $name) {
                    return null;
                }
            } else {
                if ($name === 'blockquote' && $stack !== []) {
                    return null;
                }
                $stack[] = $name;
            }
        }
        if ($stack !== []) {
            return null;
        }

        $plain = preg_replace('~</?(?:b|i)>|<blockquote expandable>|</blockquote>~', '', $source) ?? $source;

        return preg_replace_callback('/&(?:amp|lt|gt|quot|#\d+|#x[\da-f]+);/i', function (array $match): string {
            $entity = $match[0];
            $named = ['&amp;' => '&', '&lt;' => '<', '&gt;' => '>', '&quot;' => '"'];
            if (isset($named[$entity])) {
                return $named[$entity];
            }
            if ($entity[1] !== '#') {
                return $entity;
            }
            $code = strtolower($entity[2]) === 'x'
                ? hexdec(substr($entity, 3, -1)) : (float) substr($entity, 2, -1);

            return $code > 0 && $code <= 0x10FFFF && ! ($code >= 0xD800 && $code <= 0xDFFF)
                ? mb_chr((int) $code, 'UTF-8') : $entity;
        }, $plain) ?? $plain;
    }
}
