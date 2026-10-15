<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Http\Request;


class Payment_gateway_SettingsController extends Controller
{

    //-------------- Get Payment Gateway ---------------\\

    public function Get_payment_gateway(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'payment_gateway', Setting::class);
        // Not config:cache — its non-atomic write let concurrent requests boot on a half-written
        // config → default APP_KEY/DB → intermittent 500s. config:clear alone is safe.
        Artisan::call('config:clear');

        $item['stripe_key'] = config('sms.stripe.key');
        $item['stripe_secret'] = '';
        $item['deleted'] = false;

        return response()->json(['gateway' => $item], 200);
    }

      //-------------- Update  Payment Gateway ---------------\\

      public function Update_payment_gateway(Request $request)
      {
          $this->authorizeForUser($request->user('api'), 'payment_gateway', Setting::class);

          if($request['deleted'] == 'true'){
            $this->setEnvironmentValue([
                'STRIPE_KEY' => '',
                'STRIPE_SECRET' => '',
            ]);

        }else{
            // SECURITY: strip CR/LF and quotes so a crafted value cannot inject
            // extra .env lines (e.g. overwrite APP_KEY/DB_*).
            $stripe_key    = $this->cleanEnvValue($request['stripe_key']);
            $stripe_secret = $this->cleanEnvValue($request['stripe_secret']);
            $this->setEnvironmentValue([
                'STRIPE_KEY' => $request['stripe_key'] !== null?'"' . $stripe_key . '"':'',
                'STRIPE_SECRET' => $request['stripe_secret'] !== null?'"' . $stripe_secret . '"':'"' . config('sms.stripe.secret') . '"',
            ]);
        }

            // Not config:cache — its non-atomic write let concurrent requests boot on a half-written
            // config → default APP_KEY/DB → intermittent 500s. config:clear alone is safe.
            Artisan::call('config:clear');

        return response()->json(['success' => true]);

      }

   
    //-------------- Sanitize a value destined for .env ---------------\\

    private function cleanEnvValue($value)
    {
        return str_replace(["\r", "\n", '"'], '', (string) $value);
    }

    //-------------- Set Environment Value ---------------\\

    public function setEnvironmentValue(array $values)
    {
        $envFile = app()->environmentFilePath();
        $str = file_get_contents($envFile);
        $str .= "\r\n";
        if (count($values) > 0) {
            foreach ($values as $envKey => $envValue) {
                // Backstop: never allow a newline into the .env stream.
                $envValue = str_replace(["\r", "\n"], '', $envValue);

                $keyPosition = strpos($str, "$envKey=");
                $endOfLinePosition = strpos($str, "\n", $keyPosition);
                $oldLine = substr($str, $keyPosition, $endOfLinePosition - $keyPosition);
    
                if (is_bool($keyPosition) && $keyPosition === false) {
                    // variable doesnot exist
                    $str .= "$envKey=$envValue";
                    $str .= "\r\n";
                } else {
                    // variable exist                    
                    $str = str_replace($oldLine, "$envKey=$envValue", $str);
                }            
            }
        }
    
        $str = substr($str, 0, -1);
        if (!file_put_contents($envFile, $str)) {
            return false;
        }
    
        app()->loadEnvironmentFrom($envFile);    
    
        return true;
    }

}
