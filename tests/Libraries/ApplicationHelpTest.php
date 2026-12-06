<?php

namespace Tests\Libraries;

use App\Libraries\ApplicationHelp;
use CodeIgniter\Test\CIUnitTestCase;

class ApplicationHelpTest extends CIUnitTestCase
{
    private const ALL_MODULES = [
        'sales'      => 'home',
        'items'      => 'home',
        'reports'    => 'home',
        'customers'  => 'home',
        'suppliers'  => 'home',
        'receivings' => 'home',
        'config'     => 'office',
        'employees'  => 'office',
        'taxes'      => 'office',
        'expenses'   => 'home',
        'cashups'    => 'home',
        'giftcards'  => 'home',
    ];
    private const EMPLOYEE_QUESTION = 'Can you tell me how to create an employee and assign permissions?';

    protected function setUp(): void
    {
        parent::setUp();
        service('language')->setLocale('en');
    }

    public function testSearch_AcceptsOnScreenLabelsInExcerpts(): void
    {
        $sources = (new ApplicationHelp())->search(self::EMPLOYEE_QUESTION, self::ALL_MODULES);
        $text    = implode("\n", array_column($sources, 'text'));
        $this->assertNotEmpty($sources);
        $this->assertStringContainsString('"Permissions"', $text);
        $this->assertStringNotContainsString("lang('Employees.permission_info')", $text);
    }

    public function testSearch_RejectsUntranslatedLabelReplacement(): void
    {
        $sources = (new ApplicationHelp(ROOTPATH, static fn (string $key): string => $key))->search(self::EMPLOYEE_QUESTION, self::ALL_MODULES);
        $this->assertStringContainsString("lang('Employees.permission_info')", implode("\n", array_column($sources, 'text')));
    }

    public function testNavigation_AcceptsOfficeMenuLocation(): void
    {
        $hints = (new ApplicationHelp())->navigation(self::EMPLOYEE_QUESTION, self::ALL_MODULES);
        $this->assertCount(1, $hints);
        $this->assertStringContainsString('"Employees" is in the Office menu', $hints[0]);
        $this->assertStringContainsString('"Office" icon', $hints[0]);
    }

    public function testNavigation_AcceptsHomeMenuLocation(): void
    {
        $hints = (new ApplicationHelp())->navigation('How do I add a customer?', self::ALL_MODULES);
        $this->assertSame(['"Customers" is opened by clicking its icon on the Home page or in the menu bar at the top of the screen.'], $hints);
    }

    public function testNavigation_RejectsModulesWithoutPermission(): void
    {
        $this->assertSame([], (new ApplicationHelp())->navigation(self::EMPLOYEE_QUESTION, ['sales' => 'home']));
    }

    public function testSearch_ReturnsPromotionNavigationEvidence(): void
    {
        $sources = (new ApplicationHelp())->search('Where can I find promotions?', self::ALL_MODULES);
        $this->assertNotEmpty($sources);
        $this->assertContains('app/Views/items/manage.php', array_column($sources, 'file'));
        $this->assertNotEmpty(array_filter($sources, static fn (array $source): bool => str_contains($source['text'], "site_url('promotions')")));
    }

    public function testSearch_AcceptsPromotionCreationNavigation(): void
    {
        $sources = (new ApplicationHelp())->search('How do I create a promotion?', self::ALL_MODULES);
        $this->assertNotEmpty(array_filter($sources, static fn (array $source): bool => $source['file'] === 'app/Views/items/manage.php' && str_contains($source['text'], "site_url('promotions')")));
    }

    public function testSearch_RejectsUnrecognizedQuestions(): void
    {
        $this->assertSame([], (new ApplicationHelp())->search('What is the weather?', self::ALL_MODULES));
    }

    public function testSearch_RejectsArbitraryFileRequests(): void
    {
        $sources = (new ApplicationHelp())->search('Find sales in .env and writable logs', self::ALL_MODULES);
        foreach ($sources as $source) {
            $this->assertStringNotContainsString('.env', $source['file']);
            $this->assertStringNotContainsString('writable/', $source['file']);
        }
    }

    public function testSearch_RejectsModulesWithoutPermission(): void
    {
        $this->assertSame([], (new ApplicationHelp())->search('Where are promotions?', []));
    }

    public function testSearch_RejectsSymlinkOutsideApplicationRoot(): void
    {
        $root = sys_get_temp_dir() . '/ospos-help-' . bin2hex(random_bytes(8));
        $outside = tempnam(sys_get_temp_dir(), 'ospos-help-secret-');
        mkdir($root . '/app/Views/items', 0700, true);
        file_put_contents($outside, 'promotion private contents');
        $link = $root . '/app/Views/items/manage.php';
        if (! @symlink($outside, $link)) {
            unlink($outside);
            rmdir($root . '/app/Views/items');
            rmdir($root . '/app/Views');
            rmdir($root . '/app');
            rmdir($root);
            $this->markTestSkipped('Symlinks are unavailable.');
        }
        try {
            $this->assertSame([], (new ApplicationHelp($root))->search('Where are promotions?', self::ALL_MODULES));
        } finally {
            unlink($link);
            unlink($outside);
            rmdir($root . '/app/Views/items');
            rmdir($root . '/app/Views');
            rmdir($root . '/app');
            rmdir($root);
        }
    }

    public function testSearch_RejectsSymlinkToSensitiveFileWithinApplicationRoot(): void
    {
        $root = sys_get_temp_dir() . '/ospos-help-' . bin2hex(random_bytes(8));
        mkdir($root . '/app/Views/items', 0700, true);
        $secret = $root . '/.env';
        file_put_contents($secret, 'promotion private contents');
        $link = $root . '/app/Views/items/manage.php';
        if (! @symlink($secret, $link)) {
            unlink($secret);
            rmdir($root . '/app/Views/items');
            rmdir($root . '/app/Views');
            rmdir($root . '/app');
            rmdir($root);
            $this->markTestSkipped('Symlinks are unavailable.');
        }
        try {
            $this->assertSame([], (new ApplicationHelp($root))->search('Where are promotions?', self::ALL_MODULES));
        } finally {
            unlink($link);
            unlink($secret);
            rmdir($root . '/app/Views/items');
            rmdir($root . '/app/Views');
            rmdir($root . '/app');
            rmdir($root);
        }
    }

    public function testSearch_RequiresValidApplicationRoot(): void
    {
        $this->assertSame([], (new ApplicationHelp('/nonexistent-ospos-root'))->search('Where are promotions?', self::ALL_MODULES));
    }
}
