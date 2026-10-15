<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Show a site's primary admin login (email) and, optionally, SET a known password — because
 * passwords are bcrypt and cannot be read back. Prints JSON on stdout (survives -q):
 *   php artisan site:admin 17                       # show the admin email
 *   php artisan site:admin 17 --set-password=secret # set a known password, then show it
 */
class SiteAdmin extends Command
{
    protected $signature = 'site:admin {company : Company id} {--set-password= : Set this known password on the admin}';
    protected $description = 'Show a site\'s admin login email (passwords are bcrypt; optionally set a known one).';

    public function handle(): int
    {
        $id = (int) $this->argument('company');

        $admin = User::where('company_id', $id)->where('is_super_admin', 0)
            ->orderByDesc('statut')->orderBy('id')->first();
        if (!$admin) {
            fwrite(STDERR, "No admin user found for company {$id}.\n");
            return self::FAILURE;
        }

        $out = [
            'id'        => $admin->id,
            'email'     => $admin->email,
            'username'  => $admin->username,
            'firstname' => $admin->firstname,
            'active'    => (int) $admin->statut,
        ];

        $pw = (string) $this->option('set-password');
        if ($pw !== '') {
            $admin->password = Hash::make($pw);
            $admin->save();
            $out['password_set'] = $pw;
        }

        fwrite(STDOUT, json_encode($out) . PHP_EOL);
        return self::SUCCESS;
    }
}
