<?php

namespace Tests\Unit\Support;

use App\Constants\ListFilterType;
use App\Constants\ListToolbar;
use App\Support\ListToolbar\ListFilter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Several values of one filter are kept in one address value, separated by
 * commas; a comma inside a value ("Physics, Chemistry") is escaped so the
 * value stays whole, and plain values (and old links) read as before.
 */
class ListToolbarValuesTest extends TestCase
{
    #[Test]
    public function a_value_with_a_comma_stays_one_value(): void
    {
        $joined = ListToolbar::joinValues(['Physics, Chemistry', 'Botany']);

        $this->assertSame(['Physics, Chemistry', 'Botany'], ListToolbar::splitValues($joined));
        $this->assertSame(['admin', 'editor'], ListToolbar::splitValues('admin,editor'));
    }

    #[Test]
    public function a_multi_choice_filter_matches_the_course_named_with_a_comma(): void
    {
        $filter = new ListFilter('course', 'Course', ListFilterType::Multi, ['Physics' => 'Physics', 'Physics, Chemistry' => 'Physics, Chemistry', 'Botany' => 'Botany']);

        $state = $filter->join(['Physics, Chemistry']);

        $this->assertSame(['Physics, Chemistry'], $filter->values(['course' => $state]));
        $this->assertSame(['Physics', 'Botany'], $filter->values(['course' => $filter->join(['Botany', 'Physics'])]));
    }
}
