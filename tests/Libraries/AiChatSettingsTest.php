<?php

namespace Tests\Libraries;

use App\Libraries\AiChatSettings;
use App\Libraries\AnthropicChat;
use App\Libraries\GeminiChat;
use App\Libraries\OpenAiChat;
use CodeIgniter\Encryption\EncrypterInterface;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * @internal
 */
final class AiChatSettingsTest extends CIUnitTestCase
{
    private const OWN_KEY = [
        'ai_chat_mode'      => 'own_key',
        'ai_chat_provider'  => 'anthropic',
        'ai_chat_api_key'   => 'encrypted',
        'ai_chat_key_hint'  => '9f3a',
        'ai_chat_model'     => 'claude-haiku-5-5',
        'ai_chat_fallback'  => '1',
        'ai_chat_key_error' => '2026-12-14 09:42',
    ];

    public function testClient_AcceptsSystemDefaultWhenNothingIsSaved(): void
    {
        $settings = new AiChatSettings([]);

        $this->assertSame(AiChatSettings::MODE_SYSTEM, $settings->mode());
        $this->assertFalse($settings->usesOwnKey());
        $this->assertSame('Google Gemini', $settings->providerName());
        $this->assertInstanceOf(GeminiChat::class, $settings->client($this->createMock(CURLRequest::class)));
        $this->assertSame('', $settings->keyRejectedAt());
    }

    public function testClient_AcceptsOwnKeyWithDecryptedKey(): void
    {
        $encrypter = $this->createMock(EncrypterInterface::class);
        $encrypter->expects($this->once())->method('decrypt')->with('encrypted')->willReturn('sk-ant-real-key');
        $settings = new AiChatSettings(self::OWN_KEY, $encrypter);

        $this->assertTrue($settings->usesOwnKey());
        $this->assertSame('Anthropic', $settings->providerName());
        $this->assertSame('claude-haiku-5-5', $settings->model());
        $this->assertTrue($settings->fallbackToSystem());
        $this->assertSame('2026-12-14 09:42', $settings->keyRejectedAt());
        $this->assertInstanceOf(AnthropicChat::class, $settings->client($this->createMock(CURLRequest::class)));
    }

    public function testUsesOwnKey_RequiresSavedKeyAndValidModel(): void
    {
        $this->assertFalse((new AiChatSettings(['ai_chat_api_key' => ''] + self::OWN_KEY))->usesOwnKey());
        $this->assertFalse((new AiChatSettings(['ai_chat_model' => 'bad/model'] + self::OWN_KEY))->usesOwnKey());
        $this->assertFalse((new AiChatSettings(['ai_chat_provider' => 'unknown'] + self::OWN_KEY))->usesOwnKey());
        $this->assertFalse((new AiChatSettings(['ai_chat_mode' => 'system'] + self::OWN_KEY))->usesOwnKey());
    }

    public function testKeyRejectedAt_RejectsWarningWhileSystemDefaultIsSelected(): void
    {
        $this->assertSame('', (new AiChatSettings(['ai_chat_mode' => 'system'] + self::OWN_KEY))->keyRejectedAt());
    }

    public function testApiKey_RejectsUndecryptableKey(): void
    {
        $encrypter = $this->createMock(EncrypterInterface::class);
        $encrypter->method('decrypt')->willThrowException(new RuntimeException('bad key'));

        $this->assertSame('', (new AiChatSettings(self::OWN_KEY, $encrypter))->apiKey());
        $this->assertSame('', (new AiChatSettings(self::OWN_KEY))->apiKey());
    }

    public function testClientFor_AcceptsEveryProvider(): void
    {
        $http = $this->createMock(CURLRequest::class);

        $this->assertInstanceOf(OpenAiChat::class, AiChatSettings::clientFor('openai', $http, 'k', 'm'));
        $this->assertInstanceOf(AnthropicChat::class, AiChatSettings::clientFor('anthropic', $http, 'k', 'm'));
        $this->assertInstanceOf(GeminiChat::class, AiChatSettings::clientFor('gemini', $http, 'k', 'm'));
        $this->assertFalse(AiChatSettings::isProvider('azure'));
    }

    public function testAnswersBusinessQuestions_RequiresExplicitChoiceAndACompleteOwnKey(): void
    {
        $this->assertFalse((new AiChatSettings([]))->answersBusinessQuestions());
        $this->assertFalse((new AiChatSettings(self::OWN_KEY))->answersBusinessQuestions());
        $this->assertFalse((new AiChatSettings(['ai_chat_insights' => '0'] + self::OWN_KEY))->answersBusinessQuestions());
        $this->assertTrue((new AiChatSettings(['ai_chat_insights' => '1', 'ai_chat_mode' => 'system'] + self::OWN_KEY))->answersBusinessQuestions());
        $this->assertTrue((new AiChatSettings(['ai_chat_insights' => '1']))->answersBusinessQuestions());
        $this->assertFalse((new AiChatSettings(['ai_chat_insights' => '1', 'ai_chat_api_key' => ''] + self::OWN_KEY))->answersBusinessQuestions());
        $this->assertTrue((new AiChatSettings(['ai_chat_insights' => '1'] + self::OWN_KEY))->answersBusinessQuestions());
    }
}
