<?php

namespace Tests\Feature;

use App\Jobs\SendSlackNotification;
use App\Models\Inquiry;
use App\Notifications\SlackNotification;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Support\FeatureTestCase;

class InquiryControllerTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear(md5('inquiry'));
        $this->createTestInquiry();
    }

    protected function tearDown(): void
    {
        RateLimiter::clear(md5('inquiry'));
        parent::tearDown();
    }

    private function createTestInquiry(): void
    {
        // テスト用の問い合わせを作成
        Inquiry::insert([
            [
                'user_id' => null,
                'name' => 'テストユーザー1',
                'email' => null,
                'message' => 'テスト用のお問い合わせ1です。',
            ],
            [
                'user_id' => $this->normalUser->id,
                'name' => 'テストユーザー2',
                'email' => 'email@test.com',
                'message' => 'テスト用のお問い合わせ2です。',
            ],
        ]);
    }

    #[Test]
    public function ログインユーザーが問い合わせを送れる(): void
    {
        Bus::fake([SendSlackNotification::class]);
        // normalUserのIDを取得
        $userId = $this->normalUser->id;

        // 投稿内容
        $inquiry = [
            'name' => 'テストユーザー1',
            'email' => null,
            'message' => 'テスト用のお問い合わせ1です。',
            'opened_at' => time() - 10, // honeypot用のフィールド
            'company' => '', // honeypot用のフィールド
        ];

        $response = $this->actingAs($this->normalUser)->postJson('/api/inquiry', $inquiry);

        // 投稿内容がDBにあるか確認
        $this->assertDatabaseHas('inquiries', [
            'user_id' => $userId,
            'name' => 'テストユーザー1',
            'email' => null,
            'message' => 'テスト用のお問い合わせ1です。',
        ]);
        $response->assertCreated()->assertJson(['message' => 'ok']);
        Bus::assertDispatchedAfterResponseTimes(SendSlackNotification::class, 1);
    }

    #[Test]
    public function メールアドレスのキーを省略しても問い合わせを一件保存する(): void
    {
        Bus::fake([SendSlackNotification::class]);
        $before = Inquiry::count();
        $inquiry = ['name' => 'ゲスト', 'message' => 'メールアドレスなしの問い合わせ'];

        $this->postJson('/api/inquiry', $inquiry + ['opened_at' => time() - 10])
            ->assertCreated()->assertJson(['message' => 'ok']);

        $this->assertDatabaseCount('inquiries', $before + 1);
        $this->assertDatabaseHas('inquiries', $inquiry + ['user_id' => null, 'email' => null]);
        Bus::assertDispatchedAfterResponseTimes(SendSlackNotification::class, 1);
    }

    #[Test]
    public function ゲストユーザーが問い合わせを送れる(): void
    {
        // 投稿内容
        $inquiry = [
            'name' => 'ゲストユーザー',
            'email' => 'test@email.com',
            'message' => 'テスト用のお問い合わせ1です。',
            'opened_at' => time() - 10, // honeypot用のフィールド
            'company' => '', // honeypot用のフィールド
        ];

        $response = $this->postJson('/api/inquiry', $inquiry);

        // 投稿内容がDBにあるか確認
        $this->assertDatabaseHas('inquiries', [
            'user_id' => null,
            'name' => 'ゲストユーザー',
            'email' => 'test@email.com',
            'message' => 'テスト用のお問い合わせ1です。',
        ]);
        $response->assertCreated()->assertJson(['message' => 'ok']);
        Notification::assertSentOnDemandTimes(SlackNotification::class, 1);
        Notification::assertSentOnDemand(SlackNotification::class,
            function (SlackNotification $notification, array $channels, object $recipient) use ($inquiry): bool {
                $text = $notification->toSlack($recipient)->toArray()['text'];

                return $channels === ['slack']
                    && str_contains($text, '問い合わせ')
                    && ! str_contains($text, $inquiry['name'])
                    && ! str_contains($text, $inquiry['email'])
                    && ! str_contains($text, $inquiry['message']);
            });
    }

    #[Test]
    public function slackへの通知が失敗しても問い合わせは保存される(): void
    {
        $this->mock(Dispatcher::class)->expects('send')->andThrow(new RuntimeException('通知失敗'));
        $payload = $this->inquiryPayload();

        $this->postJson('/api/inquiry', $payload)->assertCreated();

        $this->assertDatabaseHas('inquiries', ['message' => $payload['message']]);
    }

    #[Test]
    public function 管理者が問い合わせを取得できる(): void
    {
        $response = $this->actingAs($this->adminUser)->getJson('/api/admin/inquiry', ['Accept' => 'application/json']);
        $response->assertStatus(200);
        $this->assertCount(2, $response->json());
    }

    #[Test]
    public function 一般ユーザーが問い合わせを取得できない(): void
    {
        $response = $this->actingAs($this->normalUser)->getJson('/api/admin/inquiry', ['Accept' => 'application/json']);
        $response->assertStatus(403);
    }

    #[Test]
    public function 管理者が問い合わせを削除できる(): void
    {
        $target = Inquiry::query()->latest('id')->first();
        $response = $this->actingAs($this->adminUser)->deleteJson("/api/admin/inquiry/{$target->id}", ['Accept' => 'application/json']);
        $response->assertNoContent();
        $this->assertDatabaseMissing('inquiries', ['id' => $target->id]);
    }

    #[Test]
    public function 一般ユーザーが問い合わせを削除できない(): void
    {
        $target = Inquiry::query()->latest('id')->first();
        $response = $this->actingAs($this->normalUser)->deleteJson("/api/admin/inquiry/{$target->id}", ['Accept' => 'application/json']);
        $response->assertStatus(403);
        $this->assertDatabaseHas('inquiries', ['id' => $target->id]);
    }

    private function inquiryPayload(): array
    {
        return [
            'name' => '利用者',
            'email' => null,
            'message' => '試験についての問い合わせ',
            'opened_at' => time() - 10,
            'company' => '',
        ];
    }

    #[Test]
    public function スパム判定時は通常と同じ応答を返し保存も通知もしない(): void
    {
        Bus::fake([SendSlackNotification::class]);
        foreach ([['company' => '自動入力'], ['opened_at' => time() + 60]] as $input) {
            $this->postJson('/api/inquiry', $input + $this->inquiryPayload())
                ->assertCreated()->assertExactJson(['message' => 'ok']);
        }

        $this->assertDatabaseCount('inquiries', 2);
        Bus::assertNotDispatchedAfterResponse(SendSlackNotification::class);
    }

    #[Test]
    public function 必須項目やメール形式や本文の上限に違反すると保存も通知もしない(): void
    {
        Bus::fake([SendSlackNotification::class]);
        $this->postJson('/api/inquiry', [
            'email' => 'invalid', 'message' => str_repeat('あ', 5001),
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'message', 'opened_at']);

        $this->assertDatabaseCount('inquiries', 2);
        Bus::assertNotDispatchedAfterResponse(SendSlackNotification::class);
    }

    #[Test]
    public function 短時間の問い合わせは10件まで受け付け11件目は保存も通知もしない(): void
    {
        Bus::fake([SendSlackNotification::class]);
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/inquiry', $this->inquiryPayload())->assertCreated();
        }

        $this->postJson('/api/inquiry', $this->inquiryPayload())
            ->assertTooManyRequests()->assertHeader('Retry-After');

        $this->assertDatabaseCount('inquiries', 12);
        Bus::assertDispatchedAfterResponseTimes(SendSlackNotification::class, 10);
    }
}
