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
        $base = ['dashboard', 'tasks:read', 'tasks:write', 'tasks:comment', 'modules:read'];

        return [...$base, ...match ($owner) {
            'han' => ['tasks:create', 'tasks:assign', 'finance:read', 'finance:write', 'admin', 'tasks:verify'],
            'yurneth' => ['tasks:create', 'tasks:assign', 'finance:read', 'finance:write', 'admin', 'tasks:verify'],
            'edith' => ['tasks:create', 'tasks:assign', 'finance:read', 'finance:write', 'admin', 'tasks:verify'],
            'rinne' => ['tasks:verify'],
            'rihwa' => ['finance:read', 'finance:write'],
            default => [],
        }];
    }

    public function demand(string $permission): void
    {
        abort_unless(in_array($permission, self::permissions($this->owner), true)
            && in_array($permission, $this->scope ?? [], true), 403);
    }
}
