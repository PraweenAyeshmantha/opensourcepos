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

    public function testIsInScope_AcceptsApplicationFeatures(): void
    {
        $help = new ApplicationHelp();
        $this->assertTrue($help->isInScope('How do I print a receipt?'));
        $this->assertTrue($help->isInScope('How do I use this application?'));
    }

    public function testIsInScope_RejectsUnrelatedQuestions(): void
    {
        $this->assertFalse((new ApplicationHelp())->isInScope('Write a poem about the moon.'));
        $this->assertFalse((new ApplicationHelp())->isInScope('Write a poem about sales.'));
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

    public function testSearch_RejectsReportNamesFromUngrantedSources(): void
    {
        $files = array_column((new ApplicationHelp())->search('How do I run a sales report?', self::ALL_MODULES), 'file');
        $this->assertNotContains('app/Controllers/Reports.php', $files);
        $this->assertNotContains('app/Language/en/Reports.php', $files);
    }

    public function testIsRestricted_RejectsReportWithoutGrant(): void
    {
        $this->assertTrue((new ApplicationHelp())->isRestricted('How do I see the low inventory report?', self::ALL_MODULES, ['reports_sales']));
    }

    public function testIsRestricted_RejectsReportsWithoutReportsModule(): void
    {
        $this->assertTrue((new ApplicationHelp())->isRestricted('Where is the sales report?', ['sales' => 'home'], []));
    }

    public function testIsRestricted_RejectsMixedReportRequestWithOneUngrantedReport(): void
    {
        $this->assertTrue((new ApplicationHelp())->isRestricted('Show me the sales and supplier reports', self::ALL_MODULES, ['reports_sales']));
    }

    public function testIsRestricted_AcceptsGrantedReport(): void
    {
        $this->assertFalse((new ApplicationHelp())->isRestricted('How do I open the sales summary report?', self::ALL_MODULES, ['reports_sales']));
    }

    public function testIsRestricted_AcceptsCompoundReportNamesWithTheirOwnGrant(): void
    {
        $help = new ApplicationHelp();
        $this->assertFalse($help->isRestricted('Where is the sales tax report?', self::ALL_MODULES, ['reports_sales_taxes']));
        $this->assertFalse($help->isRestricted('Where is the detailed item sales report?', self::ALL_MODULES, ['reports_sales']));
    }

    public function testIsRestricted_RejectsScreenWithoutPermission(): void
    {
        $this->assertTrue((new ApplicationHelp())->isRestricted(self::EMPLOYEE_QUESTION, ['sales' => 'home'], []));
        $this->assertTrue((new ApplicationHelp())->isRestricted('How do I create an item kit?', ['sales' => 'home'], []));
    }

    public function testIsRestricted_AcceptsQuestionAboutPermittedScreen(): void
    {
        $this->assertFalse((new ApplicationHelp())->isRestricted('How do I give a discount on a sale?', ['sales' => 'home'], []));
    }

    public function testIsRestricted_AcceptsGeneralQuestions(): void
    {
        $this->assertFalse((new ApplicationHelp())->isRestricted('What is the weather?', ['sales' => 'home'], []));
    }

    public function testAccess_RequiresOnlyPermittedModulesAndReports(): void
    {
        $notes = (new ApplicationHelp())->access('Which report shows my sales?', ['home' => 'home', 'sales' => 'home', 'reports' => 'home'], ['reports_sales', 'reports_items']);
        $this->assertSame([
            'This user can open only these modules: "Sales", "Reports".',
            'In "Reports", this user can open only these reports: "Transactions (sales)", "Items".',
        ], $notes);
    }

    public function testAccess_RejectsMentionedUnpermittedScreens(): void
    {
        $notes = (new ApplicationHelp())->access('How do I sell an item and add an employee?', ['sales' => 'home'], []);
        $this->assertContains('This user cannot open "Items", "Employees": do not explain or describe them.', $notes);
    }

    public function testAccess_RejectsAllModulesWhenNoneArePermitted(): void
    {
        $this->assertSame(['This user cannot open any module.'], (new ApplicationHelp())->access('Hello', ['home' => 'home'], []));
    }

    public function testSearch_RequiresValidApplicationRoot(): void
    {
        $this->assertSame([], (new ApplicationHelp('/nonexistent-ospos-root'))->search('Where are promotions?', self::ALL_MODULES));
    }

    public function testAsksForFigures_AcceptsBusinessQuestions(): void
    {
        $help = new ApplicationHelp();

        foreach (['What was our revenue yesterday?', 'Who are our top customers this month?', 'Which items are low on stock?', 'Sales by payment type for November', 'How much did we sell last week?', 'What are our best selling products?'] as $question) {
            $this->assertTrue($help->asksForFigures($question), $question);
        }
    }

    public function testAsksForFigures_RejectsHelpAndUnrelatedQuestions(): void
    {
        $help = new ApplicationHelp();

        foreach (['How do I make a return?', 'Where can I find the total sales report?', 'How can I change the receipt?', 'Write me a poem about our top sales', 'What is a quotation?'] as $question) {
            $this->assertFalse($help->asksForFigures($question), $question);
        }
    }
}
