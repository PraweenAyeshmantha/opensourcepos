<?php

namespace App\Libraries;

/**
 * The CloudPOS plan of this shop, when the register runs as a CloudPOS SaaS
 * shop. The SaaS boot file defines CLOUDPOS_TENANT_DIR, and the platform
 * writes subscription.json there (root-owned, read-only for the web server).
 *
 * Self-hosted installs (no CLOUDPOS_TENANT_DIR) and shops without a plan file
 * get null from current() and are never restricted.
 *
 * Stages: active (usable) → grace (usable, ends soon) → locked (no access).
 *
 * Plan file version 2 (CloudPOS admin console) adds: kind "comp" (free forever: no dates),
 * locked + lock_reason ("admin" or "suspended") + lock_message, unlock_until (an admin let a
 * locked shop work until then), and a null delete_at while no deletion is scheduled.
 * two_step false (admin console switch) turns employee 2-step verification off for the shop.
 */
final class CloudposPlan
{
    public const FILE = 'subscription.json';

    /** One line per refused new user, read by the platform for the admin console. */
    public const SEAT_REFUSALS_FILE = 'writable/cloudpos-seat-refusals.log';

    private static ?self $current = null;
    private static bool $loaded = false;

    private function __construct(
        private readonly string $kind,
        private readonly int $seatLimit,
        private readonly ?int $accessEndsAt,
        private readonly ?int $graceEndsAt,
        private readonly ?int $deleteAt,
        private readonly bool $forcedLock,
        private readonly ?string $lockReason,
        private readonly string $lockMessage,
        private readonly ?int $unlockUntil,
        private readonly string $supportEmail,
        private readonly string $accountUrl,
        private readonly int $now,
        private readonly bool $twoStep = true,
    ) {
    }

    public static function current(): ?self
    {
        if (!self::$loaded) {
            self::$loaded  = true;
            self::$current = defined('CLOUDPOS_TENANT_DIR')
                ? self::fromFile(constant('CLOUDPOS_TENANT_DIR') . '/' . self::FILE)
                : null;
        }

        return self::$current;
    }

    /**
     * Replaces the plan for this request (tests).
     */
    public static function useForTesting(?self $plan): void
    {
        self::$current = $plan;
        self::$loaded  = true;
    }

    public static function fromFile(string $file, ?int $now = null): ?self
    {
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            log_message('error', 'CloudPOS plan file is unreadable; the shop is not restricted.');
            return null;
        }

        return self::fromArray($data, $now);
    }

    public static function fromArray(array $data, ?int $now = null): ?self
    {
        $time = static function (mixed $value): int|false|null {
            if ($value === null) {
                return null;
            }

            return is_string($value) && $value !== '' ? strtotime($value) : false;
        };
        $kind   = in_array($data['kind'] ?? 'trial', ['trial', 'paid', 'comp'], true) ? ($data['kind'] ?? 'trial') : 'trial';
        $access = $time($data['access_ends_at'] ?? null);
        $grace  = $time($data['grace_ends_at'] ?? null);
        $delete = $time($data['delete_at'] ?? null);
        $unlock = $time($data['unlock_until'] ?? null);
        $seats  = filter_var($data['seat_limit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $datesValid = $kind === 'comp'
            ? $access !== false && $grace !== false
            : is_int($access) && is_int($grace) && $grace >= $access;
        if (!$datesValid || $delete === false || $unlock === false || $seats === false) {
            log_message('error', 'CloudPOS plan file is invalid; the shop is not restricted.');
            return null;
        }

        $reason = in_array($data['lock_reason'] ?? null, ['admin', 'suspended'], true) ? $data['lock_reason'] : null;

        return new self(
            $kind,
            $seats,
            $kind === 'comp' ? null : $access,
            $kind === 'comp' ? null : $grace,
            $kind === 'comp' ? null : $delete,
            ($data['locked'] ?? false) === true,
            $reason,
            mb_substr(trim((string) ($data['lock_message'] ?? '')), 0, 300),
            $unlock,
            (string) ($data['support_email'] ?? 'support@cloudpos.web.lk'),
            (string) ($data['account_url'] ?? 'https://cloudpos.web.lk/signin'),
            $now ?? time(),
            ($data['two_step'] ?? true) !== false,
        );
    }

    /**
     * False when CloudPOS has switched 2-step verification off for this shop in the admin console.
     */
    public function twoStepAllowed(): bool
    {
        return $this->twoStep;
    }

    public function stage(): string
    {
        if ($this->forcedLock) {
            return 'locked';
        }
        if ($this->kind === 'comp' || $this->now < $this->accessEndsAt) {
            return 'active';
        }
        if ($this->now < $this->graceEndsAt || $this->isTemporarilyUnlocked()) {
            return 'grace';
        }

        return 'locked';
    }

    public function isLocked(): bool
    {
        return $this->stage() === 'locked';
    }

    /**
     * An admin let this shop work until unlock_until although its plan has ended.
     */
    public function isTemporarilyUnlocked(): bool
    {
        return !$this->forcedLock && $this->unlockUntil !== null && $this->now < $this->unlockUntil
            && $this->graceEndsAt !== null && $this->now >= $this->graceEndsAt;
    }

    public function isComp(): bool
    {
        return $this->kind === 'comp';
    }

    /**
     * Why the shop is locked: 'plan' (its plan ended), 'admin' (paused by CloudPOS) or
     * 'suspended' (the owner's account is suspended). Null while it is usable.
     */
    public function lockReason(): ?string
    {
        if (!$this->isLocked()) {
            return null;
        }

        return $this->forcedLock ? ($this->lockReason ?? 'admin') : 'plan';
    }

    public function lockMessage(): string
    {
        return $this->lockMessage;
    }

    public function isTrial(): bool
    {
        return $this->kind === 'trial';
    }

    public function seatLimit(): int
    {
        return $this->seatLimit;
    }

    /**
     * "1 user" or "up to 3 users".
     */
    private function userLimit(): string
    {
        return $this->seatLimit === 1 ? '1 user' : "up to {$this->seatLimit} users";
    }

    /**
     * Whole days (rounded up) until access ends; 0 once it has ended.
     */
    public function daysLeft(): int
    {
        return $this->accessEndsAt === null ? 0 : max(0, (int) ceil(($this->accessEndsAt - $this->now) / 86400));
    }

    /** Null for free forever. */
    public function accessEndsAt(): ?int
    {
        return $this->accessEndsAt;
    }

    public function graceEndsAt(): ?int
    {
        return $this->graceEndsAt;
    }

    /** When the shop will be deleted; null while no deletion is scheduled (free forever, on hold, paused). */
    public function deleteAt(): ?int
    {
        return $this->deleteAt;
    }

    public function unlockUntil(): ?int
    {
        return $this->unlockUntil;
    }

    public function supportEmail(): string
    {
        return $this->supportEmail;
    }

    public function accountUrl(): string
    {
        return $this->accountUrl;
    }

    /**
     * Banner shown to signed-in users, or null when nothing needs saying.
     *
     * @return array{level: string, text: string}|null
     */
    public function banner(): ?array
    {
        $date = static fn (int $time): string => gmdate('j M Y', $time);
        $what = $this->isTrial() ? 'free trial' : 'plan';

        if ($this->kind === 'comp' || $this->forcedLock) {
            return null;
        }

        if ($this->isTemporarilyUnlocked()) {
            return [
                'level' => 'warning',
                'text'  => "Your CloudPOS $what has ended. CloudPOS keeps this shop open until " . gmdate('j M Y H:i', $this->unlockUntil)
                    . ' UTC. Contact ' . $this->supportEmail . ' to keep it.',
            ];
        }

        if ($this->stage() === 'grace') {
            return [
                'level' => 'danger',
                'text'  => "Your CloudPOS $what has ended. This shop will be locked on " . $date($this->graceEndsAt)
                    . '. Contact ' . $this->supportEmail . ' to keep it.',
            ];
        }

        if ($this->stage() !== 'active') {
            return null;
        }

        $days = $this->daysLeft();
        $left = $days === 1 ? '1 day' : "$days days";

        if ($this->isTrial()) {
            return [
                'level' => $days <= 7 ? 'warning' : 'info',
                'text'  => "CloudPOS free trial: $left left (until " . $date($this->accessEndsAt) . "), " . $this->userLimit() . '.',
            ];
        }

        return $days <= 7
            ? ['level' => 'warning', 'text' => "Your CloudPOS plan ends in $left (" . $date($this->accessEndsAt) . ').']
            : null;
    }

    /**
     * Notes a refused new user (the user limit was reached) for the CloudPOS admin console.
     */
    public static function recordSeatRefusal(): void
    {
        if (!defined('CLOUDPOS_TENANT_DIR')) {
            return;
        }

        $file = constant('CLOUDPOS_TENANT_DIR') . '/' . self::SEAT_REFUSALS_FILE;
        if (@file_put_contents($file, gmdate(DATE_ATOM) . "\n", FILE_APPEND | LOCK_EX) === false) {
            log_message('warning', 'Could not record a CloudPOS user limit refusal.');
        }
    }

    /**
     * Shown when a new employee is refused. Plain text: the register's notifications strip links.
     */
    public function seatLimitMessage(): string
    {
        $advice = $this->seatLimit === 1 ? '' : ' Delete an employee you no longer need to free a place.';

        return 'Your CloudPOS plan allows ' . $this->userLimit() . ", including the owner.$advice"
            . " To add more users, see the plans in your account at {$this->accountUrl} or write to {$this->supportEmail}.";
    }
}
