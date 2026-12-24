<?php

declare(strict_types=1);

namespace Tests\Helpers;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The settings page lays its rows out with flex. A row that sets its own display breaks out of that and runs into the next.
 *
 * @internal
 */
final class SettingsRowsTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper('form');
    }

    /**
     * @dataProvider provideRows_HideOnlyDeletedRows
     */
    public function testRows_HideOnlyDeletedRows(string $partial, string $variable, array $row): void
    {
        $html = view("partial/{$partial}", [$variable => [$row + ['deleted' => 0], $row + ['deleted' => 1]]]);

        $this->assertSame(2, substr_count($html, 'class="form-group form-group-sm"'));
        $this->assertSame(1, substr_count($html, 'display:'));
        $this->assertStringContainsString('class="form-group form-group-sm" style="display: none;"', $html);
    }

    public static function provideRows_HideOnlyDeletedRows(): iterable
    {
        yield 'rewards' => ['customer_rewards', 'customer_rewards', ['package_id' => 1, 'package_name' => 'Gold', 'points_percent' => 5]];

        yield 'stock locations' => ['stock_locations', 'stock_locations', ['location_id' => 1, 'location_name' => 'Shop']];

        yield 'dinner tables' => ['dinner_tables', 'dinner_tables', ['dinner_table_id' => 1, 'name' => 'Table 1']];
    }
}
