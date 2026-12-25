<?php

namespace Tests\Support;

use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\URI;
use Config\App;
use Config\Services;
use RuntimeException;

/**
 * Stands in for the SMS company and keeps what was sent to it.
 */
class FakeSmsClient extends CURLRequest
{
    /**
     * @var list<array{url: string, options: array}>
     */
    public array $sent = [];

    /**
     * @param string|null $answer the body of the reply, or null when the company cannot be reached
     */
    public function __construct(public ?string $answer = '{"status":"success"}', public int $status = 200)
    {
        parent::__construct(config(App::class), new URI());
    }

    public static function inject(?string $answer = '{"status":"success"}', int $status = 200): self
    {
        $client = new self($answer, $status);
        Services::injectMock('curlrequest', $client);

        return $client;
    }

    public function request($method, string $url, array $options = []): ResponseInterface
    {
        $this->sent[] = ['url' => $url, 'options' => $options];
        if ($this->answer === null) {
            throw new RuntimeException('unreachable, key secret-key');
        }

        return Services::response(null, false)->setStatusCode($this->status)->setBody($this->answer);
    }

    public function lastCode(): string
    {
        preg_match('/\b\d{6}\b/', end($this->sent)['options']['json']['message'], $match);

        return $match[0];
    }
}
