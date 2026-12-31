<?php

namespace Tests\Feature;

use App\Models\SiteAnnouncement;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class SiteAnnouncementControllerTest extends FeatureTestCase
{
    private const PUBLIC_URL = '/api/site-announcement';

    private const ADMIN_URL = '/api/admin/site-announcement';

    #[Test]
    public function 未登録の告知は非表示で管理画面には初期値を返す(): void
    {
        $response = $this->getJson(self::PUBLIC_URL)->assertOk()->assertExactJson([
            'top_visible' => false, 'header_visible' => false, 'message' => null,
        ]);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $edit = $this->actingAs($this->adminUser)->getJson(self::ADMIN_URL)->assertOk()->assertExactJson([
            'is_active' => false, 'maintenance_start_at' => null, 'message' => '',
        ]);
        $this->assertTrue($edit->headers->hasCacheControlDirective('no-store'));
    }

    #[Test]
    public function 開始24時間前になった瞬間からヘッダーに告知する(): void
    {
        $start = Carbon::parse('2030-02-01 03:00:00');
        SiteAnnouncement::create([
            'is_active' => true, 'message' => '定期メンテナンス', 'maintenance_start_at' => $start,
        ]);

        $this->travelTo($start->copy()->subHours(24)->subSecond());
        $this->getJson(self::PUBLIC_URL)->assertOk()->assertExactJson([
            'top_visible' => true, 'header_visible' => false, 'message' => '定期メンテナンス',
        ]);

        $this->travel(1)->second();
        $this->getJson(self::PUBLIC_URL)->assertOk()->assertExactJson([
            'top_visible' => true, 'header_visible' => true, 'message' => '定期メンテナンス',
        ]);
    }

    #[Test]
    public function 日本時間で開始日時を登録し再編集して非公開にできる(): void
    {
        $data = ['message' => '公開中', 'is_active' => true, 'maintenance_start_at' => '2030-02-01T03:15'];
        $this->actingAs($this->adminUser)->putJson(self::ADMIN_URL, $data)->assertOk();
        $this->assertDatabaseHas('site_announcements', [
            'id' => 1,
            'maintenance_start_at' => Carbon::parse('2030-01-31 18:15:00', 'UTC')
                ->setTimezone(config('app.timezone'))->toDateTimeString(),
        ]);
        $this->getJson(self::ADMIN_URL)->assertOk()->assertExactJson($data);

        $draft = ['message' => '非公開の文面', 'is_active' => false, 'maintenance_start_at' => null];
        $this->putJson(self::ADMIN_URL, $draft)->assertOk();
        $this->assertDatabaseCount('site_announcements', 1);
        $this->getJson(self::ADMIN_URL)->assertOk()->assertExactJson($draft);
        $this->getJson(self::PUBLIC_URL)->assertOk()->assertExactJson([
            'top_visible' => false, 'header_visible' => false, 'message' => null,
        ]);
    }

    public static function invalidStartTimes(): array
    {
        return [['日時なし', null], ['形式不正', '2030/02/01 03:15']];
    }

    #[Test]
    #[DataProvider('invalidStartTimes')]
    public function 開始日時が不正な告知は公開できない(string $message, ?string $start): void
    {
        $this->actingAs($this->adminUser)->putJson(self::ADMIN_URL, [
            'message' => $message, 'is_active' => true, 'maintenance_start_at' => $start,
        ])->assertUnprocessable()->assertJsonValidationErrors('maintenance_start_at');
        $this->assertDatabaseCount('site_announcements', 0);
    }

    #[Test]
    public function 一般ユーザーは非公開の文面を取得したり変更したりできない(): void
    {
        SiteAnnouncement::create(['message' => '下書き', 'is_active' => false]);
        $this->actingAs($this->normalUser)->getJson(self::ADMIN_URL)->assertForbidden();
        $this->putJson(self::ADMIN_URL, [
            'message' => '変更', 'is_active' => false, 'maintenance_start_at' => null,
        ])->assertForbidden();
        $this->assertDatabaseHas('site_announcements', ['message' => '下書き']);
    }
}
