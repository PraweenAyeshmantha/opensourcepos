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
    public const FILES_VERSION = '661d9d6b2ca9';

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

        $sign = static fn (array $line): array => $line + ['signature' => $signer->signPrice(['item_id' => $line['id'], 'listed_at' => $now] + $line)];

        foreach ($items as &$item) {
            if (isset($item['parts'])) {
                $item['parts'] = array_map($sign, $item['parts']);
            } else {
                $item = $sign($item);
            }
        }
        unset($item);

        return ['version' => $current, 'listed_at' => $now, 'items' => $items, 'settings' => $settings];
    }

    /**
     * The taxes of an item that is not in the shop's list: those a new item starts with.
     *
     * @return list<array{name: string, percent: string}>
     */
    public function oneOffTaxes(): array
    {
        $taxes = [];

        foreach ([1, 2] as $number) {
            $rate = $this->config["default_tax_{$number}_rate"] ?? '';

            if (is_numeric($rate) && $rate > 0) {
                $taxes[] = ['name' => (string) $this->config["default_tax_{$number}_name"], 'percent' => bcadd((string) $rate, '0', 3)];
            }
        }

        return $taxes;
    }

    /**
     * Everything the register can sell, kits last. "ask" is what the cashier has to type: the serial number, or the
     * amount. An item that only stands for a kit is not listed, but its own barcode still finds it. One-off items of
     * earlier sales are left out.
     */
    private function items(int $locationId): array
    {
        $db       = Database::connect();
        $today    = date('Y-m-d');
        $discount = is_numeric($this->config['default_sales_discount'] ?? '') ? bcadd((string) $this->config['default_sales_discount'], '0', 4) : '0';
        $type     = (int) ($this->config['default_sales_discount_type'] ?? PERCENT) === FIXED ? FIXED : PERCENT;

        $rows = $db->table('items i')
            ->select('i.item_id, i.name, i.pack_name, i.item_number, i.unit_price, i.stock_type, i.item_type, i.is_serialized, i.allow_separate_sale_lines, i.category, i.reorder_level, q.quantity')
            ->join('item_quantities q', 'q.item_id = i.item_id AND q.location_id = ' . $locationId, 'left')
            ->where('i.deleted', 0)
            ->where('i.item_type <>', ITEM_TEMP)
            ->orderBy('i.name')->orderBy('i.item_id')
            ->get()->getResult();

        $taxes      = [];
        $promotions = $this->promotions($rows, $today);

        foreach (array_chunk(array_map(static fn (object $row): int => (int) $row->item_id, $rows), 1000) as $ids) {
            $taxes += model(Item_taxes::class)->getInfoMultiple($ids);
        }

        $items = array_map(function (object $row) use ($discount, $type, $taxes, $promotions): array {
            $price   = (string) $row->unit_price;
            $chosen  = ['value' => $discount, 'type' => $type];
            $percent = $promotions[(int) $row->item_id] ?? null;

            if ($percent !== null && bccomp($price, '0', 4) >= 0) {
                $chosen = PromotionDiscount::choose($price, $discount, $type, $percent);
            }

            // Money that is given back, such as a bottle deposit, is never made less by a discount.
            if (bccomp($price, '0', 4) < 0) {
                $chosen = ['value' => '0', 'type' => PERCENT];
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
                'category'      => (string) $row->category,
                'reorder'       => (string) $row->reorder_level,
                'ask'           => match (true) {
                    (int) $row->item_type === ITEM_AMOUNT_ENTRY => 'amount',
                    (bool) $row->is_serialized                  => 'serial',
                    default                                     => null,
                },
                'listed' => (int) $row->item_type !== ITEM_KIT,
            ];
        }, $rows);

        return [...$items, ...$this->kits($rows, $items, $discount, $type)];
    }

    /**
     * Kits with the price and discount of each part, worked out like Sales::postAdd() and Sale_lib::add_item() do.
     * OfflinePriceListTest compares the two. A kit with a part that no longer exists is blocked: the register would
     * sell it without that part, which nobody notices offline.
     */
    private function kits(array $rows, array $items, string $defaultDiscount, int $defaultType): array
    {
        $db        = Database::connect();
        $rows      = array_column($rows, null, 'item_id');
        $items     = array_column($items, null, 'id');
        $contents  = [];
        $itemsRows = $db->table('item_kit_items')->select('item_kit_id, item_id, quantity')->orderBy('kit_sequence')->orderBy('item_id')->get()->getResult();

        foreach ($itemsRows as $row) {
            $contents[(int) $row->item_kit_id][] = $row;
        }

        return array_map(function (object $kit) use ($rows, $items, $contents, $defaultDiscount, $defaultType): array {
            $discount = $defaultDiscount;
            $type     = (int) $kit->kit_discount_type;

            if ($type !== $defaultType || $kit->kit_discount > $discount) {
                $discount = bcadd((string) $kit->kit_discount, '0', 4);
            }

            // Sale_lib::add_item_kit() takes both options as yes or no, so 2 becomes 1 for everything but the kit itself.
            $sold = array_map(static fn (object $row): array => [(int) $row->item_id, (string) $row->quantity, (int) (bool) $kit->price_option, (int) (bool) $kit->print_option], $contents[(int) $kit->item_kit_id] ?? []);

            if (! empty($kit->item_id)) {
                array_unshift($sold, [(int) $kit->item_id, '1', (int) $kit->price_option, (int) $kit->print_option]);
            }

            $parts = [];

            foreach ($sold as [$itemId, $quantity, $priceOption, $printOption]) {
                if (isset($rows[$itemId])) {
                    $parts[] = $this->kitPart($rows[$itemId], $items[$itemId], $quantity, $priceOption, $printOption, $discount, $type);
                }
            }

            return [
                'id'      => 'KIT ' . $kit->item_kit_id,
                'name'    => (string) $kit->name,
                'number'  => empty($this->config['allow_duplicate_barcodes']) ? (string) $kit->item_kit_number : '',
                'stock'   => null,
                'ask'     => null,
                'listed'  => true,
                'blocked' => $parts === [] || count($parts) !== count($sold),
                'parts'   => $parts,
            ];
        }, $db->table('item_kits')->orderBy('name')->orderBy('item_kit_id')->get()->getResult());
    }

    /**
     * @param string $discount what is left of a fixed discount; each part takes its share
     */
    private function kitPart(object $row, array $item, string $quantity, int $priceOption, int $printOption, string &$discount, int $type): array
    {
        $isKit  = (int) $row->item_type === ITEM_KIT;
        $priced = $priceOption === PRICE_OPTION_ALL
            || ($priceOption === PRICE_OPTION_KIT && $isKit)
            || ($priceOption === PRICE_OPTION_KIT_STOCK && (int) $row->stock_type === HAS_STOCK);
        $price = $priced ? $item['price'] : '0.00';
        $taken = bccomp($price, '0', 4) === 0 ? '0' : $discount;

        if ($type === FIXED) {
            $taken    = self::cappedDiscount($taken, FIXED, $price);
            $discount = bccomp($taken, $price, 4) === 0 && bccomp($price, '0', 4) !== 0 ? bcsub($discount, $taken, 4) : '0';
        }

        $negative = bccomp($price, '0', 4) < 0;

        return [
            'id'            => $item['id'],
            'name'          => $item['name'],
            'quantity'      => $quantity,
            'price'         => $price,
            'discount'      => $negative ? '0' : $taken,
            'discount_type' => $negative ? PERCENT : $type,
            'taxes'         => $item['taxes'],
            'own'           => $isKit,
            'hidden'        => ! ($printOption === PRINT_ALL
                || ($printOption === PRINT_KIT && $isKit)
                || ($printOption === PRINT_PRICED && bccomp($price, '0', 4) > 0)),
        ];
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
            'one_off_taxes' => $this->oneOffTaxes(),
            'pinned'        => array_values(array_filter((array) json_decode((string) ($this->config['pos_pinned_items'] ?? ''), true), is_string(...))),
            'texts'         => $texts,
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
