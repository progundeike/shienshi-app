<?php

namespace Tests\Feature;

use App\Models\NewsItem;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class NewsItemControllerTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestNewsItems();
    }

    private function createTestNewsItems()
    {
        NewsItem::query()->delete();

        NewsItem::insert([
            [
                'title' => 'おしらせ1',
                'content' => null,
                'published_at' => now()->subDay(),
            ],
            [
                'title' => 'news_item2',
                'content' => 'This is news item content message for testing.',
                'published_at' => now(),
            ],
        ]);
    }

    #[Test]
    public function お知らせ一覧を取得できる(): void
    {
        $response = $this->getJson('/api/news');

        $response->assertStatus(200);
        $this->assertSame(['news_item2', 'おしらせ1'], array_column($response->json(), 'title'));
    }

    #[Test]
    public function 管理者がお知らせを追加できる(): void
    {
        $newsItem = [
            'title' => 'おしらせ',
            'content' => '本文',
            'published_at' => now(),
        ];

        $response = $this->actingAs($this->adminUser)->postJson('/api/admin/news', $newsItem);

        $response->assertStatus(201);
        $this->assertDatabaseHas('news_items', [
            'title' => 'おしらせ',
            'content' => '本文',
        ]);
    }

    #[Test]
    public function 管理者がお知らせを編集できる(): void
    {
        $target = NewsItem::query()->latest('id')->first();
        $editTarget = [
            'id' => $target->id,
            'title' => '変更したタイトル',
            'content' => '変更した本文',
            'published_at' => Carbon::parse($target->published_at)->format('Y-m-d H:i:s'),
        ];

        $response = $this->actingAs($this->adminUser)->postJson('/api/admin/news', $editTarget);
        $response->assertStatus(200);
        $this->assertDatabaseHas('news_items', [
            'id' => $target->id,
            'title' => '変更したタイトル',
            'content' => '変更した本文',
            'published_at' => Carbon::parse($target->published_at)->format('Y-m-d H:i:s'),
        ]);
    }

    #[Test]
    public function 一般ユーザーがお知らせを追加できない(): void
    {
        $newsItem = [
            'title' => 'おしらせ',
            'content' => '本文',
            'published_at' => now(),
        ];

        $beforeCount = NewsItem::count();
        $response = $this->actingAs($this->normalUser)->postJson('/api/admin/news', $newsItem);

        $response->assertStatus(403);
        $this->assertDatabaseCount('news_items', $beforeCount);
    }

    #[Test]
    public function 一般ユーザーがお知らせを編集できない(): void
    {
        $target = NewsItem::query()->latest('id')->first();
        $original = [
            'id' => $target->id,
            'title' => $target->title,
            'content' => $target->content,
            'published_at' => Carbon::parse($target->published_at)->format('Y-m-d H:i:s'),
        ];

        $editTarget = [
            'id' => $target->id,
            'title' => '変更したタイトル',
            'content' => '変更した本文',
            'published_at' => Carbon::parse($target->published_at)->format('Y-m-d H:i:s'),
        ];

        $response = $this->actingAs($this->normalUser)->postJson('/api/admin/news', $editTarget);
        $response->assertStatus(403);
        $this->assertDatabaseHas('news_items', $original);
    }

    #[Test]
    public function 管理者がお知らせを削除できる(): void
    {
        $target = NewsItem::query()->latest('id')->first();
        $response = $this->actingAs($this->adminUser)->deleteJson("/api/admin/news/{$target->id}");
        $response->assertNoContent();
        $this->assertDatabaseMissing('news_items', ['id' => $target->id]);
    }

    #[Test]
    public function 一般ユーザーがお知らせを削除できない(): void
    {
        $target = NewsItem::query()->latest('id')->first();
        $beforeCount = NewsItem::count();

        $response = $this->actingAs($this->normalUser)->deleteJson("/api/admin/news/{$target->id}");
        $response->assertStatus(403);
        $this->assertDatabaseCount('news_items', $beforeCount);
    }

    #[Test]
    public function タイトルが長すぎる場合や公開日時が不正な場合は登録できない(): void
    {
        $this->actingAs($this->adminUser)->postJson('/api/admin/news', [
            'title' => str_repeat('あ', 256), 'published_at' => 'invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors(['title', 'published_at']);
        $this->assertDatabaseCount('news_items', 2);
    }

    #[Test]
    public function 存在しないお知らせの更新と削除は404を返し新規登録もしない(): void
    {
        $missingId = NewsItem::max('id') + 1;
        $this->actingAs($this->adminUser)->postJson('/api/admin/news', [
            'id' => $missingId, 'title' => '更新', 'published_at' => now(),
        ])->assertNotFound();
        $this->deleteJson("/api/admin/news/{$missingId}")->assertNotFound();
        $this->assertDatabaseCount('news_items', 2);
    }
}
