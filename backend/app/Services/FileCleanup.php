<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FileCleanup
{
    public static function schedule(array $files): void
    {
        $ids = [];
        foreach ($files as $disk => $paths) {
            if ($paths) {
                $ids[] = DB::table('pending_file_deletions')->insertGetId([
                    'disk' => $disk, 'paths' => json_encode(array_values($paths)), 'created_at' => now(),
                ]);
            }
        }
        if ($ids) {
            DB::afterCommit(fn () => self::retry($ids));
        }
    }

    public static function retry(?array $ids = null): void
    {
        DB::table('pending_file_deletions')->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->orderBy('id')->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    try {
                        if (Storage::disk($row->disk)->delete(json_decode($row->paths, true, 512, JSON_THROW_ON_ERROR))) {
                            DB::table('pending_file_deletions')->where('id', $row->id)->delete();
                        }
                    } catch (\Throwable $error) {
                        // Keep the durable record for the scheduler to retry.
                        report($error);
                    }
                }
            });
    }
}
