<?php

namespace App\Libraries;

class ApplicationHelp
{
    private const GROUPS = [
        'sales' => [
            'permission' => 'sales',
            'pattern'    => '/\b(sales?|sell|checkout|register|returns?|refunds?|receipts?|invoices?|quotations?|quotes?|discounts?|payments?|tenders?|cash|change)\b/i',
            'files'      => ['app/Views/sales/help.php', 'app/Views/sales/register.php', 'app/Views/sales/suspended.php', 'app/Controllers/Sales.php', 'app/Libraries/Sale_lib.php', 'app/Language/en/Sales.php', 'app/Views/configs/receipt_config.php'],
        ],
        'items' => [
            'permission' => 'items',
            'pattern'    => '/\b(items?|products?|inventory|stock|barcodes?|skus?|catalog(?:ue)?|categories|category)\b/i',
            'files'      => ['app/Views/items/manage.php', 'app/Views/items/form.php', 'app/Views/items/form_inventory.php', 'app/Views/items/form_csv_import.php', 'app/Controllers/Items.php', 'app/Language/en/Items.php'],
        ],
        'promotions' => [
            'permission' => 'items',
            'pattern'    => '/\b(promotions?|offers?|campaigns?|discounts?)\b/i',
            'files'      => ['app/Views/items/manage.php', 'app/Views/promotions/manage.php', 'app/Views/promotions/details.php', 'app/Views/promotions/preview.php', 'app/Controllers/Promotions.php', 'app/Language/en/Promotions.php'],
        ],
        'reports' => [
            'permission' => 'reports',
            'pattern'    => '/\b(reports?|analytics|summaries|summary|graphs?|charts?)\b/i',
            'files'      => ['app/Views/reports/listing.php', 'app/Views/reports/date_input.php', 'app/Controllers/Reports.php', 'app/Language/en/Reports.php'],
        ],
        'customers' => [
            'permission' => 'customers',
            'pattern'    => '/\b(customers?|clients?)\b/i',
            'files'      => ['app/Views/customers/form.php', 'app/Views/customers/form_csv_import.php', 'app/Controllers/Customers.php', 'app/Language/en/Customers.php'],
        ],
        'suppliers' => [
            'permission' => 'suppliers',
            'pattern'    => '/\b(suppliers?|vendors?)\b/i',
            'files'      => ['app/Views/suppliers/form.php', 'app/Controllers/Suppliers.php', 'app/Language/en/Suppliers.php'],
        ],
        'receivings' => [
            'permission' => 'receivings',
            'pattern'    => '/\b(receivings?|receiv(?:e|ed|ing)|purchases?|orders?)\b/i',
            'files'      => ['app/Views/receivings/receiving.php', 'app/Views/receivings/form.php', 'app/Controllers/Receivings.php', 'app/Language/en/Receivings.php'],
        ],
        'config' => [
            'permission' => 'config',
            'pattern'    => '/\b(settings?|configuration|configure|setup|preferences?|company|receipt|taxes|tax)\b/i',
            'files'      => ['app/Views/configs/manage.php', 'app/Views/configs/general_config.php', 'app/Views/configs/receipt_config.php', 'app/Views/configs/tax_config.php', 'app/Views/configs/stock_config.php', 'app/Language/en/Config.php'],
        ],
        'employees' => [
            'permission' => 'employees',
            'pattern'    => '/\b(employees?|staff|users?|permissions?|grants?|access)\b/i',
            'files'      => ['app/Views/employees/form.php', 'app/Controllers/Employees.php', 'app/Language/en/Employees.php'],
        ],
        'taxes' => [
            'permission' => 'taxes',
            'pattern'    => '/\b(tax(?:es)?|vat|gst)\b/i',
            'files'      => ['app/Views/taxes/manage.php', 'app/Views/taxes/tax_rates.php', 'app/Views/taxes/tax_rates_form.php', 'app/Controllers/Taxes.php', 'app/Language/en/Taxes.php'],
        ],
        'expenses' => [
            'permission' => 'expenses',
            'pattern'    => '/\b(expenses?|costs?)\b/i',
            'files'      => ['app/Views/expenses/manage.php', 'app/Views/expenses/form.php', 'app/Controllers/Expenses.php', 'app/Language/en/Expenses.php'],
        ],
        'cashups' => [
            'permission' => 'cashups',
            'pattern'    => '/\b(cashups?|cash\s*up|till|drawer)\b/i',
            'files'      => ['app/Views/cashups/manage.php', 'app/Views/cashups/form.php', 'app/Controllers/Cashups.php', 'app/Language/en/Cashups.php'],
        ],
        'giftcards' => [
            'permission' => 'giftcards',
            'pattern'    => '/\b(gift\s*cards?)\b/i',
            'files'      => ['app/Views/giftcards/manage.php', 'app/Views/giftcards/form.php', 'app/Controllers/Giftcards.php', 'app/Language/en/Giftcards.php'],
        ],
    ];
    private const STOP_WORDS = ['the', 'and', 'for', 'how', 'what', 'where', 'can', 'you', 'does', 'this', 'that', 'with', 'from', 'into', 'use', 'using', 'please', 'tell', 'help', 'function', 'works', 'work', 'ospos'];

    public function __construct(private string $rootPath = ROOTPATH)
    {
    }

    public function search(string $question, callable $canAccess): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_unique(array_filter($words, static fn (string $word): bool => mb_strlen($word) >= 3 && ! in_array($word, self::STOP_WORDS, true))));
        $words = array_slice($words, 0, 20);
        if (preg_match('/\bproducts?\b/i', $question)) {
            $words[] = 'item';
        }
        $navigation = preg_match('/\b(where|navigate|find|open|locate|menu)\b/i', $question) === 1;
        if ($words === []) {
            return [];
        }

        $groups = [];

        foreach (self::GROUPS as $group) {
            $count = preg_match_all($group['pattern'], $question);
            if ($count > 0 && $canAccess($group['permission'])) {
                $groups[] = ['count' => $count, 'files' => $group['files']];
            }
        }
        if ($groups === []) {
            return [];
        }
        usort($groups, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $files = [];

        foreach (array_slice($groups, 0, 2) as $group) {
            $files = array_merge($files, $group['files']);
        }

        $root = realpath($this->rootPath);
        if ($root === false) {
            return [];
        }
        $chunks = [];

        foreach (array_unique($files) as $file) {
            $allowedPath = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);
            $path        = realpath($allowedPath);
            if ($path === false || $path !== $allowedPath || ! is_file($path) || ! is_readable($path) || filesize($path) > 524288) {
                continue;
            }
            $lines = file($path, FILE_IGNORE_NEW_LINES);
            if (! is_array($lines)) {
                continue;
            }

            for ($start = 0; $start < count($lines); $start += 16) {
                $excerpt    = implode("\n", array_slice($lines, $start, 16));
                $searchable = mb_strtolower(str_replace(['_', '-'], ' ', $excerpt));
                $score      = 0;

                foreach ($words as $word) {
                    if (str_contains($searchable, $word)) {
                        $score++;
                    }
                }
                if ($file === 'app/Views/items/manage.php' && preg_match('/\b(promotions?|offers?|campaigns?)\b/i', $question) && str_contains($excerpt, "site_url('promotions')")) {
                    $score += 4;
                }
                if ($score > 0 && $navigation && str_contains($searchable, 'site url') && str_contains($file, '/Views/')) {
                    $score += 2;
                }
                if ($score > 0) {
                    $chunks[] = ['score' => $score, 'file' => $file, 'line' => $start + 1, 'text' => mb_substr($excerpt, 0, 1800)];
                }
            }
        }
        usort($chunks, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $result  = [];
        $perFile = [];

        foreach ($chunks as $chunk) {
            if (($perFile[$chunk['file']] ?? 0) >= 2) {
                continue;
            }
            $perFile[$chunk['file']] = ($perFile[$chunk['file']] ?? 0) + 1;
            unset($chunk['score']);
            $result[] = $chunk;
            if (count($result) === 4) {
                break;
            }
        }

        return $result;
    }
}
