<?php

namespace App\Libraries;

use App\Models\Appconfig;
use App\Models\Employee;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use Config\Cookie;
use Config\Encryption;
use Config\OSPOS;
use Config\Services;
use OTPHP\TOTP;
use RuntimeException;
use Throwable;

class TwoFactor
{
    public const POLICIES = ['optional', 'admins', 'everyone', 'disabled'];
    public const TRUST_COOKIE = 'cloudpos_2step_';

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    public function state(int $id): object
    {
        $table = $this->db->table('employee_security');
        $row   = $table->where('person_id', $id)->get()->getRow();
        if (! $row) {
            $table->ignore(true)->insert(['person_id' => $id, 'prompt' => 1]);
            $row = $table->where('person_id', $id)->get()->getRow();
        }

        return $row;
    }

    public function policy(): string
    {
        return model(Appconfig::class)->get_value('two_factor_policy', 'optional');
    }

    public function options(): array
    {
        $stored = model(Appconfig::class)->get_value('two_factor_options', '');

        return array_replace(['app' => true, 'email' => true, 'prompt' => true], json_decode($stored, true) ?: []);
    }

    public function savePolicy(string $policy, array $options): bool
    {
        if (! in_array($policy, self::POLICIES, true) || (! $options['app'] && ! $options['email'])
                                                      || (! $this->available() && in_array($policy, ['admins', 'everyone'], true))) {
            return false;
        }
        $this->db->transStart();
        $this->db->table('app_config')->replace(['key' => 'two_factor_policy', 'value' => $policy]);
        $this->db->table('app_config')->replace(['key' => 'two_factor_options', 'value' => json_encode($options)]);

        return $this->db->transComplete();
    }

    public function required(object $state): bool
    {
        if (! $this->active()) {
            return false;
        }
        $policy = $this->policy();

        return (int) $state->prompt === 2 || $policy === 'everyone'
                                          || ($policy === 'admins' && model(Employee::class)->isAdmin((int) $state->person_id));
    }

    public function enabled(object $state): bool
    {
        return $state->secret !== null || $state->email !== null;
    }

    /** CloudPOS can switch 2-step off for a whole shop; then nothing here may ask for it. */
    public static function switchedOff(): bool
    {
        return CloudposPlan::current()?->twoStepAllowed() === false;
    }

    /**
     * False while CloudPOS has switched 2-step off for the shop or the store policy is Off. Then
     * nobody is asked for a code and nobody can set up a method, but saved methods are kept and
     * can still be removed with the password alone (for example after a lost phone).
     */
    public function active(): bool
    {
        return ! self::switchedOff() && $this->policy() !== 'disabled';
    }

    private function trustSignature(object $state, object $employee, string $day, string $issued, string $nonce): string
    {
        $key = hash_hmac('sha256', 'employee-2step-browser', config(Encryption::class)->key);

        // A new password or any change to the employee's methods ends every remembered browser.
        return hash_hmac('sha256', implode('|', [
            (int) $state->person_id, $day, $issued, $nonce, $employee->password, $state->secret ?? '', $state->email ?? '',
        ]), $key);
    }

    /** Ends every browser remembered for this employee so far; each one is asked again. */
    public function forgetBrowsers(object $state): void
    {
        $this->audit($state, 'browsers_forgotten');
    }

    private function browsersForgottenAt(object $state): int
    {
        $row = $this->db->table('security_events')->selectMax('created_at', 'at')
            ->where(['person_id' => (int) $state->person_id, 'event' => 'browsers_forgotten'])->get()->getRow();

        return $row && $row->at ? (int) strtotime($row->at . ' UTC') : 0;
    }

    /**
     * Cookie that spares this browser further 2-step checks for this employee until the end of
     * the store's day. Any other browser has no such cookie and is always asked.
     */
    public function trustCookie(object $state, object $employee): array
    {
        $day    = date('Y-m-d');
        $issued = (string) time();
        $nonce  = bin2hex(random_bytes(16));

        return [
            'name'     => self::TRUST_COOKIE . (int) $state->person_id,
            'value'    => $day . '.' . $issued . '.' . $nonce . '.' . $this->trustSignature($state, $employee, $day, $issued, $nonce),
            'expire'   => max(60, strtotime('tomorrow') - time()),
            'path'     => '/',
            // Same rule as the session cookie: CodeIgniter refuses a Secure cookie on a request it sees as plain HTTP.
            'secure'   => config(Cookie::class)->secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    private function trustedBrowser(object $state, object $employee): bool
    {
        $request = Services::request();
        if (! $request instanceof IncomingRequest || ! $this->available()) {
            return false;
        }
        $value = $request->getCookie(self::TRUST_COOKIE . (int) $state->person_id);
        if (! is_string($value) || ! preg_match('/^(\d{4}-\d{2}-\d{2})\.(\d{1,12})\.([0-9a-f]{32})\.([0-9a-f]{64})$/D', $value, $parts)) {
            return false;
        }

        return $parts[1] === date('Y-m-d')
            && hash_equals($this->trustSignature($state, $employee, $parts[1], $parts[2], $parts[3]), $parts[4])
            && (int) $parts[2] > $this->browsersForgottenAt($state);
    }

    public function begin(object $employee, bool $upgrade): void
    {
        $session = session();
        $session->remove(['person_id', 'twoFactor']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $session->regenerate(true);
        }
        $id = (int) $employee->person_id;
        if (($upgrade && ! $this->db->tableExists('employee_security')) || ! $this->active()) {
            if (! $upgrade) {
                $session->set('person_id', $id);
            }

            return;
        }
        $state   = $this->state($id);
        $enabled = $this->enabled($state);
        if (! $enabled && ($upgrade || (! $this->required($state)
            && (! $state->prompt || ! $this->options()['prompt'])))) {
            if (! $upgrade) {
                $session->set('person_id', $id);
            }

            return;
        }
        if ($enabled && ! $upgrade && $this->trustedBrowser($state, $employee)) {
            $this->audit($state, 'trusted_browser');
            $session->set('person_id', $id);

            return;
        }
        $session->set('twoFactor', [
            'id'       => $id,
            'password' => hash('sha256', $employee->password),
            'revision' => (int) $state->revision,
            'mode'     => $upgrade ? 'upgrade' : ($enabled ? 'login' : 'setup'),
            'expires'  => time() + ($enabled ? 300 : 900),
            'attempts' => 0,
        ]);
    }

    public function update(object $state, array $changes, string $event): void
    {
        $changes['revision'] = (int) $state->revision + 1;
        $this->db->table('employee_security')->where([
            'person_id' => $state->person_id, 'revision' => $state->revision,
        ])->update($changes);
        if ($this->db->affectedRows() !== 1) {
            throw new RuntimeException('Expired security state');
        }

        foreach ($changes as $field => $value) {
            $state->{$field} = $value;
        }
        $this->audit($state, $event);
    }

    public function audit(object $state, string $event): void
    {
        $this->db->table('security_events')->insert([
            'person_id'  => $state->person_id,
            'actor'      => session('person_id') ?: $state->person_id,
            'event'      => $event,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function available(): bool
    {
        return strlen(config(Encryption::class)->key) >= 32;
    }

    public function qr(string $secret, string $label, string $issuer): string
    {
        $otp = TOTP::createFromSecret($secret);
        $otp->setLabel(str_replace(':', '-', $label));
        $otp->setIssuer(str_replace(':', '-', $issuer ?: 'CloudPOS'));
        $writer = new Writer(new ImageRenderer(new RendererStyle(240), new SvgImageBackEnd()));

        return 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($otp->getProvisioningUri()));
    }

    public function step(string $secret, string $code): ?int
    {
        $otp = TOTP::createFromSecret($secret);
        $now = intdiv(time(), 30);

        foreach ([$now, $now - 1, $now + 1] as $step) {
            if (hash_equals($otp->at($step * 30), $code)) {
                return $step;
            }
        }

        return null;
    }

    public string $sendFailure = 'sendError';

    private function hostedMail(): bool
    {
        return defined('CLOUDPOS_TENANT_DIR') || env('CLOUDPOS_VERIFICATION_MAIL', false);
    }

    private function storeSmtpConfigured(): bool
    {
        $settings = config(OSPOS::class)->settings;

        return ($settings['protocol'] ?? '') === 'smtp'
            && trim((string) ($settings['smtp_host'] ?? '')) !== ''
            && filter_var($settings['email'] ?? '', FILTER_VALIDATE_EMAIL) !== false;
    }

    private function deliverCode(string $email, string $code): bool
    {
        if (! $this->hostedMail()) {
            return (new Email_lib())->sendEmail($email, lang('Security2fa.subject'), lang('Security2fa.body', [$code]));
        }

        // A store's own SMTP goes first; CloudPOS no-reply covers unconfigured or failing store mail.
        if ($this->storeSmtpConfigured()) {
            try {
                if ((new Email_lib())->sendEmail($email, lang('Security2fa.subject'), lang('Security2fa.body', [$code]))) {
                    return true;
                }
            } catch (Throwable) {
            }
            log_message('warning', 'Store SMTP could not send a verification code; using CloudPOS mail.');
        }

        $company = config(OSPOS::class)->settings['company'] ?? '';
        $store   = preg_replace('/[^\p{L}\p{M}\p{N} &()_-]+/u', ' ', $company);
        $shop    = defined('CLOUDPOS_TENANT_DIR') ? basename((string) constant('CLOUDPOS_TENANT_DIR')) : '';
        $payload = json_encode([
            'email' => $email,
            'code'  => $code,
            'store' => trim(mb_substr($store ?? '', 0, 80)) ?: 'CloudPOS',
            // CloudPOS caps codes per shop, so a single shop cannot flood other inboxes.
            ...(preg_match('/^s[0-9a-f]{24}$/D', $shop) ? ['shop' => $shop] : []),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";

        $socket = @stream_socket_client('unix:///run/cloudpos-mail/verification.sock', $errno, $error, 2);
        if (! $socket) {
            return false;
        }

        try {
            stream_set_timeout($socket, 15);

            return fwrite($socket, $payload) === strlen($payload) && fgets($socket, 16) === "OK\n";
        } finally {
            fclose($socket);
        }
    }

    public function send(object $state, string $email, array &$flow): bool
    {
        // Hosted codes are sent by CloudPOS, so never point employees at store email settings.
        $this->sendFailure = $this->hostedMail() ? 'sendFailed' : 'sendError';
        if (! $this->available() || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            return false;
        }
        $sent = time();
        $this->db->table('employee_security')->where('person_id', $state->person_id)
            ->where('sent_at <=', time() - 60)->update(['sent_at' => $sent]);
        if ($this->db->affectedRows() !== 1) {
            // Only a code sent for this sign-in can still be used; one from another sign-in never can.
            $pending           = $flow['mail'] ?? null;
            $this->sendFailure = $pending && $pending['sent'] === (int) $state->sent_at && $pending['expires'] > time()
                ? 'sendWait' : 'sendRetry';

            return false;
        }
        unset($flow['mail']);
        $code = sprintf('%06d', random_int(0, 999999));

        try {
            if (! $this->deliverCode($email, $code)) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        $flow['mail'] = [
            'email'  => $email, 'sent' => $sent, 'expires' => time() + 300,
            'digest' => hash_hmac('sha256', $code, config(Encryption::class)->key),
        ];

        return true;
    }

    public function checkMail(object $state, array &$flow, string $code): bool
    {
        $mail = $flow['mail'] ?? null;
        if (! $mail || $mail['expires'] <= time() || $mail['sent'] !== (int) $state->sent_at
                    || ! hash_equals($mail['digest'], hash_hmac('sha256', $code, config(Encryption::class)->key))) {
            return false;
        }
        // Use the code up in the database: no other tab or sign-in can use it again, and a new
        // code can be requested straight away instead of after the resend wait.
        $this->db->table('employee_security')->where(['person_id' => $state->person_id, 'sent_at' => $mail['sent']])
            ->update(['sent_at' => 0]);
        if ($this->db->affectedRows() !== 1) {
            return false;
        }
        $state->sent_at = 0;
        unset($flow['mail']);

        return true;
    }

    public function verify(object $state, array &$flow, string $code): bool
    {
        if ($state->email && ($flow['mail']['email'] ?? null) === $state->email
            && $this->checkMail($state, $flow, $code)) {
            $this->update($state, [], 'email_verified');

            return true;
        }
        if ($state->secret && preg_match('/^\d{6}$/D', $code)) {
            try {
                $secret = Services::encrypter()->decrypt(base64_decode($state->secret, true));
                $step   = $this->step($secret, $code);
                if ($step !== null && $step > (int) $state->last_step) {
                    $this->update($state, ['last_step' => $step], 'app_verified');

                    return true;
                }
            } catch (Throwable) {
                return false;
            }
        }
        $codes = json_decode($state->recovery ?? '[]', true);
        $index = array_search(hash('sha256', strtoupper($code)), $codes, true);
        if ($index === false) {
            return false;
        }
        unset($codes[$index]);
        $this->update($state, ['recovery' => json_encode(array_values($codes))], 'recovery_used');

        return true;
    }

    public function recovery(object $state): array
    {
        $codes = [];

        for ($i = 0; $i < 10; $i++) {
            $codes[] = implode('-', str_split(strtoupper(bin2hex(random_bytes(10))), 5));
        }
        $this->update($state, ['recovery' => json_encode(array_map(
            static fn (string $code): string => hash('sha256', $code),
            $codes,
        ))], 'recovery_generated');

        return $codes;
    }
}
