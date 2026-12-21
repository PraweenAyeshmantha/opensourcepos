<?php

namespace App\Libraries;

use Closure;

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
        // Not the controller or language file: they name every report, while the access notes list only those the employee can open.
        'reports' => [
            'permission' => 'reports',
            'pattern'    => '/\b(reports?|analytics|summaries|summary|graphs?|charts?)\b/i',
            'files'      => ['app/Views/reports/listing.php', 'app/Views/reports/date_input.php'],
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
            'files'      => ['app/Views/configs/manage.php', 'app/Views/configs/system_config.php', 'app/Views/configs/general_config.php', 'app/Views/configs/receipt_config.php', 'app/Views/configs/tax_config.php', 'app/Views/configs/stock_config.php', 'app/Language/en/Config.php'],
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
        'item_kits' => [
            'permission' => 'item_kits',
            'pattern'    => '/\b(item\s*kits?|kits?|bundles?)\b/i',
            'files'      => [],
        ],
        'attributes' => [
            'permission' => 'attributes',
            'pattern'    => '/\b(attributes?|custom\s+fields?)\b/i',
            'files'      => [],
        ],
        'messages' => [
            'permission' => 'messages',
            'pattern'    => '/\b(sms|text\s+messages?|send\s+(?:an?\s+)?messages?)\b/i',
            'files'      => [],
        ],
        'expenses_categories' => [
            'permission' => 'expenses_categories',
            'pattern'    => '/\bexpenses?\s+categor(?:y|ies)\b/i',
            'files'      => [],
        ],
    ];

    // Ordered so that compound names ("sales tax", "item sales") are claimed before their single words.
    private const REPORT_SUBJECTS = [
        '/\bsales?\s+tax(?:es)?\b/i'               => 'reports_sales_taxes',
        '/\b(?:detailed\s+)?items?\s+sales?\b/i'   => 'reports_sales',
        '/\bexpenses?(?:\s+categor(?:y|ies))?\b/i' => 'reports_expenses_categories',
        '/\b(?:low\s+)?(?:inventory|stock)\b/i'    => 'reports_inventory',
        '/\bcategor(?:y|ies)\b/i'                  => 'reports_categories',
        '/\b(?:customers?|clients?)\b/i'           => 'reports_customers',
        '/\bdiscounts?\b/i'                        => 'reports_discounts',
        '/\b(?:employees?|staff|cashiers?)\b/i'    => 'reports_employees',
        '/\b(?:items?|products?)\b/i'              => 'reports_items',
        '/\b(?:payments?|tenders?)\b/i'            => 'reports_payments',
        '/\b(?:receivings?|purchases?)\b/i'        => 'reports_receivings',
        '/\b(?:sales?|transactions?|revenue)\b/i'  => 'reports_sales',
        '/\b(?:suppliers?|vendors?)\b/i'           => 'reports_suppliers',
        '/\b(?:tax(?:es)?|vat|gst)\b/i'            => 'reports_taxes',
    ];
    private const CREATIVE_WRITING = '/\b(?:write|compose|tell|generate)\s+(?:me\s+)?(?:a\s+)?(?:poem|joke|story|song|essay)\b/i';
    private const HOW_TO           = '/\b(?:how\s+(?:do|to|can|should)|where)\b/i';

    // Words that ask for a figure rather than for help with a screen.
    private const BUSINESS_FIGURES = [
        '/\b(?:revenue|turnover|takings|income|profits?|profitable|margins?|earn(?:ed|ings?)?|sold|sell(?:s|ing|ers?)?|bought|buy(?:s|ing|ers?)?|spen[dt]|spenders?|purchased)\b/i',
        '/\b(?:best|top|worst|highest|lowest|biggest|busiest|slowest|most|least|how\s+(?:much|many)|totals?|averages?|compared?|comparison|trends?|performance|perform(?:ed|ing)?|figures?|breakdown)\b/i',
        '/\b(?:low\s+(?:on\s+)?stock|out\s+of\s+stock|low\s+inventory|restock|reorder|running\s+(?:low|out))\b/i',
        '/\b(?:today|yesterday|tonight|(?:this|last|past|previous)\s+(?:\d+\s+)?(?:days?|weeks?|weekend|months?|quarters?|years?))\b/i',
        '/\b(?:january|february|march|april|june|july|august|september|october|november|december|in\s+may|20\d{2})\b/i',
        '/\b(?:sales|payments?|items?|products?|categories)\s+(?:by|per|between|since)\b/i',
    ];
    private const MENU_MODULES = ['home', 'office'];
    private const STOP_WORDS   = ['the', 'and', 'for', 'how', 'what', 'where', 'can', 'you', 'does', 'this', 'that', 'with', 'from', 'into', 'use', 'using', 'please', 'tell', 'help', 'function', 'works', 'work', 'ospos'];

    private Closure $translate;

    public function __construct(private string $rootPath = ROOTPATH, ?Closure $translate = null)
    {
        $this->translate = $translate ?? static fn (string $key): string => lang($key);
    }

    public function isInScope(string $question): bool
    {
        if (preg_match(self::CREATIVE_WRITING, $question)) {
            return false;
        }

        if (preg_match('/\b(ospos|point of sale|pos system|this (?:application|app|system|software))\b/i', $question)) {
            return true;
        }

        foreach (self::GROUPS as $group) {
            if (preg_match($group['pattern'], $question)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the question asks for store figures. Whether the employee may see them is decided per lookup, by BusinessInsights.
     */
    public function asksForFigures(string $question): bool
    {
        if (preg_match(self::CREATIVE_WRITING, $question) || preg_match(self::HOW_TO, $question)) {
            return false;
        }

        foreach (self::BUSINESS_FIGURES as $pattern) {
            if (preg_match($pattern, $question)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $modules Menu group ('home', 'office' or 'both') keyed by each module the employee can open
     *
     * @return list<string>
     */
    public function relevantModules(string $question, array $modules): array
    {
        return array_values(array_unique(array_column($this->matchGroups($question, $modules), 'permission')));
    }

    public function navigation(string $question, array $modules): array
    {
        $hints = [];

        foreach ($this->matchGroups($question, $modules) as $group) {
            $module = $group['permission'];
            if (isset($hints[$module])) {
                continue;
            }
            $label          = ($this->translate)("Module.{$module}");
            $hints[$module] = $modules[$module] === 'office'
                ? sprintf('"%s" is in the Office menu: click the "%s" icon on the Home page or in the top menu bar, then click "%s".', $label, ($this->translate)('Module.office'), $label)
                : sprintf('"%s" is opened by clicking its icon on the Home page or in the menu bar at the top of the screen.', $label);
        }

        return array_values($hints);
    }

    /**
     * @param array<string, string> $modules Menu group keyed by each module the employee can open
     */
    public function search(string $question, array $modules): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, static fn (string $word): bool => mb_strlen($word) >= 3 && ! in_array($word, self::STOP_WORDS, true));
        $words = array_map(static fn (string $word): string => mb_strlen($word) > 4 && str_ends_with($word, 's') ? mb_substr($word, 0, -1) : $word, $words);
        $words = array_slice(array_values(array_unique($words)), 0, 20);
        if (preg_match('/\bproducts?\b/i', $question)) {
            $words[] = 'item';
        }
        if (preg_match('/\b(create|add|new)\b/i', $question)) {
            $words[] = 'new';
        }
        $navigation = preg_match('/\b(where|navigate|find|open|locate|menu)\b/i', $question) === 1;
        if ($words === []) {
            return [];
        }

        $groups = $this->matchGroups($question, $modules);
        if ($groups === []) {
            return [];
        }
        $files = [];

        foreach ($groups as $group) {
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
                $excerpt    = $this->resolveLabels(implode("\n", array_slice($lines, $start, 16)));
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
                    // Screens and their labels describe what users see; controllers mostly add implementation detail.
                    $score += str_contains($file, '/Views/') ? 2 : (str_contains($file, '/Language/') ? 1 : 0);
                    $chunks[] = ['score' => $score, 'file' => $file, 'line' => $start + 1, 'text' => mb_substr($excerpt, 0, 1800)];
                }
            }
        }
        usort($chunks, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $result  = [];
        $perFile = [];

        foreach ($chunks as $chunk) {
            if (($perFile[$chunk['file']] ?? 0) >= (str_contains($chunk['file'], '/Views/') ? 3 : 2)) {
                continue;
            }
            $perFile[$chunk['file']] = ($perFile[$chunk['file']] ?? 0) + 1;
            unset($chunk['score']);
            $result[] = $chunk;
            if (count($result) === 6) {
                break;
            }
        }

        return $result;
    }

    /**
     * True when the question is only about screens or reports the employee cannot open, so it is refused without asking the model.
     * A question that also concerns a module the employee can open is left to the model, which receives the access notes.
     *
     * @param array<string, string> $modules           Menu group keyed by each module the employee can open
     * @param list<string>          $reportPermissions Report grants (such as reports_sales) of the employee
     */
    public function isRestricted(string $question, array $modules, array $reportPermissions): bool
    {
        if ($this->deniedReports($question, $reportPermissions) !== []) {
            return true;
        }

        return $this->deniedModules($question, $modules) !== [] && $this->matchGroups($question, $modules) === [];
    }

    /**
     * Tells the model what the employee may open, so it never explains other screens or reports.
     *
     * @param array<string, string> $modules           Menu group keyed by each module the employee can open
     * @param list<string>          $reportPermissions Report grants (such as reports_sales) of the employee
     *
     * @return list<string>
     */
    public function access(string $question, array $modules, array $reportPermissions): array
    {
        $labels = array_values(array_map(fn (string $module): string => ($this->translate)("Module.{$module}"), array_diff(array_keys($modules), self::MENU_MODULES)));
        $notes  = [$labels === []
            ? 'This user cannot open any module.'
            : 'This user can open only these modules: "' . implode('", "', $labels) . '".'];

        if (isset($modules['reports']) && preg_match(self::GROUPS['reports']['pattern'], $question) === 1) {
            $reports = array_unique(array_map(fn (string $permission): string => $this->reportLabel($permission), $reportPermissions));
            $notes[] = $reports === []
                ? 'This user cannot open any report.'
                : 'In "' . ($this->translate)('Module.reports') . '", this user can open only these reports: "' . implode('", "', $reports) . '".';
        }

        $denied = array_unique(array_merge($this->deniedModules($question, $modules), $this->deniedReports($question, $reportPermissions)));
        if ($denied !== []) {
            $notes[] = 'This user cannot open "' . implode('", "', $denied) . '": do not explain or describe them.';
        }

        return $notes;
    }

    /**
     * @return list<string> On-screen names of the modules the question mentions that the employee cannot open
     */
    private function deniedModules(string $question, array $modules): array
    {
        $denied = [];

        foreach (self::GROUPS as $group) {
            if (! isset($modules[$group['permission']]) && preg_match($group['pattern'], $question) === 1) {
                $denied[] = ($this->translate)("Module.{$group['permission']}");
            }
        }

        return array_values(array_unique($denied));
    }

    /**
     * @return list<string> On-screen names of the reports the question mentions that the employee cannot open
     */
    private function deniedReports(string $question, array $reportPermissions): array
    {
        if (preg_match(self::GROUPS['reports']['pattern'], $question) !== 1) {
            return [];
        }
        if ($reportPermissions === []) {
            return [($this->translate)('Module.reports')];
        }
        $denied = [];

        foreach (self::REPORT_SUBJECTS as $pattern => $permission) {
            if (preg_match($pattern, $question) !== 1) {
                continue;
            }
            $question = (string) preg_replace($pattern, ' ', $question);
            if (! in_array($permission, $reportPermissions, true)) {
                $denied[] = $this->reportLabel($permission);
            }
        }

        return array_values(array_unique($denied));
    }

    private function reportLabel(string $permission): string
    {
        $name = substr($permission, strlen('reports_'));

        return ($this->translate)("Reports.{$name}") . ($name === 'sales' ? ' (sales)' : '');
    }

    private function matchGroups(string $question, array $modules): array
    {
        $groups = [];

        foreach (self::GROUPS as $group) {
            $count = preg_match_all($group['pattern'], $question);
            if ($count > 0 && isset($modules[$group['permission']])) {
                $groups[] = $group + ['count' => $count];
            }
        }
        usort($groups, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_slice($groups, 0, 2);
    }

    /**
     * Replaces literal language keys with their on-screen text so the model sees the labels users see.
     */
    private function resolveLabels(string $excerpt): string
    {
        return preg_replace_callback(
            '/\blang\(\s*([\'"])([A-Z][A-Za-z]*\.[A-Za-z0-9_]+)\1\s*\)/',
            function (array $match): string {
                $label = ($this->translate)($match[2]);

                return $label === $match[2] || $label === '' ? $match[0] : '"' . $label . '"';
            },
            $excerpt,
        ) ?? $excerpt;
    }
}
