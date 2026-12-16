<?php

namespace Inly\CoreWeb\StaffSignIn;

use Illuminate\Console\Command;

class PruneStaffAccountsCommand extends Command
{
    protected $signature = 'core-web:prune-staff-accounts';

    protected $description = 'Delete the CP accounts staff sign-in made that nobody has signed into lately';

    public function handle(StaffAccounts $accounts): int
    {
        $this->info(__('core-web::staff.pruned', ['count' => $accounts->prune()]));

        return self::SUCCESS;
    }
}
