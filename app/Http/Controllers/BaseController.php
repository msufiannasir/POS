<?php
namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Config;
use DB;
use \Nwidart\Modules\Facades\Module;

class BaseController extends Controller
{

    // Which warehouse a create form should pre-select. Prefers the one configured in
    // Settings, but only when the user actually has access to it; otherwise the first
    // warehouse they can reach. Returns '' when they have none.
    //
    // $warehouses must already be scoped to the user (is_all_warehouses / UserWarehouse).
    protected function default_warehouse($warehouses)
    {
        if ($warehouses->isEmpty()) {
            return '';
        }

        $settings = Setting::where('deleted_at', '=', null)->first();

        if ($settings && $settings->warehouse_id && $warehouses->contains('id', $settings->warehouse_id)) {
            return $settings->warehouse_id;
        }

        return $warehouses->first()->id;
    }

    public function sendResponse($result,$msg){
        $response=[
            'success'=>true,
            'message'=>$msg,
        ];
        if(!empty($result)){
            $response['data']=$result;
        }
        return response()->json($response, 200);
    }

    public function sendError($error_msg, $error=null){
        $response=[
            'success'=>false,
            'message'=>$error_msg,
        ];
        if(isset($error)){
            $response['errors']= $error;
        }

        return response()->json($response, 400);
    }

    //    Set cookie
    public function setCookie($cookie_name, $cookie_value)
    {
        $domain = ($_SERVER['SERVER_NAME'] != 'localhost') ? $_SERVER['SERVER_NAME'] : '.'.$_SERVER['SERVER_NAME'];
        $this->destroyCookie($cookie_name);
        setcookie($cookie_name, $cookie_value, time() + 2147483647, '/', $domain); 
    }

    // Get cookie
    public function getCookie($cookie_name)
    {
        if (isset($_COOKIE[$cookie_name])) {
            return $_COOKIE[$cookie_name];
        } else {
            return false;
        }
    }
    // Has cookie
    public function hasCookie($cookie_name)
    {
        if (isset($_COOKIE[$cookie_name])) {
            return true;
        } else {
            return false;
        }
    }

    // Destroy cookie
    public function destroyCookie($cookie_name)
    {
        $domain = ($_SERVER['SERVER_NAME'] != 'localhost') ? $_SERVER['SERVER_NAME'] : '.'.$_SERVER['SERVER_NAME'];
        if (isset($_COOKIE[$cookie_name])) {
            unset($_COOKIE[$cookie_name]);
            setcookie($cookie_name, '', time() - 2147483647, '/',  $domain);

        }
    }

    // Clear cookie
    public function clearCookie()
    {
        $domain = ($_SERVER['SERVER_NAME'] != 'localhost') ? $_SERVER['SERVER_NAME'] : '.'.$_SERVER['SERVER_NAME'];
        if (isset($_COOKIE['Stocky_token'])) {
            unset($_COOKIE['Stocky_token']);
            setcookie('Stocky_token', '', time() - 2147483647, '/', $domain); // empty value and old timestamp
        }
    }

    // Set config mail
    public function Set_config_mail()
    {

        $server = DB::table('servers')->where('deleted_at', '=', null)->first();
        $settings = DB::table('settings')->tenant()->where('deleted_at', '=', null)->first();
        if ($server && $settings) //checking if table is not empty
        {
            $config = array(
                'driver' => $server->mail_mailer,
                'host' => $server->host,
                'port' => $server->port,
                'from' => array('address' => $settings->email, 'name' => $server->sender_name),
                'encryption' => $server->encryption,
                'username' => $server->username,
                'password' => $server->password,
                'sendmail' => '/usr/sbin/sendmail -bs',
                'pretend' => false,
                'stream' => [
                    'ssl' => [
                        'allow_self_signed' => true,
                        'verify_peer' => false,
                        'verify_peer_name' => false,
                    ],
                ],
            );
            Config::set('mail', $config);
        }
    }

    public static function get_Module_Info()
    {
        $allModules = Module::all();
        $allEnabledModules = Module::allEnabled();

        $ModulesInstalled = [];
        $ModulesEnabled = [];

        foreach($allModules as $key => $modules_name){
            $ModulesInstalled[] = $key;
        }

        foreach($allEnabledModules as $key => $modules_name){
            $ModulesEnabled[] = $key;
        }

        return [
            'ModulesInstalled' => $ModulesInstalled, 
            'ModulesEnabled' => $ModulesEnabled, 
        ];
    }



}
