<?php

namespace App\Controllers;

use App\Libraries\AiChatClient;
use App\Libraries\AiChatSettings;
use App\Libraries\AiChatUsage;
use App\Libraries\ApplicationHelp;
use App\Libraries\BusinessInsights;
use App\Models\Appconfig;
use App\Models\Stock_location;
use CodeIgniter\Encryption\EncrypterInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use RuntimeException;
use Throwable;

class Ai_chat extends Secure_Controller
{
    public function __construct()
    {
        // Every employee may chat; answers are limited to the modules and reports they can open.
        parent::__construct();
    }

    public function getIndex(): string
    {
        $personId = (int) $this->employee->get_logged_in_employee_info()->person_id;
        return view('ai_chat/index', ['isAiAdmin' => $this->employee->isAdmin($personId)]);
    }

    public function getUsage(): string|ResponseInterface
    {
        $personId = (int) $this->employee->get_logged_in_employee_info()->person_id;
        if (! $this->employee->isAdmin($personId)) {
            return $this->response->setStatusCode(403)->setBody(lang('Ai.no_access'));
        }
        $db = Database::connect();
        $rows = $db->table('ai_chat_requests')
            ->select('DATE(created_at) AS usage_date, COUNT(*) AS requests, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, COUNT(input_tokens) AS measured, SUM(CASE WHEN rating = 1 THEN 1 ELSE 0 END) AS helpful, SUM(CASE WHEN rating = -1 THEN 1 ELSE 0 END) AS unhelpful', false)
            ->groupBy('DATE(created_at)', false)->orderBy('usage_date', 'DESC')->limit(30)->get()->getResultArray();
        return view('ai_chat/usage', ['rows' => $rows]);
    }

    public function postFeedback(): ResponseInterface
    {
        $data = $this->request->getJSON(true);
        $requestId = $data['requestId'] ?? null;
        $rating = $data['rating'] ?? null;
        if (! is_int($requestId) || $requestId < 1 || ! in_array($rating, [-1, 1], true)) {
            return $this->response->setStatusCode(400)->setJSON(['message' => lang('Ai.invalid_message')]);
        }
        $personId = (int) $this->employee->get_logged_in_employee_info()->person_id;
        if (! Services::throttler()->check('ai-feedback-' . $personId, 30, 60)) {
            return $this->response->setStatusCode(429)->setJSON(['message' => lang('Ai.quota')]);
        }
        $usage = new AiChatUsage(Database::connect());
        if (! $usage->rate($requestId, $personId, $rating)) {
            return $this->response->setStatusCode(404)->setJSON(['message' => lang('Ai.unavailable')]);
        }
        return $this->response->setJSON(['ok' => true]);
    }

    public function postSend(): ResponseInterface
    {
        $messages = $this->request->getJSON(true)['messages'] ?? null;
        if (! is_array($messages) || count($messages) < 1 || count($messages) > 12 || ! array_is_list($messages)) {
            return $this->response->setStatusCode(400)->setJSON(['message' => lang('Ai.invalid_message')]);
        }

        $contents = [];

        foreach ($messages as $index => $message) {
            $expectedRole = $index % 2 === 0 ? 'user' : 'model';
            if (! is_array($message) || ($message['role'] ?? null) !== $expectedRole || ! is_string($message['text'] ?? null)
                                     || trim($message['text']) === '' || mb_strlen($message['text']) > 4000) {
                return $this->response->setStatusCode(400)->setJSON(['message' => lang('Ai.invalid_message')]);
            }
            $contents[] = ['role' => $expectedRole === 'model' ? 'assistant' : 'user', 'text' => $message['text']];
        }
        if (end($contents)['role'] !== 'user') {
            return $this->response->setStatusCode(400)->setJSON(['message' => lang('Ai.invalid_message')]);
        }

        $personId = (int) $this->employee->get_logged_in_employee_info()->person_id;
        if (! Services::throttler()->check('ai-chat-' . $personId, 10, 60)) {
            return $this->response->setStatusCode(429)->setJSON(['message' => lang('Ai.quota')]);
        }

        $question = $messages[count($messages) - 1]['text'];
        if (count($messages) >= 3 && preg_match('/\b(it|that|this|they|them|those|these|there)\b/i', $question)) {
            $question = $messages[count($messages) - 3]['text'] . ' ' . $question;
        }
        $modules           = $this->getMenuLocations($personId);
        $reportPermissions = $this->getReportPermissions($personId, $modules);
        $help              = new ApplicationHelp();
        $settings          = new AiChatSettings(config(OSPOS::class)->settings, $this->encrypter());
        $asksForFigures    = $settings->answersBusinessQuestions() && $this->asksForFigures($help, $messages);
        if (! $asksForFigures && ! $help->isInScope($question)) {
            return $this->response->setJSON(['reply' => lang('Ai.out_of_scope')]);
        }
        if (! $asksForFigures && $help->isRestricted($question, $modules, $reportPermissions)) {
            return $this->response->setJSON(['reply' => lang('Ai.no_access')]);
        }
        $sources    = $asksForFigures ? [] : $help->search($question, $modules);
        $navigation = $asksForFigures ? [] : $help->navigation($question, $modules);
        if (! $asksForFigures && $sources === [] && $navigation === []) {
            return $this->response->setJSON(['reply' => lang('Ai.no_sources')]);
        }
        $usage = new AiChatUsage(Database::connect());
        try {
            $requestId = $this->reserveRequest($usage, $personId);
        } catch (Throwable $exception) {
            log_message('error', 'AI usage reservation failed: {message}', ['message' => $exception->getMessage()]);
            return $this->response->setStatusCode(503)->setJSON(['message' => lang('Ai.unavailable')]);
        }
        if ($requestId === null) {
            return $this->response->setStatusCode(429)->setJSON(['message' => lang('Ai.daily_limit')]);
        }
        $http     = Services::curlrequest();
        $client   = $settings->client($http);
        $access   = $help->access($question, $modules, $reportPermissions);
        $insights = null;
        if ($settings->answersBusinessQuestions()) {
            $insights = new BusinessInsights($personId, config(OSPOS::class)->settings, $this->employee, model(Stock_location::class), fn (): bool => $this->reserveLookup($usage, $personId));
            // Lookups make an answer take longer; an open session would hold up the employee's other pages meanwhile.
            $this->session->close();
        }

        try {
            $reply = $client->send($contents, $sources, $navigation, $access, $insights);
            $this->clearKeyRejection($settings);
        } catch (RuntimeException $exception) {
            $reason = $exception->getMessage();
            $this->recordTokens($usage, $requestId, $client);
            if (! $settings->usesOwnKey()) {
                return $this->failure($reason === 'authentication' ? 'unavailable' : $reason);
            }
            if ($reason === 'authentication') {
                $this->recordKeyRejection();
            }
            if (! $settings->fallbackToSystem() || $reason === 'empty_response') {
                return $this->failure($reason, $settings, $this->employee->isAdmin($personId));
            }

            try {
                $client = AiChatSettings::systemClient($http);
                // Earlier answers may hold store figures, which only the store's own provider may receive.
                $reply    = $client->send($insights === null ? $contents : array_slice($contents, -1), $sources, $navigation, $access);
                $insights = null;
            } catch (RuntimeException $systemException) {
                return $this->failure($systemException->getMessage() === 'authentication' ? 'unavailable' : $systemException->getMessage());
            }
        }

        $this->recordTokens($usage, $requestId, $client);

        $references = [];
        foreach ($asksForFigures ? [] : $help->relevantModules($question, $modules) as $module) {
            $route = $module === 'config' ? 'configs' : $module;
            $references[] = ['label' => lang('Module.' . $module), 'url' => site_url($route)];
        }
        return $this->response->setJSON(['reply' => $reply, 'navigation' => $navigation, 'references' => $references, 'requestId' => $requestId]
            + ($insights === null ? [] : ['figures' => $insights->evidence(), 'names' => $insights->names()]));
    }

    /**
     * A short follow-up such as "and last month?" or "for the main store?" is judged together with the question before it.
     *
     * @param list<array{role: string, text: string}> $messages
     */
    private function asksForFigures(ApplicationHelp $help, array $messages): bool
    {
        $question = $messages[count($messages) - 1]['text'];
        if ($help->asksForFigures($question)) {
            return true;
        }

        return count($messages) >= 3 && ! $help->isInScope($question) && $help->asksForFigures($messages[count($messages) - 3]['text'] . ' ' . $question);
    }

    private function reserveRequest(AiChatUsage $usage, int $personId): ?int
    {
        return $usage->reserve($personId, max(1, (int) env('aiChat.dailyUserLimit', 100)), max(1, (int) env('aiChat.dailyStoreLimit', 1000)));
    }

    /**
     * A lookup counts like a question. Its tokens belong to the question's own record, so it is recorded with none.
     */
    private function reserveLookup(AiChatUsage $usage, int $personId): bool
    {
        if (! Services::throttler()->check('ai-chat-' . $personId, 10, 60)) {
            return false;
        }

        try {
            $lookupId = $this->reserveRequest($usage, $personId);
            if ($lookupId === null) {
                return false;
            }
            $usage->recordTokens($lookupId, 0, 0);

            return true;
        } catch (Throwable $exception) {
            log_message('error', 'AI usage reservation failed: {message}', ['message' => $exception->getMessage()]);

            return false;
        }
    }

    private function recordTokens(AiChatUsage $usage, int $requestId, AiChatClient $client): void
    {
        try {
            [$inputTokens, $outputTokens] = $client->usage();
            $usage->recordTokens($requestId, $inputTokens, $outputTokens);
        } catch (Throwable $exception) {
            log_message('error', 'AI usage recording failed: {message}', ['message' => $exception->getMessage()]);
        }
    }

    /**
     * @param string $reason configuration, authentication, quota, empty_response or unavailable, from AiChatClient
     */
    private function failure(string $reason, ?AiChatSettings $ownKey = null, bool $isAdmin = false): ResponseInterface
    {
        if ($reason === 'authentication' && $ownKey !== null) {
            $message = $isAdmin ? lang('Ai.key_rejected_admin', [$ownKey->providerName()]) : lang('Ai.key_rejected');

            return $this->response->setStatusCode(503)->setJSON(['message' => $message]);
        }
        $key = match ($reason) {
            'configuration', 'quota', 'empty_response' => $reason,
            default                                    => 'unavailable',
        };

        return $this->response->setStatusCode($key === 'quota' ? 429 : 503)->setJSON(['message' => lang('Ai.' . $key)]);
    }

    /**
     * Only reads a provisioned key: checkEncryption() may rotate it, which does not belong in a chat request.
     */
    private function encrypter(): ?EncrypterInterface
    {
        if (strlen((string) config('Encryption')->key) < 64) {
            return null;
        }

        try {
            return Services::encrypter();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Remembered so the settings home can warn administrators; cleared by the next answer from the own key.
     */
    private function recordKeyRejection(): void
    {
        try {
            model(Appconfig::class)->save(['ai_chat_key_error' => date('Y-m-d H:i')]);
        } catch (Throwable $exception) {
            log_message('error', 'AI key rejection could not be recorded: {message}', ['message' => $exception->getMessage()]);
        }
    }

    private function clearKeyRejection(AiChatSettings $settings): void
    {
        if ($settings->keyRejectedAt() === '') {
            return;
        }

        try {
            model(Appconfig::class)->save(['ai_chat_key_error' => '']);
        } catch (Throwable $exception) {
            log_message('error', 'AI key rejection could not be cleared: {message}', ['message' => $exception->getMessage()]);
        }
    }

    /**
     * @return array<string, string> 'home', 'office' or 'both', keyed by module ID
     */
    private function getMenuLocations(int $personId): array
    {
        $locations = [];

        foreach ($this->module->get_allowed_home_modules($personId)->getResult() as $module) {
            $locations[$module->module_id] = 'home';
        }

        foreach ($this->module->get_allowed_office_modules($personId)->getResult() as $module) {
            $locations[$module->module_id] = isset($locations[$module->module_id]) ? 'both' : 'office';
        }

        return $locations;
    }

    /**
     * @param array<string, string> $modules
     *
     * @return list<string>
     */
    private function getReportPermissions(int $personId, array $modules): array
    {
        if (! isset($modules['reports'])) {
            return [];
        }
        $permissions = array_column($this->employee->get_employee_grants($personId), 'permission_id');

        return array_values(array_filter($permissions, static fn (string $permission): bool => str_starts_with($permission, 'reports_')));
    }
}
