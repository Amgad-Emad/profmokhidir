<?php

namespace Tests\Feature\Locale;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * docs/translations-review.md is the Arabic reviewer's checklist. It must not
 * ask them to review strings the site no longer has, and the counts it states
 * (the total in its header and the one beside each section) must be real.
 */
class TranslationsReviewDocTest extends TestCase
{
    private const string ROW_PREFIX = '| ☐ | ';

    private const string GROUP_SECTION_PREFIX = 'lang/ar/';

    #[Test]
    public function every_listed_interface_string_is_still_in_the_english_file(): void
    {
        $english = $this->translations('en');
        $stale = [];

        foreach ($this->sections() as $section) {
            if (str_starts_with($section['name'], self::GROUP_SECTION_PREFIX)) {
                continue;
            }
            foreach ($section['rows'] as $row) {
                $key = $this->englishCell($row);
                if (! array_key_exists($key, $english)) {
                    $stale[] = $key;
                }
            }
        }

        $this->assertSame([], $stale, 'Rows in docs/translations-review.md for strings no longer in lang/en.json');
    }

    #[Test]
    public function the_header_states_the_number_of_arabic_strings(): void
    {
        preg_match('/^\*\*(\d+) interface strings\*\* in `lang\/ar\.json`/m', $this->document(), $match);

        $this->assertNotEmpty($match, 'The header line with the string count is missing');
        $this->assertSame(count($this->translations('ar')), (int) $match[1]);
    }

    #[Test]
    public function each_section_states_its_own_row_count(): void
    {
        $sections = $this->sections();

        $this->assertNotEmpty($sections);
        foreach ($sections as $section) {
            $this->assertSame($section['declared'], count($section['rows']), "Row count beside \"{$section['name']}\"");
        }
    }

    #[Test]
    public function the_chat_change_words_left_with_their_enum(): void
    {
        $english = $this->translations('en');
        $arabic = $this->translations('ar');

        foreach (['sent', 'deleted', 'unpinned'] as $key) {
            $this->assertArrayNotHasKey($key, $english);
            $this->assertArrayNotHasKey($key, $arabic);
        }
        // Still shown as flags on chat messages (ChatCopy::EDITED, ChatCopy::PINNED).
        foreach (['edited', 'pinned'] as $key) {
            $this->assertArrayHasKey($key, $english);
            $this->assertArrayHasKey($key, $arabic);
        }
    }

    /**
     * @return list<array{name: string, declared: int, rows: list<string>}>
     */
    private function sections(): array
    {
        $sections = [];
        $current = null;

        foreach (explode("\n", $this->document()) as $line) {
            if (str_starts_with($line, '## ')) {
                if ($current !== null) {
                    $sections[] = $current;
                }
                $current = preg_match('/^## (.*) \((\d+)\)$/', $line, $m)
                    ? ['name' => $m[1], 'declared' => (int) $m[2], 'rows' => []]
                    : null;

                continue;
            }
            if ($current !== null && str_starts_with($line, self::ROW_PREFIX)) {
                $current['rows'][] = $line;
            }
        }
        if ($current !== null) {
            $sections[] = $current;
        }

        return $sections;
    }

    /** The English cell of a row, with the table escaping (\| and <br>) undone. */
    private function englishCell(string $row): string
    {
        $body = substr($row, strlen(self::ROW_PREFIX), -2).' ';
        $cell = preg_split('/(?<!\\\\) \| /', $body, 2)[0];

        return str_replace(['\\|', '<br>'], ['|', "\n"], $cell);
    }

    private function document(): string
    {
        $path = base_path('docs/translations-review.md');
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * @return array<string, string>
     */
    private function translations(string $locale): array
    {
        return json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
