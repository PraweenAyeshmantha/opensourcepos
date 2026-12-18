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
 */
final class CloudposPlan
{
    public const FILE = 'subscription.json';

    private static ?self $current = null;
    private static bool $loaded = false;

    private function __construct(
        private readonly string $kind,
        private readonly int $seatLimit,
        private readonly int $accessEndsAt,
        private readonly int $graceEndsAt,
        private readonly int $deleteAt,
        private readonly string $supportEmail,
        private readonly string $accountUrl,
        private readonly int $now,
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
        $access = strtotime((string) ($data['access_ends_at'] ?? ''));
        $grace  = strtotime((string) ($data['grace_ends_at'] ?? ''));
        $delete = strtotime((string) ($data['delete_at'] ?? ''));
        $seats  = filter_var($data['seat_limit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($access === false || $grace === false || $delete === false || $seats === false || $grace < $access) {
            log_message('error', 'CloudPOS plan file is invalid; the shop is not restricted.');
            return null;
        }

        return new self(
            ($data['kind'] ?? 'trial') === 'paid' ? 'paid' : 'trial',
            $seats,
            $access,
            $grace,
            $delete,
            (string) ($data['support_email'] ?? 'support@cloudpos.web.lk'),
            (string) ($data['account_url'] ?? 'https://cloudpos.web.lk/signin'),
            $now ?? time(),
        );
    }

    public function stage(): string
    {
        if ($this->now < $this->accessEndsAt) {
            return 'active';
        }

        return $this->now < $this->graceEndsAt ? 'grace' : 'locked';
    }

    public function isLocked(): bool
    {
        return $this->stage() === 'locked';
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
     * Whole days (rounded up) until access ends; 0 once it has ended.
     */
    public function daysLeft(): int
    {
        return max(0, (int) ceil(($this->accessEndsAt - $this->now) / 86400));
    }

    public function accessEndsAt(): int
    {
        return $this->accessEndsAt;
    }

    public function graceEndsAt(): int
    {
        return $this->graceEndsAt;
    }

    public function deleteAt(): int
    {
        return $this->deleteAt;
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
                'text'  => "CloudPOS free trial: $left left (until " . $date($this->accessEndsAt) . "), up to {$this->seatLimit} users.",
            ];
        }

        return $days <= 7
            ? ['level' => 'warning', 'text' => "Your CloudPOS plan ends in $left (" . $date($this->accessEndsAt) . ').']
            : null;
    }

    public function seatLimitMessage(): string
    {
        return "Your CloudPOS plan allows up to {$this->seatLimit} users. Delete an employee you no longer need, or contact "
            . $this->supportEmail . ' for more users.';
    }
}
