<?php
use App\Libraries\TwoFactor;

$securityText = static fn (string $key): string => esc(lang('Security2fa.' . $key));
?>
<?= form_open('config/saveSecurity', ['id' => 'security_config_form', 'class' => 'cfg-cards']) ?>
    <fieldset class="cfg-card cfg-card-wide">
        <legend><?= $securityText('title') ?> (2FA)</legend>
        <?php if ($storeSecurity['cloudposOff']) : ?>
            <p class="alert alert-info" role="status"><?= $securityText('cloudposOff') ?></p>
        <?php endif; ?>
        <div class="cfg-ai-choices">
            <?php foreach (TwoFactor::POLICIES as $policy) : ?>
                <label class="cfg-ai-choice" for="security_<?= $policy ?>">
                    <input type="radio" id="security_<?= $policy ?>" name="policy" value="<?= $policy ?>" <?= $storeSecurity['policy'] === $policy ? 'checked' : '' ?>>
                    <span><b><?= $securityText($policy) ?></b><small><?= $securityText($policy . 'Help') ?></small></span>
                </label>
            <?php endforeach; ?>
        </div>
    </fieldset>
    <fieldset class="cfg-card">
        <legend><?= $securityText('methods') ?></legend>
        <div class="cfg-ai-options">
            <?php foreach (['app', 'email'] as $method) : ?>
                <label for="security_<?= $method ?>">
                    <input type="checkbox" id="security_<?= $method ?>" name="<?= $method ?>" <?= $storeSecurity['options'][$method] ? 'checked' : '' ?>>
                    <span><b><?= $securityText($method) ?></b><small><?= $securityText($method === 'app' ? 'apps' : 'emailHelp') ?></small></span>
                </label>
            <?php endforeach; ?>
        </div>
    </fieldset>
    <fieldset class="cfg-card">
        <legend><?= $securityText('firstLogin') ?></legend>
        <div class="cfg-ai-options">
            <label for="security_prompt">
                <input id="security_prompt" type="checkbox" name="prompt" <?= $storeSecurity['options']['prompt'] ? 'checked' : '' ?>>
                <span><b><?= $securityText('prompt') ?></b><small><?= $securityText('promptHelp') ?></small></span>
            </label>
        </div>
    </fieldset>
    <button type="submit" id="submit_security" hidden><?= $securityText('save') ?></button>
<?= form_close() ?>

<?php if ($storeSecurity['employees']) : ?>
    <fieldset class="cfg-card security-reset-card">
        <legend><?= $securityText('reset') ?></legend>
        <div class="cfg-field">
            <label for="security_employee"><?= esc(lang('Employees.username')) ?></label>
            <select class="form-control" id="security_employee">
                <option value="">—</option>
                <?php foreach ($storeSecurity['employees'] as $employee) : ?>
                    <option value="<?= (int) $employee->person_id ?>"><?= esc($employee->username) ?> · <?= $employee->has_app ? $securityText('app') : '' ?> <?= $employee->has_email ? $securityText('email') : '' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="button" id="security_reset" disabled><?= $securityText('reset') ?></button>
    </fieldset>
<?php endif; ?>

<dialog id="security_proof" aria-labelledby="security_proof_title" aria-describedby="security_summary">
    <form autocomplete="off">
        <header>
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 2 3.5 5v6c0 5 4 9 8.5 11 4.5-2 8.5-6 8.5-11V5L12 2Zm-4 10 3 3 5-6"/>
            </svg>
            <h2 id="security_proof_title"></h2>
            <button type="button" data-proof-close aria-label="<?= esc(lang('Common.close'), 'attr') ?>">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <path d="M6 6l12 12M18 6 6 18"/>
                </svg>
            </button>
        </header>
        <div class="proof-fields">
            <p id="security_summary"></p>
            <label hidden id="security_identity">
                <input type="checkbox" name="confirmed"> <?= $securityText('identity') ?>
            </label>
            <label hidden id="security_require">
                <input type="checkbox" name="require" value="1"> <?= $securityText('requireSetup') ?>
            </label>
            <label><?= $securityText('password') ?>
                <input name="password" type="password" autocomplete="current-password" required autofocus>
            </label>
            <?php if ($storeSecurity['requiresCode']) : ?>
                <label><?= $securityText('code') ?>
                    <input name="code" autocomplete="one-time-code" maxlength="32" required>
                </label>
                <p><?= $securityText('instructions') ?></p>
                <?php if ($storeSecurity['canEmail']) : ?>
                    <button type="button" id="security_send"><?= $securityText('send') ?></button>
                <?php endif; ?>
            <?php endif; ?>
            <p role="status"></p>
        </div>
        <footer>
            <button type="button" data-proof-close><?= esc(lang('Datepicker.cancel')) ?></button>
            <button type="submit"></button>
        </footer>
    </form>
</dialog>
<script>
document.body.appendChild(document.getElementById('security_proof'));
$(function () {
    const settings = document.getElementById('security_config_form');
    const dialog = document.getElementById('security_proof');
    const proof = dialog.querySelector('form');
    const status = dialog.querySelector('[role=status]');
    const employee = document.getElementById('security_employee');
    const reset = document.getElementById('security_reset');
    const send = document.getElementById('security_send');
    const submit = proof.querySelector('button[type=submit]');
    const title = document.getElementById('security_proof_title');
    const identity = document.getElementById('security_identity');
    const failure = <?= json_encode(lang('Security2fa.unavailable')) ?>;
    let target = '';


    function confirmChange(id) {
        target = id;
        status.textContent = '';
        identity.hidden = !id;
        document.getElementById('security_require').hidden = !id;
        proof.elements.confirmed.required = !!id;
        title.textContent = id ? <?= json_encode(lang('Security2fa.reset')) ?> : <?= json_encode(lang('Security2fa.policy')) ?>;
        submit.textContent = id ? <?= json_encode(lang('Security2fa.reset')) ?> : <?= json_encode(lang('Security2fa.save')) ?>;
        submit.classList.toggle('proof-danger', !!id);
        const policy = settings.querySelector('input[name=policy]:checked').closest('label').querySelector('b').textContent;
        const methods = Array.from(settings.querySelectorAll('input[name=app]:checked, input[name=email]:checked'),
            input => input.closest('label').querySelector('b').textContent);
        document.getElementById('security_summary').textContent = id ? employee.selectedOptions[0].text
            : [policy, ...methods].join(' · ');
        dialog.showModal();
    }

    settings.addEventListener('submit', event => {
        event.preventDefault();
        confirmChange('');
    });
    if (reset) {
        employee.addEventListener('change', () => reset.disabled = !employee.value);
        reset.addEventListener('click', () => confirmChange(employee.value));
    }

    function notify(success, message) {
        status.classList.toggle('error', !success);
        status.textContent = message;
    }

    dialog.addEventListener('close', () => proof.reset());
    dialog.querySelectorAll('[data-proof-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
    if (send) {
        send.addEventListener('click', () => {
            send.disabled = true;
            $.post(<?= json_encode(site_url('config/sendSecurityCode')) ?>, {}, null, 'json')
                .done(result => notify(result.success, result.message))
                .fail(() => notify(false, failure))
                .always(() => send.disabled = false);
        });
    }
    proof.addEventListener('submit', event => {
        event.preventDefault();
        const resetId = target;
        const data = $(proof).serializeArray();
        if (target) {
            data.push({ name: 'target', value: target });
        } else {
            data.push(...$(settings).serializeArray());
        }
        submit.disabled = true;
        $.post(target ? <?= json_encode(site_url('config/resetSecurity')) ?> : settings.action, $.param(data), null, 'json')
            .done(result => {
                if (!result.success) {
                    notify(false, result.message);
                    return;
                }
                if (resetId) {
                    Array.from(employee.options).find(option => option.value === resetId)?.remove();
                    employee.value = '';
                    reset.disabled = true;
                } else {
                    const policy = settings.querySelector('input[name=policy]:checked');
                    document.querySelector('[data-cfg-tile=security] small').textContent =
                        <?= json_encode(lang('Security2fa.title')) ?> + ' · ' + policy.closest('label').querySelector('b').textContent;
                }
                dialog.close();
                $.notify({message: result.message}, {type: 'success'});
            })
            .fail(() => notify(false, failure))
            .always(() => submit.disabled = false);
    });
});
</script>
