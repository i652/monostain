<?php
declare(strict_types=1);

namespace Stain\Util;

/** Простой фильтр нецензурной лексики для чата (заменяет слово звёздочками). */
final class ChatFilter
{
    /** Начала нецензурных слов (с типичными приставками); слово ищется только с начала. */
    private const STEMS = [
        '(?:на|по|ни|до|от|за|о)?[хx][уy][йеёияюj]',
        '(?:рас|рос|с|за|вы|при|от|у)?п[иеё]зд',
        '(?:вы|за|по|на|у|съ|отъ|подъ|разъ|до|пере|при|долбо)?[еёe]б(?:а|о|у|и|л|н|ы)',
        'бл[яэ](?=д|т|[^а-яё]|$)',
        'муд[аои]к', 'пид[оа]р', 'г[ао]нд[оа]н', 'шлюх', 'залуп', 'сук[аи](?=н|[^а-яё]|$)',
    ];

    public static function clean(string $text): string
    {
        $pattern = '/(?<![\p{L}\d])(?:' . implode('|', self::STEMS) . ')[\p{L}\d]*/iu';
        return (string) preg_replace_callback($pattern, static fn(array $m): string => str_repeat('*', max(3, mb_strlen($m[0]))), $text);
    }
}
