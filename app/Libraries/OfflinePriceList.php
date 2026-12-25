<?php

namespace App\Libraries;

use App\Models\Enums\Rounding_mode;
use App\Models\Item_taxes;
use App\Models\Promotion;
use App\Models\Tokens\Token;
use Config\Database;
use NumberFormatter;

/**
 * What a computer keeps so that it can sell without a connection: the items with their signed prices, the settings
 * that decide the totals, the texts of the offline screen, and the pass of the employee who is signed in.
 */
class OfflinePriceList
{
    /**
     * Names the files in public/js/offline that the browser keeps. tests/JavaScript/offlineFiles.test.cjs fails when
     * a file changed and this did not; without a new value, computers would keep the old files.
     */
    public const FILES_VERSION = 'd37b051236e0';

    // More would make the list too large to download every few minutes.
    private const MAX_ITEMS = 20_000;

    // An unchanged list is still signed again after this time, so its prices never come near their 24 hours.
    private const SIGN_AGAIN_AFTER = 3600;

    public function __construct(private readonly array $config)
    {
    }

    public static function enabled(array $config): bool
    {
        return ! empty($config['offline_enabled']);
    }

    /**
     * Whether a computer may still hold sales. Stays true after the feature is turned off, so they can be sent.
     */
    public static function used(array $config): bool
    {
        return self::enabled($config) || ! empty($config['offline_used']);
    }

    /**
     * Why this shop cannot sell offline, or null when it can.
     */
    public function blockedReason(): ?string
    {
        if (! empty($this->config['use_destination_based_tax'])) {
            return 'tax';
        }

        return Database::connect()->table('items')->where('deleted', 0)->countAllResults() > self::MAX_ITEMS ? 'size' : null;
    }

    /**
     * @param string $version  of the list the computer already has, or ''
     * @param int    $listedAt when that list was signed
     *
     * @return array{version: string, listed_at: int, items: list<array>|null, settings: array|null} items and settings
     *                                                                                               are null when the computer's own are still good
     */
    public function build(OfflineSigner $signer, int $locationId, int $now, string $version = '', int $listedAt = 0): array
    {
        $items    = $this->items($locationId);
        $settings = $this->settings();
        $current  = hash('sha256', json_encode([$items, $settings, date('Y-m-d', $now)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        if ($version === $current && $listedAt <= $now && $now - $listedAt < self::SIGN_AGAIN_AFTER) {
            return ['version' => $current, 'listed_at' => $listedAt, 'items' => null, 'settings' => null];
        }

        foreach ($items as &$item) {
            if (! $item['blocked']) {
                $item['signature'] = $signer->signPrice(['item_id' => $item['id'], 'listed_at' => $now] + $item);
            }
        }
        unset($item);

        return ['version' => $current, 'listed_at' => $now, 'items' => $items, 'settings' => $settings];
    }

    /**
     * Items that need more than a quantity and a price are listed without one, so the cashier is told why they
     * cannot be sold instead of "not found".
     */
    private function items(int $locationId): array
    {
        $db       = Database::connect();
        $today    = date('Y-m-d');
        $discount = is_numeric($this->config['default_sales_discount'] ?? '') ? bcadd((string) $this->config['default_sales_discount'], '0', 4) : '0';
        $type     = (int) ($this->config['default_sales_discount_type'] ?? PERCENT) === FIXED ? FIXED : PERCENT;

        $rows = $db->table('items i')
            ->select('i.item_id, i.name, i.pack_name, i.item_number, i.unit_price, i.stock_type, i.item_type, i.is_serialized, i.allow_separate_sale_lines, i.category, q.quantity')
            ->join('item_quantities q', 'q.item_id = i.item_id AND q.location_id = ' . $locationId, 'left')
            ->where('i.deleted', 0)
            ->orderBy('i.name')->orderBy('i.item_id')
            ->get()->getResult();

        $taxes      = [];
        $promotions = $this->promotions($rows, $today);

        foreach (array_chunk(array_map(static fn (object $row): int => (int) $row->item_id, $rows), 1000) as $ids) {
            $taxes += model(Item_taxes::class)->getInfoMultiple($ids);
        }

        return array_map(function (object $row) use ($discount, $type, $taxes, $promotions): array {
            $price   = (string) $row->unit_price;
            $chosen  = ['value' => $discount, 'type' => $type];
            $percent = $promotions[(int) $row->item_id] ?? null;

            if ($percent !== null && bccomp($price, '0', 4) >= 0) {
                $chosen = PromotionDiscount::choose($price, $discount, $type, $percent);
            }

            return [
                'id'            => (int) $row->item_id,
                'name'          => $row->name . (empty($this->config['multi_pack_enabled']) ? '' : NAME_SEPARATOR . $row->pack_name),
                'number'        => (string) $row->item_number,
                'price'         => $price,
                'discount'      => self::cappedDiscount($chosen['value'], $chosen['type'], $price),
                'discount_type' => $chosen['type'],
                'taxes'         => array_map(static fn (array $tax): array => ['name' => (string) $tax['name'], 'percent' => (string) $tax['percent']], array_values($taxes[(int) $row->item_id] ?? [])),
                'stock'         => (int) $row->stock_type === HAS_STOCK ? (string) ($row->quantity ?? '0') : null,
                'separate'      => (bool) $row->allow_separate_sale_lines,
                'blocked'       => (int) $row->item_type !== ITEM || (bool) $row->is_serialized || bccomp($price, '0', 4) < 0,
            ];
        }, $rows);
    }

    /**
     * The promotion of every item that has one, asked the way the register asks. Only items with their own promotion
     * and one item of each category are looked up, so a large shop does not need a query for every item.
     *
     * @return array<int, string>
     */
    private function promotions(array $rows, string $today): array
    {
        $db         = Database::connect();
        $promotion  = model(Promotion::class);
        $own        = array_flip(array_column($db->table('promotion_items')->select('item_id')->distinct()->get()->getResultArray(), 'item_id'));
        $categories = $db->table('promotion_categories')->countAllResults() > 0;
        $found      = [];
        $byCategory = [];

        foreach ($rows as $row) {
            $category = (string) $row->category;

            if (isset($own[$row->item_id])) {
                $percent = $promotion->findPercent((int) $row->item_id, $category, $today);
            } elseif ($categories) {
                $byCategory[$category] ??= $promotion->findPercent((int) $row->item_id, $category, $today) ?? '';
                $percent = $byCategory[$category] === '' ? null : $byCategory[$category];
            } else {
                $percent = null;
            }

            if ($percent !== null) {
                $found[(int) $row->item_id] = $percent;
            }
        }

        return $found;
    }

    /**
     * An amount taken off each piece can be no more than its price; the customer is never paid to take an item.
     */
    public static function cappedDiscount(string $discount, int $type, string $price): string
    {
        return $type === FIXED && bccomp($discount, $price, 6) > 0 ? $price : $discount;
    }

    private function settings(): array
    {
        $tokenLib = new Token_lib();
        $formats  = json_decode((string) ($this->config['barcode_formats'] ?? ''), true);
        $texts    = [];

        // The English file is always complete, so it names the texts whatever the shop's language is.
        foreach (array_keys(require APPPATH . 'Language/en/Offline.php') as $key) {
            if (str_starts_with($key, 'screen_')) {
                $texts[substr($key, 7)] = lang('Offline.' . $key);
            }
        }

        return [
            'scale'             => max(2, totals_decimals() + tax_decimals()),
            'currency_decimals' => totals_decimals(),
            'cash_decimals'     => cash_decimals(),
            'tax_decimals'      => tax_decimals(),
            'quantity_decimals' => quantity_decimals(),
            'tax_included'      => ! empty($this->config['tax_included']),
            'cash_rounding'     => (int) $this->config['cash_rounding_code'],
            // The same condition as Sale_lib::reset_cash_rounding().
            'cash_rounded' => cash_decimals() < totals_decimals() || (int) $this->config['cash_rounding_code'] === Rounding_mode::HALF_FIVE,
            'number'       => $this->numberFormat(),
            'barcodes'     => array_map(static fn (string $format): array => $tokenLib->compile($format, Token::get_barcode_tokens()), array_values(array_filter(is_array($formats) ? $formats : [], is_string(...)))),
            'timezone'     => date_default_timezone_get(),
            'date_format'  => $this->config['dateformat'] . ' ' . $this->config['timeformat'],
            'language'     => current_language_code(),
            'print'        => ! empty($this->config['print_after_sale']),
            'receipt'      => [
                'company'       => empty($this->config['receipt_show_company_name']) ? '' : (string) $this->config['company'],
                'address'       => (string) $this->config['address'],
                'phone'         => (string) $this->config['phone'],
                'return_policy' => (string) $this->config['return_policy'],
                'font_size'     => (int) ($this->config['receipt_font_size'] ?? 12),
                'show_taxes'    => ! empty($this->config['receipt_show_taxes']),
            ],
            'texts' => $texts,
        ];
    }

    /**
     * How the shop writes amounts, taken from a formatted zero because PHP and the browser may disagree.
     */
    private function numberFormat(): array
    {
        $formatter = new NumberFormatter($this->config['number_locale'], NumberFormatter::DECIMAL);
        $zero      = to_currency_no_money('0');
        $currency  = to_currency('0');
        $start     = strpos($currency, $zero);

        return [
            'decimal' => $formatter->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL),
            'group'   => empty($this->config['thousands_separator']) ? '' : $formatter->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL),
            'prefix'  => $start === false ? '' : substr($currency, 0, $start),
            'suffix'  => $start === false ? '' : substr($currency, $start + strlen($zero)),
        ];
    }
}
