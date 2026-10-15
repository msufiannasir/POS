<?php
namespace App\utils;

use App\Models\Currency;
use App\Models\Role;
use App\Models\Setting;
use Illuminate\Support\Facades\Auth;

class helpers
{

    //  Helper Multiple Filter
    public function filter($model, $columns, $param, $request)
    {
        // Loop through the fields checking if they've been input, if they have add
        //  them to the query.
        $fields = [];
        for ($key = 0; $key < count($columns); $key++) {
            $fields[$key]['param'] = $param[$key];
            $fields[$key]['value'] = $columns[$key];
        }

        foreach ($fields as $field) {
            $model->where(function ($query) use ($request, $field, $model) {
                return $model->when($request->filled($field['value']),
                    function ($query) use ($request, $model, $field) {
                        $field['param'] = 'like' ?
                        $model->where($field['value'], 'like', "{$request[$field['value']]}")
                        : $model->where($field['value'], $request[$field['value']]);
                    });
            });
        }

        // Finally return the model
        return $model;
    }

    //  Check If Hass Permission Show All records
    public function Show_Records($model)
    {
        $Role = Auth::user()->roles()->first();
        $ShowRecord = Role::findOrFail($Role->id)->inRole('record_view');

        if (!$ShowRecord) {
            return $model->where('user_id', '=', Auth::user()->id);
        }
        return $model;
    }

    // Get Currency
    public function Get_Currency()
    {
        $settings = Setting::with('Currency')->where('deleted_at', '=', null)->first();

        if ($settings && $settings->currency_id) {
            if (Currency::where('id', $settings->currency_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $symbol = $settings['Currency']->symbol;
            } else {
                $symbol = '';
            }
        } else {
            $symbol = '';
        }
        return $symbol;
    }

    // Get Currency COde
    public function Get_Currency_Code()
    {
        $settings = Setting::with('Currency')->where('deleted_at', '=', null)->first();

        if ($settings && $settings->currency_id) {
            if (Currency::where('id', $settings->currency_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $code = $settings['Currency']->code;
            } else {
                $code = 'usd';
            }
        } else {
            $code = 'usd';
        }
        return $code;
    }

    // Convert Number to Words
    public function numberToWords($number)
    {
        $number = number_format($number, 2, '.', '');
        $split_number = explode('.', $number);
        $whole_number = $split_number[0];
        $decimal_number = isset($split_number[1]) ? $split_number[1] : '00';

        if ($whole_number == 0) {
            return 'Zero Rupees Only';
        }

        $words = $this->convertNumberToWords($whole_number);
        
        if ($decimal_number > 0) {
            return ucfirst($words) . ' Rupees and ' . $this->convertNumberToWords($decimal_number) . ' Paisa Only';
        } else {
            return ucfirst($words) . ' Rupees Only';
        }
    }

    private function convertNumberToWords($number)
    {
        $ones = array(
            0 => '', 1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five',
            6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten',
            11 => 'eleven', 12 => 'twelve', 13 => 'thirteen', 14 => 'fourteen',
            15 => 'fifteen', 16 => 'sixteen', 17 => 'seventeen', 18 => 'eighteen',
            19 => 'nineteen'
        );
        $tens = array(
            0 => '', 2 => 'twenty', 3 => 'thirty', 4 => 'forty', 5 => 'fifty',
            6 => 'sixty', 7 => 'seventy', 8 => 'eighty', 9 => 'ninety'
        );

        if ($number < 20) {
            return $ones[$number];
        } elseif ($number < 100) {
            return $tens[intval($number / 10)] . (($number % 10 != 0) ? ' ' . $ones[$number % 10] : '');
        } elseif ($number < 1000) {
            return $ones[intval($number / 100)] . ' hundred' . (($number % 100 != 0) ? ' ' . $this->convertNumberToWords($number % 100) : '');
        } elseif ($number < 100000) {
            return $this->convertNumberToWords(intval($number / 1000)) . ' thousand' . (($number % 1000 != 0) ? ' ' . $this->convertNumberToWords($number % 1000) : '');
        } elseif ($number < 10000000) {
            return $this->convertNumberToWords(intval($number / 100000)) . ' lakh' . (($number % 100000 != 0) ? ' ' . $this->convertNumberToWords($number % 100000) : '');
        } else {
            return $this->convertNumberToWords(intval($number / 10000000)) . ' crore' . (($number % 10000000 != 0) ? ' ' . $this->convertNumberToWords($number % 10000000) : '');
        }
    }

}
