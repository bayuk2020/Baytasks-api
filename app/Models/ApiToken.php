<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiToken extends Model
{
    public const OWNERS = ['han', 'yurneth', 'clover', 'ernan', 'yutia', 'rinne', 'rihwa', 'edith'];

    protected $hidden = ['token_hash'];

    protected $casts = ['scope' => 'array', 'expires_at' => 'datetime'];

    public static function permissions(string $owner): array
    {
        if ($owner === 'bayu') {
            return ['dashboard', 'tasks:read', 'approval'];
        }
        if (! in_array($owner, self::OWNERS, true)) {
            return [];
        }
        if ($owner === 'edith') {
            return ['tasks:read', 'tasks:comment'];
        }

        return ['tasks:read', 'tasks:write', ...match ($owner) {
            'han' => ['tasks:create', 'tasks:assign', 'finance:read', 'admin', 'tasks:verify'],
            'rinne' => ['tasks:verify'],
            'rihwa' => ['finance:read'],
            default => [],
        }];
    }

    public function demand(string $permission): void
    {
        abort_unless(in_array($permission, self::permissions($this->owner), true)
            && in_array($permission, $this->scope ?? [], true), 403);
    }
}
