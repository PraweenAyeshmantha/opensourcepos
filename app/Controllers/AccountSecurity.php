<?php

namespace App\Controllers;

use App\Libraries\MY_Migration;
use App\Libraries\TwoFactor;
use App\Models\Employee;
use App\Models\Module;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use Config\Services;
use OTPHP\TOTP;
use Throwable;

class AccountSecurity extends BaseController
{
    private TwoFactor $security;
    private array $flow;
    private object $state;
    private object $employee;
    private string $message = '';
    private array $codes    = [];

    public function index(): ResponseInterface
    {
        $this->response->noCache();
        $this->security = new TwoFactor();
        $this->flow     = session('twoFactor') ?? [];
        $id             = (int) (session('person_id') ?: ($this->flow['id'] ?? 0));
        if (! $id) {
            return redirect()->to('login');
        }
        $employee = db_connect()->table('employees')->where(['person_id' => $id, 'deleted' => 0])->get()->getRow();
        if (! $employee) {
            return $this->cancel();
        }
        $this->employee = $employee;
        $this->state    = $this->security->state($id);
        $revision       = (int) $this->state->revision;
        $password       = hash('sha256', $employee->password);
        $account        = (bool) session('person_id');
        if ($account && (! $this->flow || $this->flow['expires'] <= time())) {
            $this->flow = [
                'mode'    => 'account', 'id' => $id, 'revision' => $revision, 'password' => $password,
                'expires' => time() + 300, 'attempts' => 0,
            ];
        }
        if ($this->flow['id'] !== $id || $this->flow['expires'] <= time()
                                      || $this->flow['revision'] !== $revision || $this->flow['password'] !== $password
                                      || $account !== ($this->flow['mode'] === 'account')) {
            return $this->cancel();
        }

        $admin  = $account && model(Employee::class)->isAdmin($id);
        $action = $this->request->getMethod() === 'POST' ? (string) $this->request->getPost('action') : '';
        if ($action === 'cancel') {
            return $this->cancel();
        }

        try {
            if ($action !== '') {
                $result = $this->handle($action, $admin);
                if ($result) {
                    return $result;
                }
            }
            if ($this->flow['attempts'] >= 5) {
                session()->remove(['person_id', 'twoFactor']);
                session()->destroy();

                return redirect()->to('login');
            }
            $this->flow['revision'] = (int) $this->state->revision;
            session()->set('twoFactor', $this->flow);
            $qr = isset($this->flow['secret']) ? $this->security->qr(
                $this->flow['secret'],
                $employee->username,
                config(OSPOS::class)->settings['company'] ?? 'OSPOS',
            ) : null;

            $shell = ['config' => config(OSPOS::class)->settings];
            if ($account) {
                $employees                = model(Employee::class);
                $shell['user_info']       = $employees->get_logged_in_employee_info();
                $shell['allowed_modules'] = model(Module::class)->getNavigationModules(
                    $id,
                    session('menu_group'),
                    $employees->has_module_grant('office', $id),
                );
                $shell['controller_name'] = 'security';
            }

            return $this->response->setBody(view('account_security', $shell + [
                'security'  => $this->security, 'state' => $this->state, 'flow' => $this->flow,
                'admin'     => $admin, 'qr' => $qr, 'codes' => $this->codes, 'message' => $this->message,
                'email'     => db_connect()->table('people')->where('person_id', $id)->get()->getRow()->email ?? '',
                'employees' => $admin ? db_connect()->table('employees')->select('employees.person_id, username')
                    ->select('f.email IS NOT NULL AS has_email, f.secret IS NOT NULL AS has_app', false)
                    ->join('employee_security f', 'employees.person_id = f.person_id', 'left')
                    ->where('deleted', 0)->where('employees.person_id !=', $id)->get()->getResult() : [],
            ]));
        } catch (Throwable $exception) {
            log_message('error', 'Account security operation failed at {file}:{line}', [
                'file' => $exception->getFile(), 'line' => $exception->getLine(),
            ]);
            session()->remove('twoFactor');

            return $this->response->setStatusCode(503)->setBody(esc(lang('Security2fa.unavailable')));
        }
    }

    private function cancel(): ResponseInterface
    {
        session()->remove('twoFactor');

        return redirect()->to(session('person_id') ? 'home' : 'login');
    }

    private function finish(): ResponseInterface
    {
        session()->remove('twoFactor');
        if ($this->flow['mode'] === 'upgrade') {
            $migration = new MY_Migration(config('Migrations'));
            $migration->migrateToCI4();
            $migration->setNamespace('App')->latest();

            return redirect()->to('login');
        }
        session()->regenerate(true);
        session()->set('person_id', $this->flow['id']);

        return redirect()->to('home');
    }

    private function handle(string $action, bool $admin): ?ResponseInterface
    {
        $state   = $this->state;
        $service = $this->security;
        $enabled = $service->enabled($state);
        $mode    = $this->flow['mode'];
        $code    = trim((string) $this->request->getPost('code'));
        if (in_array($action, ['verify', 'confirm', 'unlock'], true)
            && ! Services::throttler()->check('employee-security-' . $state->person_id, 10, 300)) {
            $this->flow['attempts'] = 5;

            return $this->failed();
        }
        if ($action === 'send' && $state->email && empty($this->flow['unlocked'])) {
            $this->message = $service->send($state, $state->email, $this->flow) ? 'sent' : 'sendError';

            return null;
        }
        if ($mode === 'login' || $mode === 'upgrade') {
            if ($action === 'verify' && $service->verify($state, $this->flow, $code)) {
                return $this->finish();
            }

            return $this->failed();
        }
        if ($mode === 'account' && empty($this->flow['unlocked'])) {
            if ($action !== 'unlock' || ! password_verify((string) $this->request->getPost('password'), $this->employee->password)
                                     || ($enabled && ! $service->verify($state, $this->flow, $code))) {
                return $this->failed();
            }
            $this->flow['unlocked'] = true;
            unset($this->flow['mail']);

            return null;
        }
        if ($action === 'discard') {
            unset($this->flow['secret'], $this->flow['mail']);

            return null;
        }
        if ($action === 'continue') {
            if (! $enabled && $service->required($state)) {
                $this->message = 'required';

                return null;
            }
            if (! $enabled && $state->prompt) {
                $service->update($state, ['prompt' => 0], 'skipped');
            }

            return $this->finish();
        }
        if ($admin && $action === 'policy') {
            $policy  = $this->request->getPost('policy');
            $options = [];

            foreach (['app', 'email', 'prompt'] as $key) {
                $options[$key] = (bool) $this->request->getPost($key);
            }
            if (is_string($policy) && $service->savePolicy($policy, $options)) {
                $service->update($state, [], 'policy_' . $policy);
                $this->message = 'saved';
            } else {
                $this->message = 'policyError';
            }

            return null;
        }
        if ($admin && $action === 'reset') {
            $id = (int) $this->request->getPost('target');
            if ($id !== $this->flow['id'] && $id > 0 && $this->request->getPost('confirmed')
                && model(Employee::class)->canModifyEmployee($id, $this->flow['id'])
                && db_connect()->table('employees')->where(['person_id' => $id, 'deleted' => 0])->countAllResults()) {
                $service->update($service->state($id), [
                    'prompt' => 2, 'secret' => null, 'email' => null, 'recovery' => null, 'last_step' => 0,
                ], 'admin_reset');
                $this->message = 'saved';
            }

            return null;
        }
        if ($action === 'renew' && $enabled) {
            $this->codes = $service->recovery($state);

            return null;
        }
        if (in_array($action, ['removeApp', 'removeEmail'], true) && $mode === 'account') {
            $changes = $action === 'removeApp' ? ['secret' => null, 'last_step' => 0] : ['email' => null];
            if (! $service->enabled((object) array_replace((array) $state, $changes))) {
                if ($service->required($state)) {
                    $this->message = 'required';

                    return null;
                }
                $changes['recovery'] = null;
            }
            $service->update($state, $changes, $action);
            unset($this->flow['mail'], $this->flow['secret']);
            $this->message = 'saved';

            return null;
        }
        if (! $service->available() || ($service->policy() === 'disabled' && ! $service->required($state))) {
            $this->message = 'unavailable';

            return null;
        }
        $options = $service->options();
        $method  = $action === 'confirm' ? (isset($this->flow['secret']) ? 'app' : 'email') : $action;
        if (empty($options[$method])) {
            $this->message = 'unavailable';

            return null;
        }
        if ($action === 'app' && ! $state->secret) {
            $this->flow['secret'] = TOTP::create()->getSecret();
            unset($this->flow['mail']);
        } elseif ($action === 'email' && ! $state->email) {
            unset($this->flow['secret']);
            $email         = trim((string) $this->request->getPost('email'));
            $this->message = $service->send($state, $email, $this->flow) ? 'sent' : 'sendError';
        } elseif ($action === 'confirm') {
            if (isset($this->flow['secret']) && ! $state->secret) {
                $step = $service->step($this->flow['secret'], $code);
                if ($step === null) {
                    return $this->failed();
                }
                $changes = ['secret' => base64_encode(Services::encrypter()->encrypt($this->flow['secret'])), 'last_step' => $step];
            } elseif (isset($this->flow['mail']) && ! $state->email) {
                $email = $this->flow['mail']['email'];
                if (! $service->checkMail($state, $this->flow, $code)) {
                    return $this->failed();
                }
                $changes = ['email' => $email];
            } else {
                return $this->failed();
            }
            $service->update($state, $changes + ['prompt' => 0], 'enabled');
            unset($this->flow['secret'], $this->flow['mail']);
            if (! $enabled) {
                $this->codes = $service->recovery($state);
            }
            $this->message = 'saved';
        }

        return null;
    }

    private function failed(): ?ResponseInterface
    {
        $this->security->audit($this->state, 'verification_failed');
        $this->flow['attempts']++;
        $this->message = 'invalid';

        return null;
    }
}
