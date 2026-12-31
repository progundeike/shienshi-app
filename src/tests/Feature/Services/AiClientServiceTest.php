<?php

namespace Tests\Feature\Services;

use App\Exceptions\AiResponseException;
use App\Services\AiClientService;
use App\Services\PromptService;
use InvalidArgumentException;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Responses;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Testing\Enums\OverrideStrategy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class AiClientServiceTest extends TestCase
{
    private const PROMPT = [['role' => 'user', 'content' => 'テスト用の質問']];

    protected function setUp(): void
    {
        parent::setUp();
        config(['openai.model' => 'gpt-5-nano']);
    }

    private function reply(string $text, string $status = 'completed'): CreateResponse
    {
        return CreateResponse::fake([
            'status' => $status,
            'output' => [[
                'type' => 'message',
                'id' => 'msg_test',
                'role' => 'assistant',
                'status' => $status,
                'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
            ]],
        ], strategy: OverrideStrategy::Replace);
    }

    #[Test]
    #[TestWith(['回答の途中', 'incomplete'])]
    #[TestWith(['   ', 'completed'])]
    public function 質問は保存を無効にして送信し空白や未完了の回答を採用しない(string $text, string $status): void
    {
        $fake = OpenAI::fake([
            $this->reply($text, $status),
            $this->reply('確定した回答'),
        ]);

        $result = (new AiClientService)->generateText(self::PROMPT);

        $this->assertSame('確定した回答', $result);
        $fake->assertSent(Responses::class, 2);
        $fake->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
            && $params['model'] === 'gpt-5-nano'
            && $params['input'] === self::PROMPT
            && $params['store'] === false);
    }

    #[Test]
    public function 添削では一時的な障害後にも指定したスキーマで再試行し成功した時点で終了する(): void
    {
        $schema = (new PromptService)->answerStructuredOutputSchema();
        $json = '{"evaluations":[]}';
        $fake = OpenAI::fake();
        $fake->addResponses([new RuntimeException('timeout'), $this->reply($json)]);

        $result = (new AiClientService)->generateStructuredOutput(self::PROMPT, $schema);

        $this->assertSame($json, $result);
        $fake->assertSent(Responses::class, 2);
        $fake->assertSent(Responses::class, fn (string $method, array $params): bool => $method === 'create'
            && $params['input'] === self::PROMPT
            && $params['store'] === false
            && $params['text']['format']['type'] === 'json_schema'
            && $params['text']['format']['strict'] === true
            && $params['text']['format']['schema'] === $schema);
    }

    #[Test]
    public function 質問で通信が2回失敗したときは最後の例外を保持して通知する(): void
    {
        $lastError = new RuntimeException('timeout');
        $fake = OpenAI::fake();
        $fake->addResponses([new RuntimeException, $lastError]);

        try {
            (new AiClientService)->generateText(self::PROMPT);
            $this->fail('通信失敗時に例外が発生しませんでした。');
        } catch (AiResponseException $e) {
            $this->assertSame($lastError, $e->getPrevious());
        }
        $fake->assertSent(Responses::class, 2);
    }

    #[Test]
    public function 添削結果が空か未完了のまま2回に達すると例外を返す(): void
    {
        $fake = OpenAI::fake([
            $this->reply(''),
            $this->reply('途中', 'incomplete'),
        ]);

        try {
            (new AiClientService)->generateStructuredOutput(self::PROMPT, (new PromptService)->answerStructuredOutputSchema());
            $this->fail('添削が未完了のまま成功しました。');
        } catch (AiResponseException $e) {
            $this->assertStringContainsString('incomplete', $e->getMessage());
        }
        $fake->assertSent(Responses::class, 2);
    }

    #[Test]
    public function 未対応のモデルは送信前に拒否する(): void
    {
        OpenAI::fake();
        config(['openai.model' => 'unsupported-model']);
        $this->expectException(InvalidArgumentException::class);
        new AiClientService;
    }
}
