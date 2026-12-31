<?php

namespace App\Services;

use App\Exceptions\AiRequestInProgressException;
use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;

class AiExecutionLockService
{
    private const TTL_SECONDS = 120;

    public function __construct(private readonly string $store = 'redis') {}

    public function run(string $key, Closure $callback): mixed
    {
        $store = Cache::store($this->store)->getStore();

        if (! $store instanceof LockProvider) {
            throw new \RuntimeException("The cache store '{$this->store}' does not support locking.");
        }

        $lock = $store->lock($key, self::TTL_SECONDS);

        if (! $lock->get()) {
            throw new AiRequestInProgressException('already_processing');
        }
        try {
            // AIの応答後、保存前に所有権を確認してDB書き込みの時間を確保する。
            // 期限切れや別リクエストへの交代後に古い結果を書き込まない。
            return $callback(static function () use ($lock): void {
                if (! $lock instanceof Lock || ! $lock->refresh(30)) {
                    throw new AiRequestInProgressException('ttl_exceeded');
                }
            });
        } finally {
            $lock->release();
        }
    }

    public function isProcessing(string $key): bool
    {
        $store = Cache::store($this->store)->getStore();

        if (! $store instanceof LockProvider) {
            throw new \RuntimeException("The cache store '{$this->store}' does not support locking.");
        }

        $lock = $store->lock($key, self::TTL_SECONDS);

        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }

    public function keyForAiQuestion(int $userId, string $examCode, string $questionCode): string
    {
        return "ai_question_processing:{$userId}:{$examCode}_{$questionCode}";
    }

    public function keyForAnswer(int $userId, string $examCode): string
    {
        return "ai_answer_processing:{$userId}:{$examCode}";
    }
}
