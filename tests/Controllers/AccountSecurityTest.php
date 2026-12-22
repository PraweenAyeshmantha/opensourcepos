<?php

namespace Tests\Controllers;

use App\Libraries\CloudposPlan;
use App\Libraries\TwoFactor;
use App\Models\Employee;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Encryption;
use Config\OSPOS;
use Config\Services;
use OTPHP\TOTP;

/**
 * @internal
 */
final class AccountSecurityTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private TwoFactor $service;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        service('throttler')->remove('employee-security-1');
        session()->destroy();
        $this->key                     = config(Encryption::class)->key;
        config(Encryption::class)->key = random_bytes(32);
        $this->service                 = new TwoFactor();
        $this->db->table('employee_security')->where('person_id', 1)->delete();
        $this->db->table('app_config')->whereIn('key', ['two_factor_policy', 'two_factor_options'])->delete();
    }

    protected function tearDown(): void
    {
        config(Encryption::class)->key = $this->key;
        $this->db->table('employee_security')->replace(['person_id' => 1, 'prompt' => 0]);
        $this->db->table('app_config')->whereIn('key', ['two_factor_policy', 'two_factor_options'])->delete();
        session()->destroy();
        parent::tearDown();
    }

    public function testIndex_UnavailablePortalDoesNotIssueEmailCode(): void
    {
        $previous = $_ENV['CLOUDPOS_VERIFICATION_MAIL'] ?? null;
        $_ENV['CLOUDPOS_VERIFICATION_MAIL'] = 'true';

        try {
            $flow = ['mail' => ['digest' => 'obsolete']];
            $this->assertFalse($this->service->send($this->service->state(1), 'user@example.test', $flow));
            $this->assertArrayNotHasKey('mail', $flow);
            $this->assertSame('sendFailed', $this->service->sendFailure);
        } finally {
            if ($previous === null) {
                unset($_ENV['CLOUDPOS_VERIFICATION_MAIL']);
            } else {
                $_ENV['CLOUDPOS_VERIFICATION_MAIL'] = $previous;
            }
        }
    }

    public function testIndex_FailingStoreSmtpFallsBackToCloudposMail(): void
    {
        $previous = $_ENV['CLOUDPOS_VERIFICATION_MAIL'] ?? null;
        $_ENV['CLOUDPOS_VERIFICATION_MAIL'] = 'true';
        $settings = &config(OSPOS::class)->settings;
        $saved    = $settings;
        $settings = array_merge($settings, [
            'protocol' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1',
            'smtp_crypto' => '', 'smtp_timeout' => '1', 'email' => 'store@example.test',
        ]);

        try {
            $flow = [];
            $this->assertFalse($this->service->send($this->service->state(1), 'user@example.test', $flow));
            $this->assertSame('sendFailed', $this->service->sendFailure);
        } finally {
            $settings = $saved;
            if ($previous === null) {
                unset($_ENV['CLOUDPOS_VERIFICATION_MAIL']);
            } else {
                $_ENV['CLOUDPOS_VERIFICATION_MAIL'] = $previous;
            }
        }
    }

    public function testIndex_RejectsResendWithinCooldownAndSaysWhichCodeWorks(): void
    {
        $this->service->update($this->service->state(1), ['email' => 'user@example.com'], 'enabled');
        $response = $this->withSession(['twoFactor' => $this->pendingCode($this->login())])->post('security', ['action' => 'send']);
        $response->assertSee(lang('Security2fa.sendWait'));
        $response->assertDontSee(lang('Security2fa.sendError'));

        // A code sent for an earlier sign-in can't be used, so don't send the employee to their inbox.
        $response = $this->withSession(['twoFactor' => $this->login()])->post('security', ['action' => 'send']);
        $response->assertSee(lang('Security2fa.sendRetry'));
        $response->assertDontSee(lang('Security2fa.sendWait'));
    }

    public function testIndex_UsedEmailCodeIsNeverAcceptedAgainAndFreesResend(): void
    {
        $this->service->update($this->service->state(1), ['email' => 'user@example.com'], 'enabled');
        $used = $this->pendingCode($this->login());
        $this->withSession(['twoFactor' => $used])->post('security', ['action' => 'verify', 'code' => '012345'])
            ->assertRedirectTo('home');
        $this->assertSame(0, (int) $this->service->state(1)->sent_at);

        $reuse = ['mail' => $used['mail']] + $this->login();
        $this->withSession(['twoFactor' => $reuse])->post('security', ['action' => 'verify', 'code' => '012345'])
            ->assertSee(lang('Security2fa.invalid'));
        $this->assertNull(session('person_id'));

        $response = $this->withSession(['twoFactor' => $this->login()])->post('security', ['action' => 'send']);
        $response->assertDontSee(lang('Security2fa.sendWait'));
        $response->assertDontSee(lang('Security2fa.sendRetry'));
        $this->assertGreaterThan(0, (int) $this->service->state(1)->sent_at, 'A new code may be sent right after the last one was used.');
    }

    /** A code "012345" sent just now for this sign-in, as send() records it. */
    private function pendingCode(array $flow): array
    {
        $sent = time();
        $this->db->table('employee_security')->where('person_id', 1)->update(['sent_at' => $sent]);
        $flow['mail'] = [
            'digest' => hash_hmac('sha256', '012345', config(Encryption::class)->key),
            'email'  => $this->service->state(1)->email, 'sent' => $sent, 'expires' => time() + 300,
        ];

        return $flow;
    }

    private function login(): array
    {
        $employee = model(Employee::class);
        $this->assertTrue($employee->login('admin', 'pointofsale'));
        $this->assertFalse($employee->is_logged_in());

        return session('twoFactor');
    }

    public function testIndex_FirstLoginCanSkipOnce(): void
    {
        $flow = $this->login();
        $this->assertSame('setup', $flow['mode']);
        $response = $this->withSession(['twoFactor' => $flow])->get('security');
        $response->assertSee(lang('Security2fa.skip'));
        $this->assertStringContainsString('css/account_security.css', $response->getBody());
        $this->assertStringNotContainsString('id="app-rail"', $response->getBody());
        $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'continue'])->assertRedirectTo('home');
        $this->assertSame(1, session('person_id'));
        $this->assertSame(0, (int) $this->service->state(1)->prompt);
    }

    public function testIndex_RequiredPolicyPreventsSkip(): void
    {
        $this->db->table('app_config')->insert(['key' => 'two_factor_policy', 'value' => 'admins']);
        $this->withSession(['twoFactor' => $this->login()])->post('security', ['action' => 'continue'])
            ->assertSee(lang('Security2fa.required'));
        $this->assertNull(session('person_id'));
    }

    public function testIndex_EnrollsAppAndRejectsReplayedCode(): void
    {
        $this->withSession(['twoFactor' => $this->login()])->post('security', ['action' => 'app'])->assertStatus(200);
        $flow = session('twoFactor');
        $otp  = TOTP::createFromSecret($flow['secret']);
        $code = $otp->now();
        $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'confirm', 'code' => $code])
            ->assertSee(lang('Security2fa.saveCodes'));
        $state = $this->service->state(1);
        $this->assertNotSame($flow['secret'], $state->secret);
        $this->assertCount(10, json_decode($state->recovery));
        $flow = $this->login();
        $this->assertSame('login', $flow['mode']);
        $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'verify', 'code' => $code])
            ->assertSee(lang('Security2fa.invalid'));
        $this->assertNull(session('person_id'));
        $this->withSession(['twoFactor' => session('twoFactor')])->post('security', [
            'action' => 'verify', 'code' => $otp->at(time() + 30),
        ])->assertRedirectTo('home');
        $this->assertSame(1, session('person_id'));
    }

    public function testIndex_EmailAndRecoveryCodesAreSingleUse(): void
    {
        $state = $this->service->state(1);
        $this->service->update($state, ['email' => 'user@example.com'], 'enabled');
        $codes = $this->service->recovery($state);
        $flow  = $this->pendingCode($this->login());
        $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'verify', 'code' => '012345'])
            ->assertRedirectTo('home');
        $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'verify', 'code' => '012345'])
            ->assertRedirectTo('login');
        $this->withSession(['twoFactor' => $this->login()])->post('security', ['action' => 'verify', 'code' => $codes[0]])
            ->assertRedirectTo('home');
        $this->withSession(['twoFactor' => $this->login()])->post('security', ['action' => 'verify', 'code' => $codes[0]])
            ->assertSee(lang('Security2fa.invalid'));
    }

    public function testIndex_VerifiedLoginRemembersBrowserForTheDay(): void
    {
        $state = $this->service->state(1);
        $this->service->update($state, ['email' => 'user@example.com'], 'enabled');
        $flow     = $this->pendingCode($this->login());
        $response = $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'verify', 'code' => '012345']);
        $response->assertRedirectTo('home');
        $response->assertCookie(TwoFactor::TRUST_COOKIE . '1');
        $cookie = $response->response()->getCookie(TwoFactor::TRUST_COOKIE . '1');
        $this->assertTrue($cookie->isHTTPOnly());
        $this->assertLessThanOrEqual(strtotime('tomorrow'), $cookie->getExpiresTimestamp());

        $this->assertTrue($this->loginWithCookie($cookie->getValue()), 'A remembered browser signs in without a code.');
        $this->assertFalse($this->loginWithCookie(null), 'A new browser must be asked.');
        $forged = substr($cookie->getValue(), 0, -1) . (str_ends_with($cookie->getValue(), '0') ? '1' : '0');
        $this->assertFalse($this->loginWithCookie($forged), 'A forged cookie must be asked.');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $this->assertFalse($this->loginWithCookie($yesterday . substr($cookie->getValue(), 10)), 'Yesterday\'s browser must be asked.');
        $this->service->update($this->service->state(1), ['email' => 'other@example.com'], 'enabled');
        $this->assertFalse($this->loginWithCookie($cookie->getValue()), 'A changed method ends remembered browsers.');
    }

    public function testIndex_ForgetEndsEveryRememberedBrowser(): void
    {
        $this->service->update($this->service->state(1), ['email' => 'user@example.com'], 'enabled');
        $employee = $this->db->table('employees')->where('person_id', 1)->get()->getRow();
        $cookie   = $this->service->trustCookie($this->service->state(1), $employee)['value'];
        $this->assertTrue($this->loginWithCookie($cookie));

        session()->destroy();
        $this->withSession(['person_id' => 1])->get('security')->assertStatus(200);
        $flow = ['unlocked' => true] + session('twoFactor');
        $this->withSession(['person_id' => 1, 'twoFactor' => $flow])->post('security', ['action' => 'forget'])
            ->assertSee(lang('Security2fa.forgotten'));
        $this->assertFalse($this->loginWithCookie($cookie), 'A forgotten browser must be asked.');

        sleep(1);
        $fresh = $this->service->trustCookie($this->service->state(1), $employee)['value'];
        $this->assertTrue($this->loginWithCookie($fresh), 'A browser verified after forgetting is remembered again.');
    }

    public function testIndex_ShopSwitchedOffNeverAsksForTwoStep(): void
    {
        $this->db->table('app_config')->insert(['key' => 'two_factor_policy', 'value' => 'everyone']);
        $this->service->update($this->service->state(1), ['email' => 'user@example.com'], 'enabled');
        CloudposPlan::useForTesting(CloudposPlan::fromArray([
            'kind' => 'comp', 'seat_limit' => 5, 'access_ends_at' => null, 'grace_ends_at' => null, 'two_step' => false,
        ]));

        try {
            $this->assertTrue(TwoFactor::switchedOff());
            $this->assertTrue(model(Employee::class)->login('admin', 'pointofsale'));
            $this->assertSame(1, session('person_id'));
            $this->assertNull(session('twoFactor'));
            // A lost phone can still be removed with the password alone.
            $page = $this->withSession(['person_id' => 1])->get('security');
            $page->assertSee(lang('Security2fa.cloudposOff'));
            $page->assertDontSee(lang('Security2fa.instructions'));
            $this->withSession(['person_id' => 1, 'twoFactor' => session('twoFactor')])
                ->post('security', ['action' => 'unlock', 'password' => 'pointofsale'])->assertStatus(200);
            $this->assertTrue(session('twoFactor')['unlocked'] ?? false);
            $this->withSession(['person_id' => 1, 'twoFactor' => session('twoFactor')])->post('security', ['action' => 'removeEmail']);
            $this->assertNull($this->service->state(1)->email);
            $this->withSession(['person_id' => 1, 'twoFactor' => session('twoFactor')])->post('security', ['action' => 'app'])
                ->assertSee(lang('Security2fa.unavailable'));
        } finally {
            CloudposPlan::useForTesting(null);
        }
    }

    public function testIndex_OffPolicySignsInWithoutCodeAndKeepsMethods(): void
    {
        $this->service->update($this->service->state(1), ['email' => 'user@example.com'], 'enabled');
        $pending = $this->login();
        $this->assertSame('login', $pending['mode']);
        $this->db->table('app_config')->insert(['key' => 'two_factor_policy', 'value' => 'disabled']);
        $this->assertFalse($this->service->active());
        $this->withSession(['twoFactor' => $pending])->get('security')->assertRedirectTo('home');
        $this->assertSame(1, session('person_id'));
        $this->assertTrue(model(Employee::class)->login('admin', 'pointofsale'));
        $this->assertSame(1, session('person_id'));
        $this->assertNull(session('twoFactor'));
        $this->assertSame('user@example.com', $this->service->state(1)->email);
        $this->db->table('app_config')->where('key', 'two_factor_policy')->update(['value' => 'optional']);
        $this->assertSame('login', $this->login()['mode'], 'Turning the policy back on asks enrolled employees again.');
    }

    private function loginWithCookie(?string $value): bool
    {
        Services::request()->setGlobal('cookie', $value === null ? [] : [TwoFactor::TRUST_COOKIE . '1' => $value]);
        session()->destroy();
        $this->assertTrue(model(Employee::class)->login('admin', 'pointofsale'));
        Services::request()->setGlobal('cookie', []);

        return session('person_id') === 1 && session('twoFactor') === null;
    }

    public function testIndex_ExpiredOrExhaustedChallengeCannotSignIn(): void
    {
        $this->service->update($this->service->state(1), ['email' => 'user@example.com'], 'enabled');
        $flow            = $this->login();
        $flow['expires'] = time() - 1;
        $this->withSession(['twoFactor' => $flow])->get('security')->assertRedirectTo('login');
        $flow             = $this->login();
        $flow['attempts'] = 4;
        $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'verify', 'code' => 'wrong'])
            ->assertRedirectTo('login');
        $this->assertNull(session('person_id'));
        $this->assertNull(session('twoFactor'));
    }

    public function testIndex_AdminAccountShowsOnlyPersonalMethods(): void
    {
        $this->login();
        session()->remove('twoFactor');
        $response = $this->withSession(['person_id' => 1])->post('security', ['action' => 'unlock', 'password' => 'pointofsale']);
        $this->assertStringNotContainsString(lang('Security2fa.policy'), $response->getBody());
        $this->assertStringContainsString('id="app-rail"', $response->getBody());
        $this->assertStringContainsString('css/people_lists.css', $response->getBody());
    }

    public function testIndex_RejectsPasswordOnlyChangesForProtectedAccount(): void
    {
        $this->login();
        session()->remove('twoFactor');
        $state = $this->service->state(1);
        $this->service->update($state, ['email' => 'test@example.com'], 'enabled');
        $this->withSession(['person_id' => 1])->post('security', ['action' => 'removeEmail'])
            ->assertSee(lang('Security2fa.invalid'));
        $this->assertSame('test@example.com', $this->service->state(1)->email);
    }

    public function testIndex_UpgradeNeedsVerificationWithoutOpeningStoreSession(): void
    {
        $state = $this->service->state(1);
        $this->service->update($state, ['email' => 'user@example.com'], 'enabled');
        $codes = $this->service->recovery($state);
        $employee = model(Employee::class);
        $this->assertTrue($employee->login('admin', 'pointofsale', true));
        $flow = session('twoFactor');
        $this->assertSame('upgrade', $flow['mode']);
        $this->assertFalse($employee->is_logged_in());
        $this->withSession(['twoFactor' => $flow])->post('security', [
            'action' => 'verify', 'code' => $codes[0],
        ])->assertRedirectTo('login');
        $this->assertNull(session('person_id'));
    }

    public function testIndex_ExpiredAndSupersededEmailCodesAreRejected(): void
    {
        $this->service->update($this->service->state(1), ['email' => 'user@example.com', 'sent_at' => 2], 'enabled');
        $flow = $this->login();
        $flow['mail'] = [
            'digest' => hash_hmac('sha256', '012345', config(Encryption::class)->key),
            'email' => 'user@example.com', 'sent' => 2, 'expires' => time() - 1,
        ];
        $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'verify', 'code' => '012345'])
            ->assertSee(lang('Security2fa.invalid'));
        $flow['mail']['expires'] = time() + 300;
        $flow['mail']['sent'] = 1;
        $this->withSession(['twoFactor' => $flow])->post('security', ['action' => 'verify', 'code' => '012345'])
            ->assertSee(lang('Security2fa.invalid'));
        $this->assertNull(session('person_id'));
    }

    public function testIndex_ChangeElsewhereLocksPageAgainInsteadOfLeaving(): void
    {
        $this->login();
        session()->remove('twoFactor');
        $this->withSession(['person_id' => 1])->post('security', ['action' => 'unlock', 'password' => 'pointofsale']);

        foreach (['revision' => -1, 'password' => 'outdated'] as $field => $value) {
            $flow = [$field => $value] + session('twoFactor');
            $flow['unlocked'] = true;
            $response = $this->withSession(['person_id' => 1, 'twoFactor' => $flow])->get('security');
            $response->assertStatus(200);
            $response->assertSee(lang('Security2fa.manage'));
            $this->assertArrayNotHasKey('unlocked', session('twoFactor'));
        }
        $flow = ['revision' => -1, 'unlocked' => true] + session('twoFactor');
        $this->withSession(['person_id' => 1, 'twoFactor' => $flow])->post('security', ['action' => 'app']);
        $this->assertArrayNotHasKey('secret', session('twoFactor'));
    }

    public function testIndex_AppSetupKeyIsShortEnoughToType(): void
    {
        $this->withSession(['twoFactor' => $this->login()])->post('security', ['action' => 'app'])->assertStatus(200);
        $this->assertSame(32, strlen(session('twoFactor')['secret']));
    }
}
