<?php

namespace App\Libraries;

use CodeIgniter\Encryption\EncrypterInterface;
use CodeIgniter\HTTP\CURLRequest;
use Throwable;

/**
 * Which AI answers AI chat: the system default (Gemini, configured in .env by the operator) or the store's own
 * API key for one provider, kept encrypted in app_config. Settings live in each store's database.
 */
class AiChatSettings
{
    public const MODE_SYSTEM     = 'system';
    public const MODE_OWN_KEY    = 'own_key';
    public const SYSTEM_PROVIDER = 'gemini';

    /**
     * Brand names are not translated. 'model' is preselected when the provider lists it.
     */
    public const PROVIDERS = [
        'openai'    => ['name' => 'OpenAI', 'class' => OpenAiChat::class, 'model' => 'gpt-5-mini', 'key_prefix' => 'sk-'],
        'anthropic' => ['name' => 'Anthropic', 'class' => AnthropicChat::class, 'model' => 'claude-haiku-5-5', 'key_prefix' => 'sk-ant-'],
        'gemini'    => ['name' => 'Google Gemini', 'class' => GeminiChat::class, 'model' => 'gemini-3.1-flash-lite', 'key_prefix' => 'AIza'],
    ];

    public const KEY_PATTERN = '/^[\x21-\x7E]{20,512}$/';

    /**
     * Value of the model list's "enter another model ID" option; the ID itself comes in ai_chat_model_custom.
     */
    public const CUSTOM_MODEL = '-custom-';

    public function __construct(private array $settings, private ?EncrypterInterface $encrypter = null)
    {
    }

    public static function isProvider(mixed $provider): bool
    {
        return is_string($provider) && isset(self::PROVIDERS[$provider]);
    }

    public static function providerLabel(string $provider): string
    {
        return self::PROVIDERS[$provider]['name'] ?? '';
    }

    public static function clientFor(string $provider, CURLRequest $http, string $apiKey, string $model): AiChatClient
    {
        $class = self::PROVIDERS[$provider]['class'];

        return new $class($http, $apiKey, $model);
    }

    public static function systemClient(CURLRequest $http): AiChatClient
    {
        return new GeminiChat($http, (string) env('gemini.apiKey', ''), self::systemModel());
    }

    public static function systemModel(): string
    {
        return (string) env('gemini.model', self::PROVIDERS[self::SYSTEM_PROVIDER]['model']);
    }

    public function mode(): string
    {
        return ($this->settings['ai_chat_mode'] ?? '') === self::MODE_OWN_KEY ? self::MODE_OWN_KEY : self::MODE_SYSTEM;
    }

    /**
     * The own key is used only when it is fully set up; anything less behaves as the system default.
     */
    public function usesOwnKey(): bool
    {
        return $this->mode() === self::MODE_OWN_KEY
            && self::isProvider($this->settings['ai_chat_provider'] ?? null)
            && ($this->settings['ai_chat_api_key'] ?? '') !== ''
            && preg_match(AiChatClient::MODEL_PATTERN, (string) ($this->settings['ai_chat_model'] ?? '')) === 1;
    }

    /**
     * The provider saved for the own key, even while the system default is selected.
     */
    public function savedProvider(): string
    {
        $provider = $this->settings['ai_chat_provider'] ?? '';

        return self::isProvider($provider) ? $provider : 'openai';
    }

    public function provider(): string
    {
        return $this->usesOwnKey() ? $this->savedProvider() : self::SYSTEM_PROVIDER;
    }

    public function providerName(): string
    {
        return self::providerLabel($this->provider());
    }

    public function model(): string
    {
        return $this->usesOwnKey() ? (string) $this->settings['ai_chat_model'] : self::systemModel();
    }

    public function savedModel(): string
    {
        return (string) ($this->settings['ai_chat_model'] ?? '');
    }

    public function hasSavedKey(): bool
    {
        return ($this->settings['ai_chat_api_key'] ?? '') !== '';
    }

    public function keyHint(): string
    {
        return (string) ($this->settings['ai_chat_key_hint'] ?? '');
    }

    public function fallbackToSystem(): bool
    {
        return ! empty($this->settings['ai_chat_fallback']);
    }

    /**
     * An administrator switches this on for one recipient: the system default or the store's own provider. An own key
     * that is not fully set up does not send figures to the system default instead.
     */
    public function answersBusinessQuestions(): bool
    {
        return ($this->mode() === self::MODE_SYSTEM || $this->usesOwnKey()) && ($this->settings['ai_chat_insights'] ?? '') === '1';
    }

    /**
     * When the provider last rejected the own key, or '' when it has worked since.
     */
    public function keyRejectedAt(): string
    {
        return $this->usesOwnKey() ? (string) ($this->settings['ai_chat_key_error'] ?? '') : '';
    }

    public function apiKey(): string
    {
        $stored = (string) ($this->settings['ai_chat_api_key'] ?? '');
        if ($stored === '' || $this->encrypter === null) {
            return '';
        }

        try {
            return (string) $this->encrypter->decrypt($stored);
        } catch (Throwable) {
            return '';
        }
    }

    public function client(CURLRequest $http): AiChatClient
    {
        return $this->usesOwnKey()
            ? self::clientFor($this->provider(), $http, $this->apiKey(), $this->model())
            : self::systemClient($http);
    }
}
