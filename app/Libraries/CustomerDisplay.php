<?php

namespace App\Libraries;

use App\Models\Customer;
use CodeIgniter\Session\Session;

/**
 * What the customer-facing screen shows: the welcome screen between sales, the cart while the cashier rings it up
 * and a thank-you screen after the sale. It reads the register's session only and never shows costs, approvals or
 * account balances.
 */
class CustomerDisplay
{
    public const MAX_IMAGES     = 5;
    public const IMAGE_DIR      = 'customer_display';
    public const IMAGE_TYPES    = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
    public const MESSAGE_LENGTH = 120;
    public const THANKS_SECONDS = 10;
    private const DONE_KEY      = 'customer_display_done';

    // The thank-you screen is only offered this long after the sale, so an old one never comes back.
    private const DONE_SECONDS = 60;

    public function __construct(
        private readonly array $config,
        private readonly Session $session,
        private readonly ?Sale_lib $saleLib = null,
        private readonly ?Tax_lib $taxLib = null,
    ) {
    }

    public static function enabled(array $config): bool
    {
        return ! empty($config['customer_display_enabled']);
    }

    /**
     * Whether the display should fill the whole screen; otherwise it opens maximized.
     */
    public static function fullscreen(array $config): bool
    {
        return ! empty($config['customer_display_fullscreen']);
    }

    /**
     * Whether the register opens the display window by itself when it is not open yet.
     */
    public static function autoOpen(array $config): bool
    {
        return ! empty($config['customer_display_auto_open']);
    }

    /**
     * Whether customers may type their mobile number on the display to collect points.
     */
    public static function memberEntry(array $config): bool
    {
        return self::enabled($config) && ! empty($config['customer_display_member']) && ! empty($config['customer_reward_enable']);
    }

    /**
     * Saved picture file names, oldest first; names that do not look like ours or whose file is gone are skipped.
     */
    public static function images(array $config): array
    {
        $names = array_filter(explode(',', (string) ($config['customer_display_images'] ?? '')), static fn (string $name): bool => self::isImageName($name));

        return array_values(array_slice(array_filter($names, static fn (string $name): bool => is_file(self::imagePath($name))), 0, self::MAX_IMAGES));
    }

    public static function isImageName(string $name): bool
    {
        return preg_match('/^[a-f0-9]{16}\.(' . implode('|', self::IMAGE_TYPES) . ')$/', $name) === 1;
    }

    public static function imagePath(string $name): string
    {
        return FCPATH . 'uploads/' . self::IMAGE_DIR . '/' . $name;
    }

    public static function message(array $config): string
    {
        $message = trim((string) ($config['customer_display_message'] ?? ''));

        return $message !== '' ? $message : lang('Sales.pos_display_welcome', [(string) ($config['company'] ?? '')]);
    }

    /**
     * Remembers the totals of a completed sale for the thank-you screen. Called before the cart is cleared.
     */
    public function rememberCompleted(int $saleId, string $total, string $paid, string $change): void
    {
        $this->session->set(self::DONE_KEY, [
            'sale_id' => $saleId,
            'total'   => $total,
            'paid'    => $paid,
            'change'  => $change,
            'time'    => time(),
        ]);
    }

    public function state(): array
    {
        $cart  = $this->saleLib->get_cart();
        $state = ['phase' => 'idle', 'thanks_seconds' => self::THANKS_SECONDS];

        if ($cart !== []) {
            return $this->sale($cart) + $state;
        }

        $done = $this->session->get(self::DONE_KEY);
        if (is_array($done) && time() - (int) ($done['time'] ?? 0) <= self::DONE_SECONDS) {
            $state['phase'] = 'done';
            $state['done']  = [
                'sale'   => (int) $done['sale_id'],
                'total'  => to_currency((string) $done['total']),
                'paid'   => to_currency((string) $done['paid']),
                'change' => bccomp((string) $done['change'], '0', 2) > 0 ? to_currency((string) $done['change']) : null,
            ];
        }

        return $state;
    }

    private function sale(array $cart): array
    {
        ksort($cart);
        $taxes  = $this->taxLib->get_taxes($cart)[0];
        $totals = $this->saleLib->get_totals($taxes);
        $cash   = $this->session->get('cash_mode')
            && ($this->saleLib->get_payment_type() === lang('Sales.cash') || bccomp((string) $totals['payment_total'], '0', 2) > 0);
        $total = (string) ($cash ? $totals['cash_total'] : $totals['total']);
        $due   = (string) ($cash ? $totals['cash_amount_due'] : $totals['amount_due']);

        $items = [];

        foreach ($cart as $line) {
            $discount = (string) ($line['discount'] ?? '0');
            $items[]  = [
                'line'     => (int) $line['line'],
                'name'     => (string) $line['name'],
                'quantity' => to_quantity_decimals((string) $line['quantity']),
                'price'    => to_currency((string) $line['price']),
                'discount' => bccomp($discount, '0', 2) === 0 ? null : ((int) ($line['discount_type'] ?? PERCENT) === FIXED
                    ? to_currency($discount)
                    : rtrim(rtrim(number_format((float) $discount, 2, '.', ''), '0'), '.') . '%'),
                'total' => to_currency((string) $line['discounted_total']),
            ];
        }

        $isReturn = $this->saleLib->get_mode() === 'return';
        $customer = $this->customer();

        return [
            'phase'     => 'sale',
            'is_return' => $isReturn,
            'items'     => $items,
            'latest'    => max(array_column($items, 'line')),
            'subtotal'  => to_currency((string) $totals['prediscount_subtotal']),
            'discount'  => bccomp((string) $totals['total_discount'], '0', 2) === 0 ? null : to_currency((string) $totals['total_discount']),
            'tax'       => bccomp((string) $totals['tax_total'], '0', 2) === 0 ? null : to_currency((string) $totals['tax_total']),
            'total'     => to_currency($total),
            'paid'      => bccomp((string) $totals['payment_total'], '0', 2) === 0 ? null : to_currency((string) $totals['payment_total']),
            'due'       => to_currency($due),
            'customer'  => $customer,
            // Offered only during a sale: a number typed after paying would end up on the next customer's bill.
            'member_entry' => $customer === null && ! $isReturn && self::memberEntry($this->config),
        ];
    }

    private function customer(): ?array
    {
        $customerId = $this->saleLib->get_customer();
        if ($customerId === NEW_ENTRY) {
            return null;
        }

        $info = model(Customer::class)->get_info($customerId);
        $name = trim((string) ($info->company_name ?? '')) !== ''
            ? (string) $info->company_name
            : trim($info->first_name . ' ' . $info->last_name);
        if (self::memberEntry($this->config)) {
            $name = self::shortName($name);
        }
        $points = null;
        if (! empty($this->config['customer_reward_enable']) && ! empty($info->package_id)) {
            $points = (string) (float) $info->points;
        }

        return ['name' => $name, 'points' => $points];
    }

    /**
     * "Nimal P." for Nimal Perera: anyone can type somebody else's number, so the full name stays off the screen.
     */
    private static function shortName(string $name): string
    {
        $words = preg_split('/\s+/u', $name) ?: [$name];
        $last  = end($words);

        if (count($words) < 2) {
            return $name;
        }

        return $words[0] . ' ' . (ctype_digit($last) ? $last : mb_strtoupper(mb_substr($last, 0, 1)) . '.');
    }
}
