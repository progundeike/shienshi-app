<?php

namespace Tests\Feature;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Feature\Support\FeatureTestCase;
use Tests\Feature\Support\UsesTemporaryStorage;

class ExamPdfTest extends FeatureTestCase
{
    use UsesTemporaryStorage;

    private const PATH = 'pdf/2099/2099_haru_1.pdf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTemporaryStorage();
        // 存在確認APIが直接参照するパスにアップロード先を合わせる。
        Storage::set('public', Storage::build(['driver' => 'local', 'root' => storage_path('app/public')]));
    }

    private function payload(UploadedFile $file): array
    {
        return [
            'year' => $this->testExamYear,
            'season' => $this->testExamSeason,
            'section' => $this->testExamSection,
            'file' => $file,
        ];
    }

    #[Test]
    public function 管理者が上限サイズのpdfを公開してから削除できる(): void
    {
        $this->getJson('/api/exam/2099-haru-1')->assertNotFound();
        $file = UploadedFile::fake()->create('exam.pdf', 4096, 'application/pdf');

        $this->actingAs($this->adminUser)->postJson('/api/admin/upload-pdf', $this->payload($file))
            ->assertCreated();
        Storage::disk('public')->assertExists(self::PATH);
        $this->getJson('/api/exam/2099-haru-1')->assertOk();

        $this->deleteJson('/api/admin/delete-pdf/2099-haru-1')->assertOk();
        Storage::disk('public')->assertMissing(self::PATH);
        $this->getJson('/api/exam/2099-haru-1')->assertNotFound();
    }

    #[Test]
    #[TestWith([false], '保存先がfalseを返す')]
    #[TestWith([true], '保存先が例外を投げる')]
    public function pdfを保存できなければエラーを記録して失敗を返す(bool $throws): void
    {
        $log = Log::spy();
        $disk = $this->createMock(FilesystemAdapter::class);
        $write = $disk->expects($this->once())->method('putFileAs');
        if ($throws) {
            $write->willThrowException(new RuntimeException('書き込み失敗'));
        } else {
            $write->willReturn(false);
        }
        Storage::set('public', $disk);

        $file = UploadedFile::fake()->create('exam.pdf', 100, 'application/pdf');
        $this->actingAs($this->adminUser)->postJson('/api/admin/upload-pdf', $this->payload($file))
            ->assertStatus(500)->assertExactJson(['error' => 'Failed to upload PDF']);
        $log->shouldHaveReceived('error')->once();
    }

    public static function invalidFiles(): array
    {
        return [
            '容量超過' => [4097, 'application/pdf'],
            '拡張子だけがpdf' => [100, 'text/plain'],
        ];
    }

    #[Test]
    #[DataProvider('invalidFiles')]
    public function 不正なファイルで既存のpdfを上書きできない(int $size, string $mime): void
    {
        Storage::disk('public')->put(self::PATH, '既存の問題');
        $file = UploadedFile::fake()->create('exam.pdf', $size, $mime);
        $this->actingAs($this->adminUser)->postJson('/api/admin/upload-pdf', $this->payload($file))
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame('既存の問題', Storage::disk('public')->get(self::PATH));
    }

    #[Test]
    public function 不正な試験番号ではpdfの確認も削除もできない(): void
    {
        $this->getJson('/api/exam/2099-haru-6')->assertUnprocessable();
        $this->actingAs($this->adminUser)->deleteJson('/api/admin/delete-pdf/2099-haru-6')
            ->assertUnprocessable();
    }

    #[Test]
    public function 一般ユーザーはpdfを上書きしたり削除したりできない(): void
    {
        Storage::disk('public')->put(self::PATH, '既存の問題');
        $file = UploadedFile::fake()->create('exam.pdf', 100, 'application/pdf');
        $this->actingAs($this->normalUser)->postJson('/api/admin/upload-pdf', $this->payload($file))
            ->assertForbidden();
        $this->deleteJson('/api/admin/delete-pdf/2099-haru-1')->assertForbidden();
        $this->assertSame('既存の問題', Storage::disk('public')->get(self::PATH));
    }
}
