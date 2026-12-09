<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\Setting;
use App\Models\PosSetting;
use App\Models\Client;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\UserWarehouse;
use App\Models\sms_gateway;
use File;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Http\Request;
use Intervention\Image\ImageManagerStatic as Image;
use Illuminate\Support\Facades\Config;

class SettingsController extends Controller
{


    //-------------- Update  Settings ---------------\\

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Setting::class);

        $setting = Setting::findOrFail($id);
        $currentAvatar = $setting->logo;
        if ($request->logo != $currentAvatar) {

            $image = $request->file('logo');
            abort_unless($image->isValid() && in_array(strtolower($image->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true), 422, 'Invalid image file.');
            $path = public_path() . '/images';
            $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());

            $image_resize = Image::make($image->getRealPath());
            $image_resize->resize(80, 80);
            $image_resize->save(public_path('/images/' . $filename));

            $userPhoto = $path . '/' . $currentAvatar;
            if (file_exists($userPhoto)) {
                if ($setting->logo != 'logo-default.png') {
                    @unlink($userPhoto);
                }
            }
        } else {
            $filename = $currentAvatar;
        }
        if ($request['currency'] != 'null') {
            $currency = $request['currency'];
        } else {
            $currency = null;
        }

        if ($request['client'] != 'null') {
            $client = $request['client'];
        } else {
            $client = null;
        }

        if ($request['warehouse'] != 'null') {
            $warehouse = $request['warehouse'];
        } else {
            $warehouse = null;
        }

        if ($request['sms_gateway'] != 'null') {
            $sms_gateway = $request['sms_gateway'];
        } else {
            $sms_gateway = null;
        }

        if ($request['default_language'] != 'null') {
            $default_language = $request['default_language'];
        } else {
            $default_language = 'en';
        }

        if($request['is_invoice_footer'] == '1' || $request['is_invoice_footer'] == 'true'){
            $is_invoice_footer = 1;
        }else{
            $is_invoice_footer = 0;
        }

        if($request['quotation_with_stock'] == '1' || $request['quotation_with_stock'] == 'true'){
            $quotation_with_stock = 1;
        }else{
            $quotation_with_stock = 0;
        }

        if($request['show_language'] == '1' || $request['show_language'] == 'true'){
            $show_language = 1;
        }else{
            $show_language = 0;
        }

        Setting::whereId($id)->update([
            'currency_id' => $currency,
            'client_id' => $client,
            'warehouse_id' => $warehouse,
            'email' => $request['email'],
            'default_language' =>  $default_language,
            'CompanyName' => $request['CompanyName'],
            'CompanyPhone' => $request['CompanyPhone'],
            'CompanyAdress' => $request['CompanyAdress'],
            'footer' => $request['footer'],
            'developed_by' => $request['developed_by'],
            'is_invoice_footer' => $is_invoice_footer,
            'quotation_with_stock' => $quotation_with_stock,
            'show_language' => $show_language,
            'invoice_footer' => $request['invoice_footer'],
            'sms_gateway' => $sms_gateway,
            'logo' => $filename,
        ]);

        $this->setEnvironmentValue([
            'APP_TIMEZONE' => $request['timezone'] !== null?'"' . $request['timezone'] . '"':'"UTC"',
        ]);

        // config:clear invalidates any stale cache so the new .env/settings take effect on the
        // next boot. config:cache was removed on purpose: it rebuilt bootstrap/cache/config.php
        // then was immediately cleared (pointless), and its NON-ATOMIC write let a concurrent
        // request (e.g. the ~1s /api/sync/status + /api/ping polls) boot on a half-written
        // config → framework defaults (APP_ENV=production, empty APP_KEY, DB user "forge") →
        // intermittent 500s. Clearing alone is safe and achieves the same net result.
        Artisan::call('config:clear');

        return response()->json(['success' => true]);
    }


     //-------------- Get Pos Settings ---------------\\

     public function get_pos_Settings(Request $request)
     {
         $this->authorizeForUser($request->user('api'), 'pos_settings', Setting::class);
 
         // Seeds the row from the defaults if it is missing, so the screen always
         // has an id to save back to.
         $PosSetting = PosSetting::currentOrCreate();

         return response()->json([
             'pos_settings' => $PosSetting
            ], 200);
    
    }


    //-------------- Update Pos settings ---------------\\

    public function update_pos_settings(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'pos_settings', Setting::class);

        request()->validate([
            'note_customer' => 'required',
        ]);

        if($request['is_printable'] == '1' || $request['is_printable'] == 'true'){
            $is_printable = 1;
        }else{
            $is_printable = 0;
        }

        if($request['show_Warehouse'] == '1' || $request['show_Warehouse'] == 'true'){
            $show_Warehouse = 1;
        }else{
            $show_Warehouse = 0;
        }

        // Pay-by-QR: master toggle coerced to 0/1; the chosen default method is clamped to
        // the known set so the POS always has a valid method to show.
        $payqr_enabled = ($request['payqr_enabled'] == '1' || $request['payqr_enabled'] == 'true') ? 1 : 0;
        $payqr_default = in_array($request['payqr_default_method'], ['easypaisa','jazzcash','bank','raast'])
            ? $request['payqr_default_method'] : 'easypaisa';

        // findOrFail, not whereId()->update(): a missing row matched nothing and
        // still reported success, silently dropping the cashier's changes.
        $posSetting = PosSetting::findOrFail($id);

        $update = [
            'note_customer'  => $request['note_customer'],
            'show_note'      => $request['show_note'],
            'show_barcode'   => $request['show_barcode'],
            'show_discount'  => $request['show_discount'],
            'show_customer'  => $request['show_customer'],
            'show_email'     => $request['show_email'],
            'show_phone'     => $request['show_phone'],
            'show_address'   => $request['show_address'],
            'products_per_page'   => $request['products_per_page'],
            // Allow Negative Stock / Sales — sell past available stock (stock may go negative).
            'allow_negative_stock' => ($request['allow_negative_stock'] == '1' || $request['allow_negative_stock'] == 'true') ? 1 : 0,
            'is_printable'   => $is_printable,
            'show_Warehouse' => $show_Warehouse,
            'invoice_paper_size' => in_array($request['invoice_paper_size'], ['A4','80mm','58mm']) ? $request['invoice_paper_size'] : 'A4',
            'print_font_size'    => in_array($request['print_font_size'], ['small','normal','large']) ? $request['print_font_size'] : 'normal',
            'payqr_enabled'        => $payqr_enabled,
            'payqr_easypaisa'      => $request['payqr_easypaisa'] ?: null,
            'payqr_jazzcash'       => $request['payqr_jazzcash'] ?: null,
            'payqr_bank'           => $request['payqr_bank'] ?: null,
            'payqr_raast'          => $request['payqr_raast'] ?: null,
            'payqr_default_method' => $payqr_default,
            // FBR Invoice section (display-only): toggle + reg number + verify text + show flags.
            'fbr_enabled'      => ($request['fbr_enabled'] == '1' || $request['fbr_enabled'] == 'true') ? 1 : 0,
            'fbr_reg_number'   => $request['fbr_reg_number'] ?: null,
            'fbr_verify_text'  => $request['fbr_verify_text'] ?: null,
            'fbr_show_qr'      => ($request['fbr_show_qr'] == '1' || $request['fbr_show_qr'] == 'true') ? 1 : 0,
            'fbr_show_barcode' => ($request['fbr_show_barcode'] == '1' || $request['fbr_show_barcode'] == 'true') ? 1 : 0,
            // FBR Digital Invoicing (real-time) connection settings — Stage 1 (config only).
            'fbr_di_enabled'     => ($request['fbr_di_enabled'] == '1' || $request['fbr_di_enabled'] == 'true') ? 1 : 0,
            'fbr_di_environment' => in_array($request['fbr_di_environment'], ['sandbox', 'production']) ? $request['fbr_di_environment'] : 'sandbox',
            'fbr_di_token'       => $request['fbr_di_token'] ?: null,
            'fbr_di_seller_ntn'  => $request['fbr_di_seller_ntn'] ?: null,
            'fbr_di_seller_strn' => $request['fbr_di_seller_strn'] ?: null,
            'fbr_di_pos_id'      => $request['fbr_di_pos_id'] ?: null,
            'fbr_di_default_tax_rate' => is_numeric($request['fbr_di_default_tax_rate']) ? $request['fbr_di_default_tax_rate'] : 0,
        ];

        // Pay-by-QR images: each method may carry a freshly-uploaded QR image (base64 data
        // URL in payqr_<m>_img_data) or a clear flag (payqr_<m>_img_clear). When neither is
        // sent, the existing saved image is left untouched. The shop uploads its OWN QR (from
        // its wallet app) so the POS shows that instead of a system-generated QR.
        foreach (['easypaisa', 'jazzcash', 'bank', 'raast'] as $m) {
            $col   = 'payqr_' . $m . '_img';
            $data  = $request['payqr_' . $m . '_img_data'] ?? null;
            $clear = ($request['payqr_' . $m . '_img_clear'] ?? null);
            $clear = ($clear === '1' || $clear === 'true' || $clear === true);

            if ($clear) {
                $this->deletePayqrImage($posSetting->{$col});
                $update[$col] = null;
            } elseif (is_string($data) && strpos($data, 'data:image') === 0) {
                $filename = \App\Support\Tenant::assetName('payqr_' . $m . '.png');
                try {
                    $img = Image::make($data);
                    // Cap the longest side so a phone screenshot doesn't bloat the file; a QR
                    // stays perfectly scannable at 600px. Never upsize a small QR.
                    $img->resize(600, 600, function ($c) { $c->aspectRatio(); $c->upsize(); });
                    $img->save(public_path('/images/' . $filename));
                } catch (\Exception $e) {
                    abort(422, 'Could not read the uploaded QR image.');
                }
                $this->deletePayqrImage($posSetting->{$col});   // drop the previous one
                $update[$col] = $filename;
            }
        }

        $posSetting->update($update);

        return response()->json(['success' => true]);

    }

    //-------------- Remove a stored Pay-by-QR image (best effort) ---------------\\
    private function deletePayqrImage($filename)
    {
        if (!$filename) {
            return;
        }
        // basename() guards against any stray path separators ever reaching unlink.
        $path = public_path('/images/' . basename($filename));
        if (is_file($path)) {
            @unlink($path);
        }
    }


    //-------------- Get All Settings ---------------\\

    public function getSettings(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Setting::class);

        $settings = Setting::where('deleted_at', '=', null)->first();
        if ($settings) {
            if ($settings->currency_id) {
                if (Currency::where('id', $settings->currency_id)->where('deleted_at', '=', null)->first()) {
                    $item['currency_id'] = $settings->currency_id;
                } else {
                    $item['currency_id'] = '';
                }
            } else {
                $item['currency_id'] = '';
            }

            if ($settings->client_id) {
                if (Client::where('id', $settings->client_id)->where('deleted_at', '=', null)->first()) {
                    $item['client_id'] = $settings->client_id;
                } else {
                    $item['client_id'] = '';
                }
            } else {
                $item['client_id'] = '';
            }

            if ($settings->warehouse_id) {
                if (Warehouse::where('id', $settings->warehouse_id)->where('deleted_at', '=', null)->first()) {
                    $item['warehouse_id'] = $settings->warehouse_id;
                } else {
                    $item['warehouse_id'] = '';
                }
            } else {
                $item['warehouse_id'] = '';
            }

            if ($settings->sms_gateway) {
                if (sms_gateway::where('id', $settings->sms_gateway)->where('deleted_at', '=', null)->first()) {
                    $item['sms_gateway'] = $settings->sms_gateway;
                } else {
                    $item['sms_gateway'] = '';
                }
            } else {
                $item['sms_gateway'] = '';
            }

            $item['id'] = $settings->id;
            $item['email'] = $settings->email;
            $item['CompanyName'] = $settings->CompanyName;
            $item['CompanyPhone'] = $settings->CompanyPhone;
            $item['CompanyAdress'] = $settings->CompanyAdress;
            $item['logo'] = $settings->logo;
            $item['footer'] = $settings->footer;
            $item['developed_by'] = $settings->developed_by;
            $item['default_language'] = $settings->default_language;
            $item['is_invoice_footer'] = $settings->is_invoice_footer;
            $item['invoice_footer'] = $settings->invoice_footer;
            $item['quotation_with_stock'] = $settings->quotation_with_stock;
            $item['show_language'] = $settings->show_language;
            $item['timezone'] = env('APP_TIMEZONE') == null?'UTC':env('APP_TIMEZONE');

            $zones_array = array();
            $timestamp = time();
            foreach(timezone_identifiers_list() as $key => $zone){
                date_default_timezone_set($zone);
                $zones_array[$key]['zone'] = $zone;
                $zones_array[$key]['diff_from_GMT'] = 'UTC/GMT ' . date('P', $timestamp);
                $zones_array[$key]['label'] = $zones_array[$key]['diff_from_GMT'] . ' - ' . $zones_array[$key]['zone'];
            }

            $Currencies = Currency::where('deleted_at', null)->get(['id', 'name']);
            $clients = client::where('deleted_at', '=', null)->get(['id', 'name']);
            $sms_gateway = sms_gateway::where('deleted_at', '=', null)->get(['id', 'title']);

            //get warehouses assigned to user
            $user_auth = auth()->user();
            if($user_auth->is_all_warehouses){
                $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
            }else{
                $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
                $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
            }

            return response()->json([
                'settings' => $item ,
                'currencies' => $Currencies,
                'clients' => $clients , 
                'warehouses' => $warehouses,
                'sms_gateway' => $sms_gateway,
                'zones_array' => $zones_array,
            ], 200);
        } else {
            return response()->json(['statut' => 'error'], 500);
        }
    }


    //-------------- Clear_Cache ---------------\\

    public function Clear_Cache(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Setting::class);
        Artisan::call('cache:clear');
        Artisan::call('view:clear');
        Artisan::call('route:clear');
    }

   
    //-------------- Set Environment Value ---------------\\

    public function setEnvironmentValue(array $values)
    {
        $envFile = app()->environmentFilePath();
        $str = file_get_contents($envFile);
        $str .= "\r\n";
        if (count($values) > 0) {
            foreach ($values as $envKey => $envValue) {
    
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
