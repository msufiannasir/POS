<?php



namespace App\Console\Commands;

use Illuminate\Console\Command;
use Carbon\Carbon;



class DatabaseBackUp extends Command

{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */

    protected $signature = 'database:backup';



    /**
     * The console command description.
     *
     * @var string
     */

    protected $description = 'Command description';



    /**
     * Create a new command instance.
     *
     * @return void
     */

    public function __construct()

    {
        parent::__construct();
    }



    /**
     * Execute the console command.
     *
     * @return int
     */

    public function handle()
    {
        foreach (glob(storage_path().'/app/public/backup/*') as $filename) {
			$path = storage_path().'/app/public/backup/'.basename($filename);
            @unlink($path);
        } 

        // Read via config() (not env()) so backups still work once the app
        // config is cached in production — env() returns null when cached.
        $conn      = config('database.default');
        $db_pass   = config("database.connections.$conn.password");
        $db_user   = config("database.connections.$conn.username");
        $db_host   = config("database.connections.$conn.host");
        $db_name   = config("database.connections.$conn.database");
        $dump_path = config('database.dump_path', 'mysqldump');

        $filename = "backup-" . Carbon::now()->format('Y-m-d') . ".sql";
        if($db_pass !='') {
            $command = "".$dump_path." --user=" . $db_user . " --password='$db_pass'" ." --host=" . $db_host . " " . $db_name . "  > " . storage_path() . "/app/public/backup/" . $filename;
        }else{
            $command = "".$dump_path." --user=" . $db_user . " --password=$db_pass" ." --host=" . $db_host . " " . $db_name . "  > " . storage_path() . "/app/public/backup/" . $filename;

        }
        $returnVar = NULL;
        $output = NULL;
        exec($command, $output, $returnVar);
    }

}