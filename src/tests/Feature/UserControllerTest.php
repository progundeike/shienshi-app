<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class UserControllerTest extends FeatureTestCase
{
    private const TEST_IP = '192.0.2.16';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withServerVariables(['REMOTE_ADDR' => self::TEST_IP]);
        $this->clearAuthRateLimits();
    }

    protected function tearDown(): void
    {
        $this->clearAuthRateLimits();
        parent::tearDown();
    }

    private function clearAuthRateLimits(): void
    {
        RateLimiter::clear('register:'.self::TEST_IP);
        foreach ([$this->normalUser, $this->adminUser] as $user) {
            RateLimiter::clear(md5('login'.$user->username.'|'.self::TEST_IP));
            RateLimiter::clear('user:'.$user->id.'|'.self::TEST_IP);
        }
    }

    #[Test]
    public function 管理者がログインできる(): void
    {
        $response = $this->postJson('/api/login', [
            'username' => 'test_admin_user',
            'password' => 'adminPassword',
        ]);

        $response->assertStatus(200);
        $responseData = $response->json();
        $this->assertEquals('test_admin_user', $responseData['username']);
        $this->assertEquals(true, $responseData['isAdmin']);
    }

    #[Test]
    public function 一般ユーザーがログインできる(): void
    {
        $response = $this->postJson('/api/login', [
            'username' => 'test_normal_user',
            'password' => 'normalPassword',
        ]);
        $response->assertStatus(200);
        $responseData = $response->json();
        $this->assertEquals('test_normal_user', $responseData['username']);
        $this->assertEquals(false, $responseData['isAdmin']);
    }

    #[Test]
    public function ユーザー情報を取得できる(): void
    {
        $response = $this->actingAs($this->normalUser)->get('/api/user');
        $response->assertStatus(200);
        $responseData = $response->json();
        $this->assertEquals('test_normal_user', $responseData['username']);
        $this->assertEquals(false, $responseData['isAdmin']);
    }

    #[Test]
    public function ユーザー登録ができる(): void
    {
        $response = $this->postJson('/api/register', [
            'username' => 'new_user',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertStatus(201);
        $responseData = $response->json();
        $this->assertEquals('new_user', $responseData['username']);
        $this->assertEquals(false, $responseData['isAdmin']);
    }

    #[Test]
    public function パスワード再入力を誤るとユーザー登録ができない(): void
    {
        $response = $this->postJson('/api/register', [
            'username' => 'new_user2',
            'password' => 'password',
            'password_confirmation' => 'wrong_password',
        ]);

        $response->assertStatus(422);
    }

    #[Test]
    public function ユーザー削除ができる(): void
    {
        $this->normalUser->submittedExams()->create(['exam_code' => $this->testExamCode]);
        $this->createTestUserAnswers($this->adminUser);
        $this->adminUser->submittedExams()->create(['exam_code' => $this->testExamCode]);
        $this->adminUser->userAiDialogues()->create([
            'exam_code' => $this->testExamCode,
            'question_code' => '1_1_0',
            'user_question' => '別ユーザーの質問',
            'ai_answer' => '回答',
        ]);

        $response = $this->actingAs($this->normalUser)->deleteJson('/api/user', [
            'password' => 'normalPassword',
        ]);
        $response->assertStatus(200);
        $this->assertGuest('web');
        $this->assertDatabaseMissing('users', ['id' => $this->normalUser->id]);
        $this->assertDatabaseHas('users', ['id' => $this->adminUser->id]);
        foreach (['user_answers', 'submitted_exams', 'user_ai_dialogues'] as $table) {
            $this->assertDatabaseMissing($table, ['user_id' => $this->normalUser->id]);
            $this->assertDatabaseHas($table, ['user_id' => $this->adminUser->id]);
        }
    }

    #[Test]
    public function パブリックユーザーは削除できない(): void
    {
        /** @var User $publicUser */
        $publicUser = User::where('username', 'public_user')->first();

        $response = $this->actingAs($publicUser)->deleteJson('/api/user', [
            'password' => 'password',
        ]);
        $response->assertForbidden()->assertJsonPath('code', 'PUBLIC_USER_OPERATION_FORBIDDEN');
        $this->assertDatabaseHas('users', ['id' => $publicUser->id]);
    }

    #[Test]
    public function パブリックユーザーはパスワード変更できない(): void
    {
        /** @var User $publicUser */
        $publicUser = User::where('username', 'public_user')->first();

        $response = $this->actingAs($publicUser)->putJson('/api/user/password', [
            'current_password' => 'password',
            'new_password' => 'newPassword',
            'new_password_confirmation' => 'newPassword',
        ]);
        $response->assertForbidden()->assertJsonPath('code', 'PUBLIC_USER_OPERATION_FORBIDDEN');
        $this->assertTrue(Hash::check('password', $publicUser->refresh()->password));
    }

    #[Test]
    public function パスワード変更ができる(): void
    {
        $response = $this->actingAs($this->normalUser)->putJson('/api/user/password', [
            'current_password' => 'normalPassword',
            'new_password' => 'newPassword',
            'new_password_confirmation' => 'newPassword',

        ]);
        $response->assertStatus(200);

        $this->normalUser->refresh();

        $this->assertTrue(Hash::check('newPassword', $this->normalUser->password));
    }

    #[Test]
    public function 同じユーザー名とipでログインに5回失敗すると6回目は制限される(): void
    {
        $username = $this->normalUser->username;
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['username' => $username, 'password' => 'wrongPassword'])
                ->assertUnprocessable()->assertJsonValidationErrors('username');
        }

        $this->postJson('/api/login', ['username' => $username, 'password' => 'normalPassword'])
            ->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertGuest('web');
    }

    #[Test]
    public function 登録済みのユーザー名は使用できない(): void
    {
        $this->postJson('/api/register', [
            'username' => $this->normalUser->username,
            'password' => 'newPassword',
            'password_confirmation' => 'newPassword',
        ])->assertUnprocessable()->assertJsonValidationErrors('username');

        $this->assertGuest('web');
        $this->assertTrue(Hash::check('normalPassword', $this->normalUser->refresh()->password));
    }

    #[Test]
    public function 現在のパスワードを誤るとパスワードを変更できない(): void
    {
        $this->actingAs($this->normalUser)->putJson('/api/user/password', [
            'current_password' => 'wrongPassword',
            'new_password' => 'newPassword',
            'new_password_confirmation' => 'newPassword',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check('normalPassword', $this->normalUser->refresh()->password));
    }

    #[Test]
    public function パスワードを誤ると退会できず学習データが残る(): void
    {
        $this->normalUser->submittedExams()->create(['exam_code' => $this->testExamCode]);

        $this->actingAs($this->normalUser)->deleteJson('/api/user', ['password' => 'wrongPassword'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertAuthenticatedAs($this->normalUser, 'web');
        $this->assertDatabaseHas('users', ['id' => $this->normalUser->id]);
        $this->assertSame(3, $this->normalUser->userAnswers()->count());
        $this->assertSame(2, $this->normalUser->userAiDialogues()->count());
        $this->assertSame(1, $this->normalUser->submittedExams()->count());
    }
}
