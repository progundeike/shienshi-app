<?php

namespace Tests\Feature\Support;

use Illuminate\Support\Facades\File;

trait UsesTemporaryStorage
{
    protected function useTemporaryStorage(): void
    {
        $original = storage_path();
        $directory = sys_get_temp_dir().'/exam-tests-'.bin2hex(random_bytes(12));
        File::makeDirectory($directory, 0700);
        $this->app->useStoragePath($directory);

        $this->beforeApplicationDestroyed(function () use ($original, $directory): void {
            $this->app->useStoragePath($original);
            File::deleteDirectory($directory);
        });
    }
}
