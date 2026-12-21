<?php

namespace App\Support;

/**
 * System categories are keyed by their emoji in the database; each one is drawn
 * with the same pen as the rest of the UI. Own categories pick from this set.
 */
class CategoryIcons
{
    public const PATHS = [
        '🛒' => 'M3 4h2l2.4 11h10.2L20 8H6.2M9 20.5a.5.5 0 1 0 0-1 .5.5 0 0 0 0 1zM17 20.5a.5.5 0 1 0 0-1 .5.5 0 0 0 0 1z',
        '🍽' => 'M7 3v8M5 3v4a2 2 0 0 0 4 0V3M7 11v10M17 3c-1.7 0-3 2.2-3 5.5 0 2.5 1.2 3.5 3 3.5v9',
        '🚗' => 'M2 16.5V13l2.5-5h10l4.5 5h2a1 1 0 0 1 1 1v2.5h-2.5M9 16.5h6M2 16.5h3M5 16.5a2 2 0 1 0 4 0 2 2 0 1 0-4 0M15 16.5a2 2 0 1 0 4 0 2 2 0 1 0-4 0M8 8v5h10',
        '🏠' => 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z',
        '💡' => 'M9 18h6M10 21h4M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2.1h5c0-.9.4-1.6 1-2.1A6 6 0 0 0 12 3z',
        '💊' => 'M10.5 20.5a5 5 0 0 1-7-7l6-6a5 5 0 0 1 7 7zM7.5 10.5l6 6',
        '💅' => 'M12 3l1.8 4.7 4.7 1.8-4.7 1.8L12 16l-1.8-4.7-4.7-1.8 4.7-1.8zM19 15l.8 2.2 2.2.8-2.2.8L19 21l-.8-2.2-2.2-.8 2.2-.8z',
        '👕' => 'M8 3 3 6l2 4 3-1.5V21h8V8.5l3 1.5 2-4-5-3a4 4 0 0 1-8 0z',
        '📚' => 'M4 4h5v16H4zM9 4h5v16H9zM14.5 4.6l4.8-1.3 3.4 15.5-4.8 1.3z',
        '🎮' => 'M6 9h12a4 4 0 0 1 3.9 4.8l-.8 3.6a2 2 0 0 1-3.4.9L15 16H9l-2.7 2.3a2 2 0 0 1-3.4-.9l-.8-3.6A4 4 0 0 1 6 9zM7.5 11.5v3M6 13h3M16 12.5h.01M18 14.5h.01',
        '📱' => 'M8 2h8a1 1 0 0 1 1 1v18a1 1 0 0 1-1 1H8a1 1 0 0 1-1-1V3a1 1 0 0 1 1-1zM11 18h2',
        '🎁' => 'M3 9h18v4H3zM5 13v8h14v-8M12 9v12M12 9C10.5 5.5 6.5 5 7 8M12 9c1.5-3.5 5.5-4 5-1',
        '✈' => 'M3 14l18-7-7 18-2.5-8.5z',
        '🐾' => 'M5.5 10a1.5 2 0 1 0 3 0 1.5 2 0 1 0-3 0M9 6a1.5 2 0 1 0 3 0 1.5 2 0 1 0-3 0M13 6a1.5 2 0 1 0 3 0 1.5 2 0 1 0-3 0M16.5 10a1.5 2 0 1 0 3 0 1.5 2 0 1 0-3 0M12.5 13c-3 0-5.5 3.5-5.5 5.5 0 1.5 1.5 2.5 3 2l2.5-.8 2.5.8c1.5.5 3-.5 3-2 0-2-2.5-5.5-5.5-5.5z',
        '📶' => 'M4 20v-3M9 20v-7M14 20V9M19 20V4',
        '🎯' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 17a5 5 0 1 0 0-10 5 5 0 0 0 0 10zM12 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2z',
        '📦' => 'M3 7l9-4 9 4v10l-9 4-9-4zM3 7l9 4 9-4M12 11v10',
        '💰' => 'M9 3h6l-1.5 3h-3zM10.5 6C6 8 4 12 4 15a6 6 0 0 0 6 6h4a6 6 0 0 0 6-6c0-3-2-7-6.5-9M10 12.5c0-.8.9-1.5 2-1.5s2 .7 2 1.5-.9 1.2-2 1.5-2 .7-2 1.5.9 1.5 2 1.5 2-.7 2-1.5M12 10v1M12 17v1',
        '💻' => 'M5 5h14v10H5zM2 19h20',
        '📈' => 'M3 20h18M5 16l5-5 3 3 6-7M15 7h4v4',
        '💵' => 'M2 7h20v10H2zM12 14.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5zM5.5 12h.01M18.5 12h.01',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::PATHS);
    }

    public static function normalize(?string $icon): ?string
    {
        return $icon !== null ? str_replace("\u{FE0F}", '', $icon) : null;
    }

    public static function path(?string $icon): ?string
    {
        $key = self::normalize($icon);

        return $key !== null ? (self::PATHS[$key] ?? null) : null;
    }
}
