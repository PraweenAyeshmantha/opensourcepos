<?php

namespace Tests\Libraries;

use App\Libraries\Sms_lib;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use Config\Services;
use Tests\Support\FakeSmsClient;

class Sms_libTest extends CIUnitTestCase
{
    private array $before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->before                  = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = [
            'msg_gateway' => Sms_lib::TEXT_LK, 'msg_uid' => '', 'msg_src' => 'MyShop',
            'msg_pwd'     => Services::encrypter()->encrypt('secret-key'),
        ] + $this->before;
    }

    protected function tearDown(): void
    {
        config(OSPOS::class)->settings = $this->before;
        parent::tearDown();
    }

    public function testSendSMS_UsesTextLk(): void
    {
        $client = FakeSmsClient::inject();

        $this->assertTrue((new Sms_lib())->sendSMS(94771234567, 'Hello & bye'));
        $this->assertSame('https://app.text.lk/api/v3/sms/send', $client->sent[0]['url']);
        $this->assertSame('Bearer secret-key', $client->sent[0]['options']['headers']['Authorization']);
        $this->assertSame(['recipient' => '94771234567', 'sender_id' => 'MyShop', 'type' => 'plain', 'message' => 'Hello & bye'], $client->sent[0]['options']['json']);
    }

    public function testSendSMS_UsesNotifyLk(): void
    {
        config(OSPOS::class)->settings = ['msg_gateway' => Sms_lib::NOTIFY_LK, 'msg_uid' => '42'] + config(OSPOS::class)->settings;
        $client = FakeSmsClient::inject();

        $this->assertTrue((new Sms_lib())->sendSMS(94771234567, 'Hello'));
        $this->assertSame('https://app.notify.lk/api/v1/send', $client->sent[0]['url']);
        $this->assertSame(['user_id' => '42', 'api_key' => 'secret-key', 'sender_id' => 'MyShop', 'to' => '94771234567', 'message' => 'Hello'], $client->sent[0]['options']['form_params']);
    }

    public function testSendSMS_ReportsRefusalsAndFailures(): void
    {
        foreach ([['{"status":"error"}', 200], ['{"status":"success"}', 401], ['', 500], [null, 0]] as [$answer, $status]) {
            FakeSmsClient::inject($answer, $status);
            $this->assertFalse((new Sms_lib())->sendSMS(94771234567, 'Hello'), (string) $answer);
        }
    }

    public function testSendSMS_SendsNothingUntilSetUp(): void
    {
        $client = FakeSmsClient::inject();
        $ready  = config(OSPOS::class)->settings;

        foreach ([['msg_gateway' => ''], ['msg_gateway' => 'http://169.254.169.254'], ['msg_pwd' => ''], ['msg_src' => ' '], ['msg_gateway' => Sms_lib::NOTIFY_LK]] as $change) {
            config(OSPOS::class)->settings = $change + $ready;
            $this->assertFalse((new Sms_lib())->sendSMS(94771234567, 'Hello'), json_encode($change));
        }
        $this->assertSame([], $client->sent);
    }
}
