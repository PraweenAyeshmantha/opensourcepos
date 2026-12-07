<?php

namespace App\Controllers;

use App\Libraries\ApplicationHelp;
use App\Libraries\GeminiChat;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use RuntimeException;

class Ai_chat extends Secure_Controller
{
    public function __construct()
    {
        // Every employee may chat; answers are limited to the modules and reports they can open.
        parent::__construct();
    }

    public function getIndex(): string
    {
        return view('ai_chat/index');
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
            $contents[] = ['role' => $expectedRole, 'parts' => [['text' => $message['text']]]];
        }
        if (end($contents)['role'] !== 'user') {
            return $this->response->setStatusCode(400)->setJSON(['message' => lang('Ai.invalid_message')]);
        }

        $personId = (int) $this->employee->get_logged_in_employee_info()->person_id;
        if (! Services::throttler()->check('ai-chat-' . $personId, 10, 60)) {
            return $this->response->setStatusCode(429)->setJSON(['message' => lang('Ai.quota')]);
        }

        $question = $messages[count($messages) - 1]['text'];
        if (count($messages) >= 3 && str_word_count($question) < 5) {
            $question = $messages[count($messages) - 3]['text'] . ' ' . $question;
        }
        $modules           = $this->getMenuLocations($personId);
        $reportPermissions = $this->getReportPermissions($personId, $modules);
        $help              = new ApplicationHelp();
        if ($help->isRestricted($question, $modules, $reportPermissions)) {
            return $this->response->setJSON(['reply' => lang('Ai.no_access')]);
        }
        $client = new GeminiChat(Services::curlrequest(), (string) env('gemini.apiKey', ''), (string) env('gemini.model', 'gemini-3.1-flash-lite'));

        try {
            $reply = $client->send($contents, $help->search($question, $modules), $help->navigation($question, $modules), $help->access($question, $modules, $reportPermissions));
        } catch (RuntimeException $exception) {
            $key = match ($exception->getMessage()) {
                'configuration'  => 'configuration',
                'quota'          => 'quota',
                'empty_response' => 'empty_response',
                default          => 'unavailable',
            };

            return $this->response->setStatusCode($key === 'quota' ? 429 : 503)->setJSON(['message' => lang('Ai.' . $key)]);
        }

        return $this->response->setJSON(['reply' => $reply]);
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
