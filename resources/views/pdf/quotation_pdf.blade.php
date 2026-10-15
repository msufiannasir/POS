<!DOCTYPE html>
<html lang="en">
   <head>
      <meta charset="utf-8">
      <title>Quotation _{{$quote['Ref']}}</title>
      <link rel="stylesheet" href="{{asset('/css/pdf_style.css')}}" media="all" />
      <style>
        * {
          margin: 0;
          padding: 0;
          box-sizing: border-box;
        }
        body {
          font-family: Arial, sans-serif;
          font-size: 12px;
        }
        #invoice-POS {
          padding: 10px;
        }
        .info {
          margin-bottom: 10px;
        }
        .invoice-fields {
          margin-bottom: 15px;
        }
        .c-name {
          margin-bottom: 20px;
          display: table;
          width: 98%;
        }
        .c-name strong {
          display: table-cell;
          width: 100px;
          vertical-align: bottom;
        }
        .c-name span {
          display: table-cell;
          border-bottom: 1px solid #000;
          vertical-align: bottom;
        }
        .invoice-multi-fields {
          display: table;
          width: 100%;
          margin-bottom: 20px;
        }
        .invoice-multi-fields div {
          display: table-cell;
          vertical-align: bottom;
          padding-right: 15px;
          width: auto;
        }
        .invoice-multi-fields.two-columns div {
          width: 50%;
        }
        .invoice-multi-fields.three-columns div {
          width: 33.33%;
        }
        .invoice-multi-fields strong {
          display: inline-block;
          white-space: nowrap;
        }
        .invoice-multi-fields span {
          display: inline-block;
          border-bottom: 1px solid #000;
          width: 100%;
          min-width: 0;
        }
        #invoice-td {
          width: 100%;
          border-collapse: collapse;
          /* margin-bottom: 20px; */
        }
        #invoice-td th {
          background-color: #333;
          color: white;
          padding: 8px;
          text-align: center;
          border: 1px solid #000;
        }
        #invoice-td td {
          border: 1px solid #000;
          padding: 5px;
        }
        .table-tt {
          display: table;
          width: 100%;
          margin-bottom: 15px;
          border-collapse: collapse;
        }
        .invoice-rs {
          padding-left:unset;
          display: table-cell;
          width: 60%;
          padding: 10px;
          border-left: 1px solid #000;
          border-bottom: 1px solid #000;
          border-right: 1px solid #000;
          vertical-align: middle;
        }
        .invoice-tt {
          text-decoration: underline;
          text-underline-offset: 4px;
          display: table-cell;
          width: 20%;
          text-align: right;
          padding: 10px;
          font-weight: bold;
          border-bottom: 1px solid #000;
          border-right: 1px solid #000;
          vertical-align: middle;
        }
        .invoice-sym {
          text-decoration: underline;
          text-underline-offset: 4px;
          display: table-cell;
          width: 20%;
          text-align: right;
          padding: 10px;
          font-weight: bold;
          border-bottom: 1px solid #000;
          border-right: 1px solid #000;
          vertical-align: middle;
        }
        .invoice-discount {
          margin-bottom: 20px;
          padding: 10px;
        }
        .invoice-discount > div {
          margin-bottom: 5px;
        }
      </style>
   </head>

   <body>
      <header class="clearfix">
        <div id="invoice-POS">
          <div>
            <div class="info">
              <table style="width:100%; border-collapse:collapse;">
                <tr>
                  <td style="background-color:#141a44; -webkit-print-color-adjust:exact; print-color-adjust:exact; padding:14px 18px; width:120px; vertical-align:middle; text-align:center;">
                    @if(!empty($setting['logo']) && $setting['logo'] !== 'logo-default.png' && is_file(public_path('images/'.$setting['logo'])))
                      <img src="{{ public_path('images/'.$setting['logo']) }}" alt="logo" style="height:90px; width:90px;">
                    @endif
                  </td>
                  <td style="background-color:#141a44; -webkit-print-color-adjust:exact; print-color-adjust:exact; padding:14px 18px; vertical-align:middle; color:#ffffff;">
                    <div style="font-size:26px; font-weight:bold; text-transform:uppercase; letter-spacing:1px;">{{ $setting['CompanyName'] ?? '' }}</div>
                    @if(!empty($setting['footer']) && $setting['footer'] !== ($setting['CompanyName'] ?? ''))
                      <div style="font-size:11px; letter-spacing:2px; text-transform:uppercase; color:#c9d2e3; margin-top:4px;">{{ $setting['footer'] }}</div>
                    @endif
                  </td>
                </tr>
                @if((!empty($setting['CompanyAdress']) && $setting['CompanyAdress'] !== '-') || (!empty($setting['CompanyPhone']) && $setting['CompanyPhone'] !== '-'))
                <tr>
                  <td colspan="2" style="background-color:#000000; -webkit-print-color-adjust:exact; print-color-adjust:exact; color:#ffffff; text-align:center; font-weight:bold; padding:8px; font-size:13px;">
                    @if(!empty($setting['CompanyAdress']) && $setting['CompanyAdress'] !== '-'){{ $setting['CompanyAdress'] }}@endif @if((!empty($setting['CompanyAdress']) && $setting['CompanyAdress'] !== '-') && (!empty($setting['CompanyPhone']) && $setting['CompanyPhone'] !== '-')) &nbsp;|&nbsp; @endif @if(!empty($setting['CompanyPhone']) && $setting['CompanyPhone'] !== '-'){{ $setting['CompanyPhone'] }}@endif
                  </td>
                </tr>
                @endif
              </table>

              <!-- Invoice Details -->
              <table style="width: 100%; padding: 10px; border-collapse: collapse;">
                <tr>
                  <td style="width: 25%; text-align: left; vertical-align: middle;">
                    <strong>Date:</strong> <span style="text-decoration: underline; text-underline-offset: 4px;">{{$quote['date']}}</span>
                  </td>
                  <td style="width: 50%; text-align: center; vertical-align: middle;">
                    <h3 style="text-align: center; font-size: 1.42275rem; margin: 0;"> INVOICE </h3>
                  </td>
                  <td style="width: 25%; text-align: right; vertical-align: middle;">
                    <strong>No.</strong> <span style="text-decoration: underline; text-underline-offset: 4px;">{{$quote['Ref']}}</span>
                  </td>
                </tr>
              </table>
            </div>

            <!-- Customer Fields -->
            <div class="invoice-fields">
              <!-- Customer Name: Full Width -->
              <div class="c-name">
                <strong>Customer Name:</strong> <span>{{$quote['customer_name'] ? $quote['customer_name'] : $quote['client_name']}}</span>
              </div>
              
              <!-- Address & Phone: Two Columns (50/50) -->
              <div class="invoice-multi-fields two-columns">
                <div>
                  <strong>Address:</strong> <span style="width: 84%;">{{$quote['customer_address'] ? $quote['customer_address'] : $quote['client_adr']}}</span>
                </div>
                <div>
                  <strong>Phone:</strong> <span style="width: 87.2%;">{{$quote['customer_phone'] ? $quote['customer_phone'] : $quote['client_phone']}}</span>
                </div>
              </div>

              @if(!empty($quote['note']))
              <!-- Note -->
              <div class="invoice-multi-fields">
                <div class="c-note">
                  <strong>Note:</strong> <span>{{$quote['note']}}</span>
                </div>
              </div>
              @endif

              <!-- Reg No, Make/Model, Chasis/Vin: Three Columns (33/33/33) -->
              <div class="invoice-multi-fields three-columns">
                <div>
                  <strong>Reg No:</strong> <span style="width: 76%;">{{$quote['reg_no']}}</span>
                </div>
                <div>
                  <strong>Make/Model:</strong> <span style="width: 66%;">{{$quote['make_model']}}</span>
                </div>
                <div>
                  <strong>Chasis/Vin:</strong> <span style="width: 69%;">{{$quote['chasis_vin']}}</span>
                </div>
              </div>
              
              <!-- Color, KM, Engine/No: Three Columns (33/33/33) -->
              <div class="invoice-multi-fields three-columns" style="margin-bottom:20px;">
                <div>
                  <strong>Color:</strong> <span style="width: 79%;">{{$quote['color']}}</span>
                </div>
                <div>
                  <strong>KM:</strong> <span style="width: 87%;">{{$quote['kilometer']}}</span>
                </div>
                <div>
                  <strong>Engine/No:</strong> <span style="width: 69%;">{{$quote['engine_no']}}</span>
                </div>
              </div>
            </div>

            <!-- Products Table -->
            <table id="invoice-td">
              <thead>
                <tr style="border-bottom: unset !important; color: white;">
                  <th style="border-right: 0.5px solid; border-left: 1px solid #000; text-align: center;">S.No</th>
                  <th style="width: 30%; text-align: center; border-right: 1px solid;">Description Of Work / Parts</th>
                  <th style="width: 6%; text-align: center; border-right: 1px solid;">Qty</th>
                  <th style="width: 13%; text-align: center; border-right: 1px solid;">Unit Price</th>
                  <th style="width: 15%; text-align: center; border-right: 1px solid;">Amount</th>
                  <th style="width: 17%; text-align: center; border-right: 1px solid;">Discount</th>
                  <th style="width: 15%; text-align: center;">Total</th>
                </tr>
              </thead>
              <tbody style="border-bottom: unset !important;">
                @foreach($details as $index => $detail)
                <tr>
                  <td style="text-align: center;">{{ $index + 1 }}</td>
                  <td>
                    @if(isset($detail['description_of_estimate']) && $detail['description_of_estimate'])
                      <!-- If description exists, show only description -->
                      <span>{{ $detail['description_of_estimate'] }}</span>
                    @elseif(isset($detail['name']))
                      <!-- If no description, show name -->
                      <span>{{$detail['name']}}</span>
                    @endif

                    @if($detail['is_imei'] && $detail['imei_number'])
                      <br />
                      <strong>IMEI/SN:</strong> {{$detail['imei_number']}}
                    @endif
                  </td>
                  <td style="text-align: right;">
                    @if(isset($detail['product_type']) && $detail['product_type'] === 'is_service')

                    @else
                      {{ number_format($detail['quantity'], 2) }}
                    @endif
                  </td>
                  <td style="text-align: right;">
                    {{ $symbol }} {{ number_format($detail['price'], 2) }}
                  </td>
                  <td style="text-align: right;">
                    {{ $symbol }} {{ number_format($detail['price'] * $detail['quantity'], 2) }}
                  </td>
                  <td style="text-align: right;">
                    @if($detail['discount'] > 0 && $detail['discount_method'] != '2')
                      {{ number_format($detail['discount'], 2) }}% ({{ $symbol }} {{ number_format($detail['DiscountNet'] * $detail['quantity'], 2) }})
                    @elseif($detail['discount'] > 0)
                      {{ $symbol }} {{ number_format($detail['DiscountNet'], 2) }}/unit ({{ $symbol }} {{ number_format($detail['DiscountNet'] * $detail['quantity'], 2) }})
                    @else
                      -
                    @endif
                  </td>
                  <td style="text-align: right;">
                    {{ $symbol }} {{ number_format($detail['total'], 2) }}
                  </td>
                </tr>
                @endforeach

                <!-- Empty Rows for Table Structure -->
                @for($i = count($details); $i < 17; $i++)
                <tr>
                  <td style="border: 1px solid black; padding: 5px; text-align: center;">
                    {{ $i + 1 }}
                  </td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                </tr>
                @endfor
                @php
                  $totalQty = 0; $totalAmount = 0; $totalDiscount = 0;
                  foreach($details as $d) {
                    $totalQty += (float) $d['quantity'];
                    $totalAmount += (float) $d['price'] * (float) $d['quantity'];
                    $totalDiscount += (float) $d['DiscountNet'] * (float) $d['quantity'];
                  }
                @endphp
                <!-- Totals Row -->
                <tr style="font-weight: bold;">
                  <td colspan="2" style="border: 1px solid black; padding: 5px; text-align: right;">Total</td>
                  <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ number_format($totalQty, 2) }}</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ $symbol }} {{ number_format($totalAmount, 2) }}</td>
                  <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ $symbol }} {{ number_format($totalDiscount, 2) }}</td>
                  <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ $symbol }} {{ number_format($quote['GrandTotal'], 2) }}</td>
                </tr>
              </tbody>
            </table>

           

            <!-- Signature Section -->
            <div style=" margin-right: 26px !important; margin-left: 10px !important; font-size: 13px; font-weight: bold;  position: relative;">
              <div style="font-weight: normal; font-size: 13px; position: absolute; right: -20px; padding-top:80px; ">
                <strong>Signature ---------------------</strong>
              </div>
            </div>
          </div>
        </div>
      </header>

      <!-- Footer -->
      <div id="signature">
        @if($setting['is_invoice_footer'] && $setting['invoice_footer'] !==null)
          <p>{{$setting['invoice_footer']}}</p>
        @endif
      </div>
   </body>
</html>
