<?php

declare(strict_types=1);

namespace App\Support;

use App\Constants\Locales;
use App\Constants\PageBlockType;
use App\Constants\PageLinks;

/**
 * Brings any value for a page block into its type's shape, applying the
 * guardrails: rich text is sanitised, short text is trimmed and capped, a
 * missing value (or an emptied required one) becomes the default, links keep
 * only destinations from the list (or a real web address), and lists keep
 * their fixed items and drop broken ones. Used both before a value is stored
 * and when a stored value is rendered, so nothing ever renders empty or unsafe.
 */
final class PageBlockValue
{
    /**
     * @param  bool  $keepBlank  keep list items whose fields are all empty (the editor's own reads
     *                           and saves: an item written only in Arabic has an empty English side,
     *                           and must stay at its place so the two languages stay aligned). The
     *                           public pages leave it out, so it shows on Arabic pages only.
     */
    public static function normalise(PageBlockDefinition $definition, mixed $value, bool $keepBlank = false): mixed
    {
        return match ($definition->type) {
            PageBlockType::ShortText => self::shortText($definition, $value),
            PageBlockType::LongText => self::longText($definition, $value),
            PageBlockType::Link => self::link($definition, $value),
            PageBlockType::List => self::items($definition, $value, $keepBlank),
            PageBlockType::Image => self::image($value),
            PageBlockType::Seo => self::seo($definition, $value),
        };
    }

    /** Words an Arabic image or search value holds (the rest is the English value's). */
    public const array IMAGE_WORDS = ['alt_text', 'caption', 'place'];

    public const array SEO_WORDS = ['title', 'description', 'alt_text'];

    /**
     * The Arabic tab's value for a block: its Arabic words only, '' where
     * there are none, list items aligned with the English form's items (by
     * key for fixed lists, by position otherwise).
     *
     * @param  mixed  $stored  the stored Arabic value (null: none)
     * @param  mixed  $english  the English form value
     */
    public static function arabicForm(PageBlockDefinition $definition, mixed $stored, mixed $english): mixed
    {
        $stored = is_array($stored) || is_string($stored) ? $stored : null;

        return match ($definition->type) {
            PageBlockType::ShortText, PageBlockType::LongText => is_string($stored) ? $stored : '',
            PageBlockType::Link => ['label' => is_array($stored) && is_string($stored['label'] ?? null) ? $stored['label'] : ''],
            PageBlockType::Image => self::words(self::IMAGE_WORDS, $stored),
            PageBlockType::Seo => self::words(self::SEO_WORDS, $stored),
            PageBlockType::List => self::arabicItems($definition, is_array($stored) ? $stored : [], is_array($english) ? $english : []),
        };
    }

    /**
     * What is stored for the Arabic version of a block from its Arabic tab,
     * or null when the tab is blank (Arabic pages then show the translated
     * built-in copy, or the English words). Text is cleaned like the English;
     * a list takes the English items' order and destinations, with each blank
     * Arabic field filled from the English (translated where it is built-in copy).
     *
     * @param  mixed  $english  the normalised English value
     */
    public static function fromArabicForm(PageBlockDefinition $definition, mixed $form, mixed $english): mixed
    {
        // The Arabic version is built in Arabic whatever the dashboard's language: on an English
        // dashboard the request locale is English, and untranslated built-in copy must still be Arabic.
        $localized = $definition->localized(Locales::AR);

        switch ($definition->type) {
            case PageBlockType::ShortText:
                return self::text($form, $definition->max);

            case PageBlockType::LongText:
                if (! is_string($form)) {
                    return null;
                }

                $html = $definition->inline ? RichText::inline($form) : RichText::sanitise($form);

                return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) === '' ? null : $html;

            case PageBlockType::Link:
                $label = self::text(is_array($form) ? ($form['label'] ?? null) : null, $definition->max);

                return $label === null ? null : ['label' => $label];

            case PageBlockType::Image:
            case PageBlockType::Seo:
                $keys = $definition->type === PageBlockType::Image ? self::IMAGE_WORDS : self::SEO_WORDS;
                $words = [];

                foreach ($keys as $key) {
                    $max = match ($key) {
                        'title' => PageBlockDefinition::SEO_TITLE_MAX,
                        'description' => PageBlockDefinition::SEO_DESCRIPTION_MAX,
                        default => PageBlockDefinition::IMAGE_TEXT_MAX,
                    };
                    $text = self::text(is_array($form) ? ($form[$key] ?? null) : null, $max);

                    if ($text !== null) {
                        $words[$key] = $text;
                    }
                }

                return $words === [] ? null : $words;

            case PageBlockType::List:
                if (! is_array($form) || ! self::hasWords($form) || ! is_array($english)) {
                    return null;
                }

                $items = [];

                foreach (array_values($english) as $index => $item) {
                    $arabic = is_array($form[$index] ?? null) ? $form[$index] : [];

                    foreach ($definition->editableFields() as $field => $spec) {
                        if ($spec['kind'] === PageBlockDefinition::FIELD_TEXT) {
                            $item[$field] = self::text($arabic[$field] ?? null, $spec['max']) ?? $definition->translate($item[$field] ?? '', Locales::AR);
                        }
                    }

                    $items[] = $item;
                }

                return self::normalise($localized, $items);
        }

        return null;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private static function words(array $keys, mixed $stored): array
    {
        $words = [];

        foreach ($keys as $key) {
            $words[$key] = is_array($stored) && is_string($stored[$key] ?? null) ? $stored[$key] : '';
        }

        return $words;
    }

    /**
     * @param  array<mixed>  $stored
     * @param  array<mixed>  $english
     * @return list<array<string, string>>
     */
    private static function arabicItems(PageBlockDefinition $definition, array $stored, array $english): array
    {
        $byKey = $definition->fixedItems ? array_column(array_filter($stored, 'is_array'), null, 'key') : [];
        $items = [];

        foreach (array_values($english) as $index => $item) {
            $source = $definition->fixedItems ? ($byKey[$item['key'] ?? ''] ?? []) : ($stored[$index] ?? []);
            $arabic = [];

            foreach ($definition->editableFields() as $field => $spec) {
                if ($spec['kind'] === PageBlockDefinition::FIELD_TEXT) {
                    $text = is_array($source) && is_string($source[$field] ?? null) ? $source[$field] : '';
                    // A field that only holds the English words (filled in when it was left empty) shows as
                    // empty, with the English as its placeholder, so it reads as "not translated yet".
                    $arabic[$field] = is_array($item) && $text === ($item[$field] ?? null) ? '' : $text;
                }
            }

            $items[] = $arabic;
        }

        return $items;
    }

    /**
     * Every media item a block value names: an image block's own, each list
     * item's (its photo, media_id, and any other image field, such as a
     * milestone's m1_media_id), in any language of a stored locale map.
     *
     * @return list<int>
     */
    public static function mediaIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && ($key === 'media_id' || str_ends_with($key, '_media_id')) && is_numeric($item)) {
                $ids[] = (int) $item;
            } elseif (is_array($item)) {
                array_push($ids, ...self::mediaIds($item));
            }
        }

        return $ids;
    }

    /**
     * @param  array<mixed>  $value
     */
    private static function hasWords(array $value): bool
    {
        $found = false;

        array_walk_recursive($value, function (mixed $item) use (&$found): void {
            $found = $found || (is_string($item) && trim($item) !== '');
        });

        return $found;
    }

    /**
     * Whether the value is the block's default (so the editor can mark changed blocks).
     */
    public static function isDefault(PageBlockDefinition $definition, mixed $value): bool
    {
        return self::normalise($definition, $value) == self::normalise($definition, null);
    }

    private static function shortText(PageBlockDefinition $definition, mixed $value): string
    {
        if (! is_string($value)) {
            return (string) $definition->default;
        }

        $text = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));

        if ($text === '') {
            return $definition->required ? (string) $definition->default : '';
        }

        return $definition->max === null ? $text : mb_substr($text, 0, $definition->max);
    }

    private static function longText(PageBlockDefinition $definition, mixed $value): string
    {
        if (! is_string($value)) {
            return (string) $definition->default;
        }

        $html = $definition->inline ? RichText::inline($value) : RichText::sanitise($value);

        if (trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) === '') {
            return $definition->required ? (string) $definition->default : '';
        }

        return $html;
    }

    /**
     * @return array{label: string, route: string|null, url: string|null}
     */
    private static function link(PageBlockDefinition $definition, mixed $value): array
    {
        $default = (array) $definition->default;
        $value = is_array($value) ? $value : [];

        // An optional link emptied on purpose keeps no label (no button); a missing one takes the default.
        $label = self::text($value['label'] ?? null, $definition->max) ?? ($definition->required || ! array_key_exists('label', $value) ? $default['label'] : '');
        $route = is_string($value['route'] ?? null) && PageLinks::isValid($value['route']) ? $value['route'] : null;
        $url = self::url($value['url'] ?? null);

        if ($route === null && $url === null) {
            $route = $default['route'];
        }

        return ['label' => $label, 'route' => $url === null ? $route : null, 'url' => $url];
    }

    /**
     * @return list<array<string, string>>
     */
    private static function items(PageBlockDefinition $definition, mixed $value, bool $keepBlank = false): array
    {
        $defaults = (array) $definition->default;

        if (! is_array($value) || $value === []) {
            return array_values($defaults);
        }

        return $definition->fixedItems
            ? self::fixedItems($definition, $value, $defaults)
            : self::freeItems($definition, $value, $defaults, $keepBlank);
    }

    /**
     * An editor-added list (chapters, figures, cards, footer links, rules) as the edit screen
     * holds it in two languages, side by side by position, reduced to the pairs worth storing:
     * a pair is dropped only when its English item would be dropped (left blank, or missing a
     * required field) and its Arabic item holds no words. Both lists are re-indexed together, so
     * each Arabic text stays with its own item; an item written only in Arabic is kept. Fixed
     * lists (matched by key) pass through as they are.
     *
     * @param  array<mixed>  $english  the English form's items
     * @param  array<mixed>  $arabic  the Arabic tab's items (PageBlockValue::arabicForm())
     * @return array{english: list<mixed>, arabic: list<mixed>, dropped: list<int>} dropped: the positions left out
     */
    public static function pairedLists(PageBlockDefinition $definition, array $english, array $arabic): array
    {
        $english = array_values($english);
        $arabic = array_values($arabic);

        if ($definition->type !== PageBlockType::List || $definition->fixedItems) {
            return ['english' => $english, 'arabic' => $arabic, 'dropped' => []];
        }

        $keptEnglish = [];
        $keptArabic = [];
        $dropped = [];

        foreach ($english as $index => $item) {
            $words = is_array($arabic[$index] ?? null) ? $arabic[$index] : [];

            if (! is_array($item) || self::cleanFreeItem($definition, $item, self::hasWords($words)) === null) {
                $dropped[] = $index;

                continue;
            }

            $keptEnglish[] = $item;
            $keptArabic[] = $words;
        }

        return ['english' => $keptEnglish, 'arabic' => $keptArabic, 'dropped' => $dropped];
    }

    /**
     * Lists whose items are set by the design (chapters, sections): every item
     * stays, in the editor's order when the list is sortable, and an emptied
     * field takes the item's default.
     *
     * @param  array<mixed>  $value
     * @param  array<int, array<string, string>>  $defaults
     * @return list<array<string, string>>
     */
    private static function fixedItems(PageBlockDefinition $definition, array $value, array $defaults): array
    {
        $byKey = [];

        foreach ($defaults as $item) {
            $byKey[$item['key']] = $item;
        }

        $items = [];

        foreach ($value as $item) {
            $key = is_array($item) ? ($item['key'] ?? null) : null;

            if (! is_string($key) || ! isset($byKey[$key]) || isset($items[$key])) {
                continue;
            }

            $clean = ['key' => $key];

            foreach ($definition->editableFields() as $field => $spec) {
                $clean[$field] = self::text($item[$field] ?? null, $spec['max']) ?? $byKey[$key][$field];
            }

            $items[$key] = $clean;
        }

        foreach ($byKey as $key => $item) {
            $items[$key] ??= $item;
        }

        if (! $definition->sortable) {
            $items = array_replace(array_intersect_key($byKey, $items), $items);
        }

        return array_values($items);
    }

    /**
     * Lists editors add to (conduct rules, footer links): blank items (unless
     * $keepBlank) and links to destinations not in the list are dropped; an
     * emptied list returns to the default.
     *
     * @param  array<mixed>  $value
     * @param  array<int, array<string, string>>  $defaults
     * @return list<array<string, string>>
     */
    private static function freeItems(PageBlockDefinition $definition, array $value, array $defaults, bool $keepBlank = false): array
    {
        $items = [];

        foreach ($value as $item) {
            $clean = is_array($item) ? self::cleanFreeItem($definition, $item, $keepBlank) : null;

            if ($clean !== null) {
                $items[] = $clean;
            }
        }

        if ($definition->maxItems !== null) {
            $items = array_slice($items, 0, $definition->maxItems);
        }

        return $items === [] ? array_values($defaults) : $items;
    }

    /**
     * One item of an editor-added list, cleaned, or null when it is dropped: a required field is
     * missing, a destination is not in the list, or (unless $keepBlank) every field is empty.
     *
     * @param  array<mixed>  $item
     * @return array<string, mixed>|null
     */
    private static function cleanFreeItem(PageBlockDefinition $definition, array $item, bool $keepBlank): ?array
    {
        $clean = [];

        foreach ($definition->editableFields() as $field => $spec) {
            if ($spec['kind'] === PageBlockDefinition::FIELD_IMAGE) {
                $clean[$field] = self::id($item[$field] ?? null);

                continue;
            }

            if ($spec['kind'] === PageBlockDefinition::FIELD_TOGGLE) {
                $clean[$field] = filter_var($item[$field] ?? false, FILTER_VALIDATE_BOOL);

                continue;
            }

            $text = self::text($item[$field] ?? null, $spec['max']);

            if ($text === null && ! PageBlockDefinition::isRequired($spec)) {
                $clean[$field] = null;

                continue;
            }

            if ($text === null || ($spec['kind'] === PageBlockDefinition::FIELD_ROUTE && ! PageLinks::isValid($text))) {
                return null;
            }

            $clean[$field] = $text;
        }

        // An item whose every field is empty (a freshly added one left blank) is dropped.
        if (! $keepBlank && array_filter($clean, fn (mixed $value): bool => $value !== null && $value !== false) === []) {
            return null;
        }

        return $clean;
    }

    /**
     * @return array{media_id: int|null, alt_text: string|null, caption: string|null, place: string|null, year: int|null, focus_x: int, focus_y: int}
     */
    private static function image(mixed $value): array
    {
        $value = is_array($value) ? $value : [];
        $year = filter_var($value['year'] ?? null, FILTER_VALIDATE_INT);

        return [
            'media_id' => self::id($value['media_id'] ?? null),
            'alt_text' => self::text($value['alt_text'] ?? null, PageBlockDefinition::IMAGE_TEXT_MAX),
            'caption' => self::text($value['caption'] ?? null, PageBlockDefinition::IMAGE_TEXT_MAX),
            'place' => self::text($value['place'] ?? null, PageBlockDefinition::IMAGE_TEXT_MAX),
            'year' => $year === false ? null : $year,
            'focus_x' => self::percent($value['focus_x'] ?? null),
            'focus_y' => self::percent($value['focus_y'] ?? null),
        ];
    }

    /**
     * @return array{title: string|null, description: string|null, media_id: int|null, alt_text: string|null}
     */
    private static function seo(PageBlockDefinition $definition, mixed $value): array
    {
        $default = (array) $definition->default;

        if (! is_array($value)) {
            return $default;
        }

        return [
            'title' => self::text($value['title'] ?? null, PageBlockDefinition::SEO_TITLE_MAX),
            'description' => self::text($value['description'] ?? null, PageBlockDefinition::SEO_DESCRIPTION_MAX),
            'media_id' => self::id($value['media_id'] ?? null),
            'alt_text' => self::text($value['alt_text'] ?? null, PageBlockDefinition::IMAGE_TEXT_MAX),
        ];
    }

    /**
     * Trimmed plain text cut to the limit, or null when blank.
     */
    private static function text(mixed $value, ?int $max): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $text = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value));

        if ($text === '') {
            return null;
        }

        return $max === null ? $text : mb_substr($text, 0, $max);
    }

    private static function url(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > PageLinks::URL_MAX_LENGTH) {
            return null;
        }

        $url = trim($value);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return filter_var($url, FILTER_VALIDATE_URL) !== false && in_array($scheme, PageLinks::URL_SCHEMES, true) ? $url : null;
    }

    private static function id(mixed $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    private static function percent(mixed $value): int
    {
        $percent = filter_var($value, FILTER_VALIDATE_INT);

        return $percent === false ? PageBlockDefinition::FOCUS_CENTRE : max(0, min(100, $percent));
    }
}
