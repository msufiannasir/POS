<!DOCTYPE html>
<html lang="en">
<head>
   <meta charset="utf-8">
   <title>Invoice {{ $sale['Ref'] }}</title>
   {{-- Branded invoice — mirrors the on-screen POS invoice (InvoicePOS.vue A4). dompdf-safe:
        a SOLID dark header (dompdf can't render CSS gradients) and table-based layout (no flexbox). --}}
   <style>
      * { font-family: DejaVu Sans, sans-serif; }
      body { margin: 0; color: #1a1a1a; font-size: 12px; }
      .wrap { padding: 0; }
      .hd { background: #fff; color: #000; border: 2px solid #000; }
      .hd td { vertical-align: middle; padding: 14px 22px; }
      .hd .logo { width: 86px; }
      .hd .logo img { height: 78px; width: 78px; border-radius: 50%; object-fit: cover; background: #fff; }
      .hd .co-name { font-size: 26px; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; line-height: 1.1; }
      .hd .co-sub { font-size: 11px; letter-spacing: 3px; text-transform: uppercase; color: #333; margin-top: 4px; }
      .addr { background: #fff; color: #000; text-align: center; font-weight: bold; padding: 8px; font-size: 12px; border: 2px solid #000; border-top: none; }
      .meta { width: 100%; border-collapse: collapse; }
      .meta td { padding: 10px 22px; font-size: 13px; }
      .meta .title { text-align: center; font-size: 20px; font-weight: bold; letter-spacing: 1px; }
      .u { text-decoration: underline; }
      .fields { padding: 10px 22px 20px; font-size: 13px; }
      .fields div { margin: 4px 0; }
      table.items { width: 100%; border-collapse: collapse; margin-top: 4px; }
      table.items th { background: #e5e5e5; -webkit-print-color-adjust: exact; print-color-adjust: exact; color: #000; font-size: 11px; padding: 7px 5px; border: 1px solid #000; text-transform: uppercase; }
      table.items td { border: 1px solid #000; padding: 5px 6px; font-size: 12px; }
      .r { text-align: right; }
      .c { text-align: center; }
      .tot-row td { font-weight: bold; }
      .summary { width: 300px; margin-left: auto; margin-top: 10px; border-collapse: collapse; font-size: 13px; }
      .summary td { padding: 3px 6px; }
      .summary .lbl { text-align: left; }
      .summary .val { text-align: right; }
      .summary .grand td { border-top: 1px solid #000; font-weight: bold; font-size: 14px; }
      .pay { padding: 2px 22px; font-size: 13px; }
      .sign { margin: 70px 26px 20px; text-align: right; font-size: 13px; font-weight: bold; }
      .foot { text-align: center; font-size: 11px; color: #555; margin-top: 16px; }
   </style>
</head>
<body>
   @php
      $cur = $symbol;
      // Prefer the walk-in invoice name/phone/address; fall back to the linked client.
      $custName = !empty($sale['customer_name']) ? $sale['customer_name'] : $sale['client_name'];
      $custPhone = !empty($sale['customer_phone']) ? $sale['customer_phone'] : $sale['client_phone'];
      $custAddr = !empty($sale['customer_address']) ? $sale['customer_address'] : $sale['client_adr'];

      // Totals computed from the (dot-decimal, no-thousands) line values the controller passes.
      $subTotal = 0; $totalAmount = 0; $totalDiscount = 0; $totalTax = 0; $totalQty = 0;
      $showDiscount = false;   // show the Discount column only if a line actually has a discount
      foreach ($details as $d) {
         $q  = (float) $d['quantity'];
         $pr = (float) $d['price'];
         $dn = (float) $d['DiscountNet'];
         $tx = (float) $d['taxe'];
         $tl = (float) $d['total'];
         $subTotal     += $tl;
         $totalAmount  += $pr * $q;
         $totalDiscount+= $dn * $q;
         $totalTax     += $tx * $q;
         $totalQty     += $q;
         if ((float) ($d['discount'] ?? 0) > 0) $showDiscount = true;
      }
      $logoPath = public_path('images/' . $setting['logo']);
      $hasLogo = $setting['logo'] && $setting['logo'] !== 'logo-default.png' && is_file($logoPath);
      $fmt = fn($n) => number_format((float) $n, 2, '.', ',');
   @endphp

   <div class="wrap">
      <!-- Header -->
      <table class="hd" style="width:100%; border-collapse:collapse;">
         <tr>
            @if($hasLogo)
            <td class="logo"><img src="{{ $logoPath }}" alt="logo"></td>
            @endif
            <td>
               <div class="co-name">{{ $setting['CompanyName'] }}</div>
            </td>
         </tr>
      </table>
      @if(($setting['CompanyAdress'] && $setting['CompanyAdress'] !== '-') || ($setting['CompanyPhone'] && $setting['CompanyPhone'] !== '-'))
      <div class="addr">
         @if($setting['CompanyAdress'] && $setting['CompanyAdress'] !== '-'){{ $setting['CompanyAdress'] }}@endif
         @if(($setting['CompanyAdress'] && $setting['CompanyAdress'] !== '-') && ($setting['CompanyPhone'] && $setting['CompanyPhone'] !== '-'))&nbsp;&nbsp;|&nbsp;&nbsp;@endif
         @if($setting['CompanyPhone'] && $setting['CompanyPhone'] !== '-'){{ $setting['CompanyPhone'] }}@endif
      </div>
      @endif

      <!-- Date / INVOICE / No. -->
      <table class="meta">
         <tr>
            <td style="width:30%;"><strong>Date:</strong> <span class="u">{{ $sale['date'] }}</span></td>
            <td class="title">INVOICE</td>
            <td style="width:30%; text-align:right;"><strong>No.</strong> <span class="u">{{ $sale['Ref'] }}</span></td>
         </tr>
      </table>

      <!-- Customer fields — Name · Phone · Address spread across the width in three equal columns,
           Note on its own line below (matches the on-screen invoice). Empty fields are hidden. -->
      <div class="fields">
         @if(!empty($custName) || !empty($custPhone) || !empty($custAddr))
         <table style="width:100%; border-collapse:collapse;">
            <tr>
               @if(!empty($custName))<td style="width:33%; vertical-align:top;"><strong>Customer Name:</strong> {{ $custName }}</td>@endif
               @if(!empty($custPhone))<td style="width:33%; vertical-align:top;"><strong>Phone:</strong> {{ $custPhone }}</td>@endif
               @if(!empty($custAddr))<td style="vertical-align:top;"><strong>Address:</strong> {{ $custAddr }}</td>@endif
            </tr>
         </table>
         @endif
         @if(!empty($sale['note']))<div style="margin-top:6px;"><strong>Note:</strong> {{ $sale['note'] }}</div>@endif
      </div>

      <!-- Line items -->
      <table class="items">
         <thead>
            <tr>
               <th style="width:6%;">S.No</th>
               <th style="width:28%;">Description Of Work / Parts</th>
               <th style="width:8%;">Qty</th>
               <th style="width:12%;">Unit Price</th>
               <th style="width:13%;">Amount</th>
               @if($showDiscount)<th style="white-space:nowrap;">Discount</th>@endif
               <th style="width:9%;">Tax</th>
               <th style="width:12%;">Total</th>
            </tr>
         </thead>
         <tbody>
            @foreach($details as $i => $d)
            <tr>
               <td class="c">{{ $i + 1 }}</td>
               <td>
                  {{ $d['name'] }}
                  @if($d['is_imei'] && $d['imei_number'] !== null)<div style="font-size:11px;"><strong>IMEI/SN:</strong> {{ $d['imei_number'] }}</div>@endif
               </td>
               <td class="r">@if(isset($d['product_type']) && $d['product_type'] === 'is_service')-@else{{ $d['quantity'] }} {{ $d['unitSale'] }}@endif</td>
               <td class="r">{{ $cur }} {{ $fmt($d['price']) }}</td>
               <td class="r">{{ $cur }} {{ $fmt((float) $d['price'] * (float) $d['quantity']) }}</td>
               @if($showDiscount)<td class="r">@if((float) $d['DiscountNet'] > 0){{ $cur }} {{ $fmt((float) $d['DiscountNet'] * (float) $d['quantity']) }}@else-@endif</td>@endif
               <td class="r">{{ $cur }} {{ $fmt((float) $d['taxe'] * (float) $d['quantity']) }}</td>
               <td class="r">{{ $cur }} {{ $fmt($d['total']) }}</td>
            </tr>
            @endforeach

            {{-- Pad to fill the page like the on-screen invoice (keeps a tidy framed look). --}}
            @for($i = 0; $i < max(0, 12 - count($details)); $i++)
            <tr>
               <td class="c">{{ count($details) + $i + 1 }}</td>
               <td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td>@if($showDiscount)<td>&nbsp;</td>@endif<td>&nbsp;</td><td>&nbsp;</td>
            </tr>
            @endfor

            <tr class="tot-row">
               <td colspan="2" class="r">Total</td>
               <td class="r">{{ $fmt($totalQty) }}</td>
               <td>&nbsp;</td>
               <td class="r">{{ $cur }} {{ $fmt($totalAmount) }}</td>
               @if($showDiscount)<td class="r">{{ $cur }} {{ $fmt($totalDiscount) }}</td>@endif
               <td class="r">{{ $cur }} {{ $fmt($totalTax) }}</td>
               <td class="r">{{ $cur }} {{ $fmt($subTotal) }}</td>
            </tr>
         </tbody>
      </table>

      <!-- Summary -->
      <table class="summary">
         <tr><td class="lbl"><strong>Subtotal:</strong></td><td class="val">{{ $cur }} {{ $fmt($subTotal) }}</td></tr>
         @if((float) $sale['discount_percentage'] > 0)
         <tr><td class="lbl"><strong>Discount ({{ $sale['discount_percentage'] }}%):</strong></td><td class="val">- {{ $cur }} {{ $fmt($subTotal * (float) $sale['discount_percentage'] / 100) }}</td></tr>
         @endif
         @if((float) $sale['discount'] > 0)
         <tr><td class="lbl"><strong>Discount:</strong></td><td class="val">- {{ $cur }} {{ $fmt($sale['discount']) }}</td></tr>
         @endif
         @if((float) $sale['TaxNet'] > 0)
         <tr><td class="lbl"><strong>Order Tax ({{ $sale['tax_rate'] }}%):</strong></td><td class="val">{{ $cur }} {{ $fmt($sale['TaxNet']) }}</td></tr>
         @endif
         @if((float) $sale['shipping'] > 0)
         <tr><td class="lbl"><strong>Shipping:</strong></td><td class="val">{{ $cur }} {{ $fmt($sale['shipping']) }}</td></tr>
         @endif
         <tr class="grand"><td class="lbl">Total:</td><td class="val">{{ $cur }} {{ $fmt($sale['GrandTotal']) }}</td></tr>
      </table>

      <div class="pay">
         @if((float) $sale['paid_amount'] > 0)<div><strong>Paying Amount:</strong> {{ $cur }} {{ $fmt($sale['paid_amount']) }}</div>@endif
         @if((float) $sale['due'] > 0)<div><strong>Remaining Amount:</strong> {{ $cur }} {{ $fmt($sale['due']) }}</div>@endif
      </div>

      @if(!empty($proofs))
      <div style="margin: 14px 22px 0; page-break-inside: avoid;">
         <strong>Payment Proof:</strong>
         <div style="margin-top:6px;">
            @foreach($proofs as $pf)
            <img src="{{ $pf }}" style="max-height:230px; max-width:47%; border:1px solid #ccc; padding:2px; margin:0 8px 8px 0;" />
            @endforeach
         </div>
      </div>
      @endif

      <div class="sign">Signature ---------------------</div>

      @if($setting['is_invoice_footer'] && $setting['invoice_footer'] !== null)
      <div class="foot">{{ $setting['invoice_footer'] }}</div>
      @endif

      <div style="text-align:center; margin-top:14px; font-size:11px; color:#777;">Powered by Techsols</div>
   </div>
</body>
</html>
