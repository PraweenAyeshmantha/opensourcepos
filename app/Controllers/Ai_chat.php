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
        parent::__construct('config');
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
        $sources = (new ApplicationHelp())->search(
            $question,
            fn (string $permission): bool => $this->employee->has_module_grant($permission, $personId),
        );
        $client = new GeminiChat(Services::curlrequest(), (string) env('gemini.apiKey', ''), (string) env('gemini.model', 'gemini-3.1-flash-lite'));

        try {
            $reply = $client->send($contents, $sources);
        } catch (RuntimeException $exception) {
            $key = match ($exception->getMessage()) {
                'configuration'  => 'configuration',
                'quota'          => 'quota',
                'empty_response' => 'empty_response',
                default          => 'unavailable',
            };

            return $this->response->setStatusCode($key === 'quota' ? 429 : 503)->setJSON(['message' => lang('Ai.' . $key)]);
        }

        if ($sources !== []) {
            $references = array_map(static fn (array $source): string => '`' . $source['file'] . ':' . $source['line'] . '`', $sources);
            $reply .= "\n\n" . lang('Ai.application_sources') . ': ' . implode(', ', $references);
        }

        return $this->response->setJSON(['reply' => $reply]);
    }
}
