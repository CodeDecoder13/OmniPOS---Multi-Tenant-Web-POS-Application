<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\SociaMart\LinkSociaMartStore;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SociaMartLinkStore extends Command
{
    protected $signature = 'sociamart:link-store {slug : store slug} {--online-branch= : branch id or exact name sold online} {--disable : switch the sync off}';

    protected $description = 'Switch a store\'s SociaMart sync on or off and set its online branch';

    public function handle(LinkSociaMartStore $link): int
    {
        $tenant = Tenant::where('slug', $this->argument('slug'))->first();
        if (! $tenant) {
            $this->error('No store with that slug.');

            return self::FAILURE;
        }

        try {
            $row = $link->handle($tenant, $this->option('online-branch'), ! $this->option('disable'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('%s: sync %s, online branch %s.', $tenant->slug, $row->sync_enabled ? 'on' : 'off', $row->online_branch_id ?: 'not set'));

        return self::SUCCESS;
    }
}
