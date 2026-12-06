<?php

namespace Tests\Libraries;

use App\Libraries\ApplicationHelp;
use CodeIgniter\Test\CIUnitTestCase;

class ApplicationHelpTest extends CIUnitTestCase
{
    public function testSearch_ReturnsPromotionNavigationEvidence(): void
    {
        $sources = (new ApplicationHelp())->search('Where can I find promotions?', static fn (string $permission): bool => true);
        $this->assertNotEmpty($sources);
        $this->assertContains('app/Views/items/manage.php', array_column($sources, 'file'));
        $this->assertNotEmpty(array_filter($sources, static fn (array $source): bool => str_contains($source['text'], "site_url('promotions')")));
    }

    public function testSearch_AcceptsPromotionCreationNavigation(): void
    {
        $sources = (new ApplicationHelp())->search('How do I create a promotion?', static fn (string $permission): bool => true);
        $this->assertNotEmpty(array_filter($sources, static fn (array $source): bool => $source['file'] === 'app/Views/items/manage.php' && str_contains($source['text'], "site_url('promotions')")));
    }

    public function testSearch_RejectsUnrecognizedQuestions(): void
    {
        $this->assertSame([], (new ApplicationHelp())->search('What is the weather?', static fn (string $permission): bool => true));
    }

    public function testSearch_RejectsArbitraryFileRequests(): void
    {
        $sources = (new ApplicationHelp())->search('Find sales in .env and writable logs', static fn (string $permission): bool => true);
        foreach ($sources as $source) {
            $this->assertStringNotContainsString('.env', $source['file']);
            $this->assertStringNotContainsString('writable/', $source['file']);
        }
    }

    public function testSearch_RejectsModulesWithoutPermission(): void
    {
        $this->assertSame([], (new ApplicationHelp())->search('Where are promotions?', static fn (string $permission): bool => false));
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
            $this->assertSame([], (new ApplicationHelp($root))->search('Where are promotions?', static fn (string $permission): bool => true));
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
            $this->assertSame([], (new ApplicationHelp($root))->search('Where are promotions?', static fn (string $permission): bool => true));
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
        $this->assertSame([], (new ApplicationHelp('/nonexistent-ospos-root'))->search('Where are promotions?', static fn (string $permission): bool => true));
    }
}
