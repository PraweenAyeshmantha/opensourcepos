# Employee two-factor authentication

## Deployment

1. Back up each store database and its encryption key. Install the locked Composer dependencies and run the application migrations for each store. Use HTTPS, a trusted host configuration, a working session store and synchronized server time.
2. Set a unique, stable random key of at least 32 bytes in `encryption.key` or `ENCRYPTION_KEY` before enrollment. Keep the same key across replicas. Retain the previous key when rotating it. Test authenticator verification after any key change.
3. For hosted shops, deploy the matching CloudPOS portal and Compose files before upgrading OSPOS. Set MAIL_TRANSPORT=smtp and MAIL_FROM=no-reply@cloudpos.web.lk on the portal with its existing SMTP credentials. Mount the verification_socket volume read-only on shops and writable on the portal. Hosted verification fails if the portal cannot deliver. Standalone stores use their own email settings unless CLOUDPOS_VERIFICATION_MAIL=true enables the same socket. Test delivery before requiring email verification. The verification address is confirmed separately and stays unchanged when employee contact details change.
4. Start with the optional policy. Test both methods and recovery on a noncritical account. Verify that issuing a new email code invalidates the previous one. Keep a second administrator or securely stored recovery codes available before requiring enrollment.
5. Use **Settings → System → Security** as an administrator. Requiring enrollment is only possible once your own account has a verification method. Select which methods can be enrolled and whether to offer optional setup at first login. Restrictions on new enrollment preserve existing methods. Required enrollment overrides the optional prompt setting.

## Employee experience

New employees and the administrator of a fresh installation see setup on first password login. Employees present during an upgrade keep their current login experience under the default policy. Select your name and **Account security** to enroll or change methods. Re-enter your password and, if enrolled, provide a verification code. Use a personal mailbox and avoid shared employee accounts.

Scan the QR code or enter its key manually in a TOTP app. Confirm with a six-digit code. To add email, request a code and enter it within five minutes. Wait 60 seconds before requesting a replacement. If both are enabled, either method can verify a login. A code already used for setup or login cannot be reused.

Save the ten recovery codes privately. Each works once. Replacing them invalidates the entire previous set. A pending sign-in expires after five minutes or five failures. First-login setup expires after fifteen minutes. Verification is also rate limited per employee.

## Recovery and operations

An administrator can verify the employee's identity through the store's established procedure, then open **Settings → System → Security**, select the employee under **Reset employee verification** and confirm the reset with their own credentials. This removes both methods and recovery codes and forces enrollment after the next password login. Reset the password separately if compromise is suspected. A reset does not terminate existing signed-in sessions.

For a sole administrator who has lost all methods and recovery codes, contact the authorized store operator. After independent ownership checks, take the store offline, back up the database and invalidate sessions. Within that store only, clear the affected employee's secret, email and recovery values, reset last_step, increment revision and set prompt to 2 in the employee_security table. Record the operator action, restore access and supervise re-enrollment. Never share enrollment secrets or recovery codes.

The security_events table records actions, employee and actor IDs and UTC timestamps. Use the configured database prefix. Include these records in the store's retention policy. Rolling back the security migration drops enrollment data and event history. Restore a matched application, database and key backup if rollback is required.
