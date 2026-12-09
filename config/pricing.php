<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cost-from-price shops
    |--------------------------------------------------------------------------
    |
    | Shops (by COMPANY NAME, case-insensitive) where saving a non-service
    | product that has NO purchase cost (cost blank or 0) but a positive sale
    | price should automatically use the sale price as the cost.
    |
    | Matched by NAME — not id — because company ids differ between the local
    | and live databases (e.g. live id 21 is "Clothing Store", local id 21 is
    | "elite"), so an id list silently enabled the wrong shop.
    |
    */
    'cost_from_price_companies' => ['elite', 'pharmaceuticals', 'TS oil Trader'],

];
