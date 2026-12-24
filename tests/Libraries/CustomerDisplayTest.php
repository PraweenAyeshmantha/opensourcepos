<?php

namespace Tests\Libraries;

use App\Libraries\CustomerDisplay;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;

class CustomerDisplayTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private string $directory;
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = FCPATH . 'uploads/' . CustomerDisplay::IMAGE_DIR;
        if (!is_dir($this->directory)) {
            mkdir($this->directory, 0755, true);
        }
        Services::session()->remove(['sales_cart', 'customer_display_done']);
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $name) {
            if (is_file("$this->directory/$name")) {
                unlink("$this->directory/$name");
            }
        }
        parent::tearDown();
    }

    public function testEnabled_RequiresSwitchOn(): void
    {
        $this->assertTrue(CustomerDisplay::enabled(['customer_display_enabled' => '1']));
        $this->assertFalse(CustomerDisplay::enabled(['customer_display_enabled' => '0']));
        $this->assertFalse(CustomerDisplay::enabled([]));
    }

    public function testFullscreen_RequiresSettingOn(): void
    {
        $this->assertTrue(CustomerDisplay::fullscreen(['customer_display_fullscreen' => '1']));
        $this->assertFalse(CustomerDisplay::fullscreen(['customer_display_fullscreen' => '0']));
        $this->assertFalse(CustomerDisplay::fullscreen([]));
    }

    public function testAutoOpen_RequiresSettingOn(): void
    {
        $this->assertTrue(CustomerDisplay::autoOpen(['customer_display_auto_open' => '1']));
        $this->assertFalse(CustomerDisplay::autoOpen(['customer_display_auto_open' => '0']));
        $this->assertFalse(CustomerDisplay::autoOpen([]));
    }

    public function testIsImageName_RejectsNamesWeDidNotCreate(): void
    {
        $this->assertTrue(CustomerDisplay::isImageName('0123456789abcdef.webp'));
        $this->assertFalse(CustomerDisplay::isImageName('0123456789abcdef.svg'));
        $this->assertFalse(CustomerDisplay::isImageName('../0123456789abcdef.png'));
        $this->assertFalse(CustomerDisplay::isImageName('logo.png'));
    }

    public function testImages_AcceptsOnlyExistingFilesUpToTheLimit(): void
    {
        $names = [];
        for ($i = 0; $i < 6; $i++) {
            $names[] = $this->createImage(sprintf('%016x', 0xabc000 + $i) . '.png');
        }
        $config = ['customer_display_images' => implode(',', ['missing0000000000.png', '../../index.php', ...$names])];

        $this->assertSame(array_slice($names, 0, CustomerDisplay::MAX_IMAGES), CustomerDisplay::images($config));
    }

    public function testMessage_AcceptsDefaultGreetingWhenEmpty(): void
    {
        $this->assertSame('Open daily', CustomerDisplay::message(['customer_display_message' => ' Open daily ', 'company' => 'Shop']));
        $this->assertSame(lang('Sales.pos_display_welcome', ['Shop']), CustomerDisplay::message(['customer_display_message' => '', 'company' => 'Shop']));
    }

    public function testState_AcceptsIdleWithEmptyCart(): void
    {
        $state = $this->display()->state();

        $this->assertSame('idle', $state['phase']);
        $this->assertSame(CustomerDisplay::THANKS_SECONDS, $state['thanks_seconds']);
    }

    public function testState_AcceptsThanksAfterCompletedSale(): void
    {
        $display = $this->display();
        $display->rememberCompleted(42, '90.00', '100.00', '10.00');

        $state = $display->state();

        $this->assertSame('done', $state['phase']);
        $this->assertSame(['sale' => 42, 'total' => to_currency('90.00'), 'paid' => to_currency('100.00'), 'change' => to_currency('10.00')], $state['done']);
    }

    public function testState_RejectsThanksWithoutChangeOrWhenOld(): void
    {
        $display = $this->display();
        $display->rememberCompleted(7, '50.00', '50.00', '0');
        $this->assertNull($display->state()['done']['change']);

        Services::session()->set('customer_display_done', ['sale_id' => 7, 'total' => '50', 'paid' => '50', 'change' => '0', 'time' => time() - 120]);
        $this->assertSame('idle', $display->state()['phase']);
    }

    private function display(): CustomerDisplay
    {
        return new CustomerDisplay([], Services::session(), new Sale_lib(), new Tax_lib());
    }

    private function createImage(string $name): string
    {
        file_put_contents("$this->directory/$name", 'image');
        $this->created[] = $name;

        return $name;
    }
}
