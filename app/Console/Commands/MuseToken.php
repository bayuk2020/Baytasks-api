<?php

namespace App\Console\Commands;

use App\Models\ApiToken;
use Illuminate\Console\Command;

class MuseToken extends Command
{
    protected $signature = 'muse:token {action : create or revoke} {owner} {--days=30}';

    protected $description = 'Create or revoke tokens. Bayu dashboard tokens always expire after 30 minutes.';

    public function handle(): int
    {
        $owner = $this->argument('owner');
        if (! ApiToken::permissions($owner)) {
            $this->error('Unknown owner');

            return self::INVALID;
        }
        if ($this->argument('action') === 'revoke') {
            $count = ApiToken::where('owner', $owner)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->info("Revoked: $count");

            return self::SUCCESS;
        }
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
        if ($this->argument('action') !== 'create' || $days < 1 || $days > 365) {
            $this->error('Use create --days=1..365 or revoke');

            return self::INVALID;
        }
        $secret = 'muse_'.bin2hex(random_bytes(32));
        ApiToken::forceCreate([
            'owner' => $owner,
            'token_hash' => hash('sha256', $secret),
            'scope' => ApiToken::permissions($owner),
            'expires_at' => $owner === 'bayu' ? now()->addMinutes(30) : now()->addDays($days),
        ]);
        $this->line($secret);

        return self::SUCCESS;
    }
}
