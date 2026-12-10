<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Workspace
{
    public static function reporterNames(): array
    {
        return DB::table('preferences')->where('key', 'like', 'reporter_name:%')->pluck('value', 'key')
            ->mapWithKeys(fn ($value, $key) => [Str::after($key, 'reporter_name:') => json_decode($value, true)])->all();
    }

    public static function rememberReporterName(string $id, string $name): void
    {
        if ($id === '') {
            return;
        }
        self::put('reporter_name:'.$id, trim($name));
        app()->forgetInstance('product-desk.reporter-names');
    }

    public static function image(UploadedFile $image): array
    {
        return self::images([$image])[0];
    }

    public static function images(array $images): array
    {
        $rows = $references = [];
        foreach ($images as $image) {
            validator(['image' => $image], ['image' => ['required', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:10240']])->validate();
            $id = (string) Str::uuid();
            $name = Str::limit($image->getClientOriginalName(), 255, '');
            $rows[] = ['id' => $id, 'name' => $name, 'mime' => $image->getMimeType(), 'content' => $image->getContent(), 'created_at' => now()];
            $label = str_replace(['\\', '[', ']', "\n", "\r"], ['\\\\', '\\[', '\\]', '', ''], $name);
            $references[] = ['markdown' => '!['.$label.']('.route('media.image', $id, false).')', 'url' => route('media.image', $id, false), 'name' => $name];
        }
        if ($rows) {
            DB::table('draft_images')->insert($rows);
        }

        return $references;
    }

    public static function preference(string $key, mixed $default = null): mixed
    {
        $value = DB::table('preferences')->where('key', $key)->value('value');

        return $value === null ? $default : json_decode($value, true);
    }

    public static function put(string $key, mixed $value): void
    {
        DB::table('preferences')->upsert([['key' => $key, 'value' => json_encode($value)]], ['key'], ['value']);
    }

    public static function record(string $action, string $subject, string $result, array $evidence = [], ?string $eventKey = null, ?string $actor = null): void
    {
        $row = [
            'actor' => $actor ?? auth()->user()?->email ?? (request()->is('local-agent/*') ? User::query()->value('email') : null) ?? 'Local scheduler', 'action' => $action,
            'subject' => $subject, 'result' => $result, 'evidence' => json_encode($evidence), 'created_at' => now(), 'event_key' => $eventKey,
        ];
        if ($eventKey === null) {
            DB::table('action_events')->insert($row);
        } else {
            DB::table('action_events')->insertOrIgnore($row);
        }
    }
}
