<template>
  <div class="main-content quick-sale">
    <breadcumb :page="'Sale'" :folder="'Sales'"/>

    <!-- ① Header bar -->
    <div class="qs2-topbar">
      <div class="qs2-brand"><i class="i-Receipt-4"></i> QUICK SALE</div>
      <div class="qs2-topmeta">
        <button v-if="$featureOn('mobile_sale_approval') && mobileSalePending > 0" type="button" class="qs2-msale-btn" @click="openMobileSales"
                title="Phone sales — load one into the cart, review, then Complete Sale">
          <i class="i-Smartphone-4"></i> Mobile sales <span class="qs2-msale-badge">{{ mobileSalePending }}</span>
        </button>
        <span class="qs2-inv">Invoice #: <strong>{{ invoicePreview }}</strong></span>
        <button v-if="canViewDues" type="button" class="qs2-dues-btn" @click="openPendingDues" :disabled="!isOnline"
                :title="isOnline ? 'Customers who owe on credit (udhaar)' : 'Available online'">
          <i class="i-Wallet"></i> Pending credit
        </button>
        <span class="qs2-status" :class="isOnline ? 'is-on' : 'is-off'"><i class="i-Wifi"></i> {{ isOnline ? 'Online' : 'Offline' }}</span>
      </div>
    </div>

    <!-- Pending credit (udhaar): customers who still owe on credit sales. Read-only
         list; clicking a row selects that customer into the current bill. -->
    <b-modal id="qs_pending_dues" size="lg" title="Pending credit (udhaar)" hide-footer @hidden="dues = []">
      <div v-if="duesLoading" class="text-center py-4"><i class="i-Loading"></i> Loading…</div>
      <div v-else>
        <div v-if="!dues.length" class="text-center text-muted py-4">No customer has a pending balance. 🎉</div>
        <div v-else>
          <div class="qs2-dues-summary">
            <span>{{ dues.length }} customer{{ dues.length === 1 ? '' : 's' }} owe you</span>
            <strong>{{ currencySym }} {{ money(duesTotal) }}</strong>
          </div>
          <table class="table table-sm qs2-dues-table">
            <thead><tr><th>Customer</th><th>Phone</th><th class="text-center">Pending bills</th><th class="text-right">Due</th><th></th></tr></thead>
            <tbody>
              <tr v-for="c in dues" :key="c.id">
                <td>{{ c.name }}</td>
                <td>{{ c.phone || '—' }}</td>
                <td class="text-center">{{ c.pending_count }}</td>
                <td class="text-right qs2-due-amt">{{ currencySym }} {{ money(c.due) }}</td>
                <td class="text-right" style="white-space:nowrap;">
                  <button type="button" class="btn btn-sm btn-outline-success mr-1" @click="openPayDue(c)"><i class="i-Money-2"></i> Pay due</button>
                  <button type="button" class="btn btn-sm btn-outline-primary" @click="pickDueCustomer(c)">Select</button>
                </td>
              </tr>
            </tbody>
          </table>
          <p class="text-muted small mb-0">“Pay due” records the payment against the customer’s unpaid bills (oldest first).</p>
        </div>
      </div>
    </b-modal>

    <!-- Mobile "Sell here" sales → load one into the Quick Sale cart, review, then Complete Sale. -->
    <b-modal id="qs_mobile_sales" size="lg" title="📱 Mobile sales — load into the cart" hide-footer>
      <div v-if="mobileSales.busy" class="text-center py-4"><i class="i-Loading"></i> Loading…</div>
      <div v-else>
        <div v-if="!mobileSales.list.length" class="text-center text-muted py-4">No phone sales waiting. 🎉</div>
        <div v-else>
          <p class="text-muted small mb-2">A salesman completed these on a phone. Load one into the cart to review / add items, then <strong>Complete Sale</strong>.</p>
          <table class="table table-sm">
            <thead><tr><th>Salesman</th><th class="text-center">Items</th><th class="text-right">Total</th><th>Payment</th><th></th></tr></thead>
            <tbody>
              <tr v-for="r in mobileSales.list" :key="r.id">
                <td><strong>📱 {{ r.device_label || 'Phone' }}</strong></td>
                <td class="text-center">{{ r.item_count }} ({{ r.qty_total }})</td>
                <td class="text-right">{{ currencySym }} {{ money(r.grand_total) }}</td>
                <td class="text-capitalize">{{ r.payment || 'cash' }}</td>
                <td class="text-right" style="white-space:nowrap;">
                  <button type="button" class="btn btn-sm btn-primary" @click="loadMobileSaleToCart(r)"><i class="i-Add"></i> Load to cart</button>
                </td>
              </tr>
            </tbody>
          </table>
          <p class="text-muted small mb-0">
            Need to reject one or see history?
            <a href="#" @click.prevent="goMobileSales">Open the Mobile Sale tab</a>.
          </p>
        </div>
      </div>
    </b-modal>

    <!-- Sales popup (Alt+R): search/filter any sale → Print / Return / Ignore -->
    <b-modal id="qs_sales_lookup" size="xl" dialog-class="qs2-sl-dialog" :title="'Sales — Print / Return  (' + shortcuts.return_sale + ')'"
             hide-footer centered @hidden="salesLookup.open = false">
      <div class="qs2-sl-filters">
        <input v-model="salesLookup.search" @input="salesLookupSearch" class="form-control qs2-sl-search"
               placeholder="Search invoice #, customer name, or phone…" autofocus />
        <input v-model="salesLookup.date" @change="salesLookupSearch" type="date" class="form-control qs2-sl-date" title="Filter by date" />
        <select v-model="salesLookup.payment" @change="salesLookupSearch" class="form-control qs2-sl-pay" title="Filter by payment status">
          <option value="">All payments</option>
          <option value="paid">Paid</option>
          <option value="partial">Partial</option>
          <option value="unpaid">Unpaid</option>
        </select>
      </div>

      <div v-if="salesLookup.loading" class="text-center py-4"><i class="i-Loading"></i> Loading…</div>
      <div v-else>
        <div v-if="!salesLookup.rows.length" class="text-center text-muted py-4">No sales found.</div>
        <div v-else class="table-responsive">
          <table class="table table-sm qs2-sl-table">
            <thead>
              <tr>
                <th>Date</th><th>Invoice #</th><th>Customer</th>
                <th class="text-right">Total</th><th>Status</th><th class="text-right">Action</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in salesLookup.rows" :key="s.id">
                <td>{{ s.date }}</td>
                <td><strong>{{ s.Ref }}</strong></td>
                <td>
                  {{ s.client_name || s.customer_name || '—' }}
                  <small v-if="s.customer_phone || s.client_tele" class="d-block text-muted">{{ s.customer_phone || s.client_tele }}</small>
                </td>
                <td class="text-right">{{ currencySym }} {{ money(s.GrandTotal) }}</td>
                <td>
                  <span class="badge" :class="s.payment_status === 'paid' ? 'badge-success' : (s.payment_status === 'partial' ? 'badge-warning' : 'badge-danger')">{{ s.payment_status }}</span>
                  <span v-if="s.sale_has_return === 'yes'" class="badge badge-secondary ml-1">returned</span>
                </td>
                <td class="text-right" style="white-space:nowrap;">
                  <button type="button" class="btn btn-sm btn-outline-primary mr-1" @click="printSaleRow(s)" title="Print invoice"><i class="i-File-Copy"></i> Print</button>
                  <button type="button" class="btn btn-sm btn-outline-danger mr-1" @click="returnSaleRow(s)" title="Return this bill"><i class="i-Back"></i> Return</button>
                  <button type="button" class="btn btn-sm btn-outline-secondary" @click="ignoreSaleRow(s)" title="Ignore (remove from this list)">Ignore</button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="qs2-sl-foot">
          <span class="text-muted small">{{ salesLookup.total }} sale(s)</span>
          <div class="qs2-sl-pager">
            <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="salesLookup.page <= 1" @click="salesLookupPage(-1)">‹ Prev</button>
            <span class="small mx-2">Page {{ salesLookup.page }} / {{ Math.max(1, Math.ceil(salesLookup.total / salesLookup.limit)) }}</span>
            <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="salesLookup.page >= Math.ceil(salesLookup.total / salesLookup.limit)" @click="salesLookupPage(1)">Next ›</button>
          </div>
        </div>
      </div>
    </b-modal>

    <!-- Return popup (2nd): set how many of each item to return → confirm → real return. -->
    <b-modal id="qs_return_popup" size="lg" :title="'Return — ' + returnPopup.saleRef" hide-footer centered
             @hide="onReturnPopupHide" @hidden="returnPopup.open = false; returnPopup.confirm = false">
      <div v-if="returnPopup.loading" class="text-center py-4"><i class="i-Loading"></i> Loading bill…</div>
      <div v-else>
        <div v-if="!returnPopup.details.length" class="text-center text-muted py-4">This bill has no returnable items.</div>
        <div v-else>
          <p class="text-muted small mb-2">Enter how many of each item to return (0 = don’t return it).</p>
          <div class="table-responsive">
            <table class="table table-sm qs2-ret-table">
              <thead>
                <tr><th>Item</th><th class="text-center">Sold</th><th class="text-center">Return qty</th><th class="text-right">Refund</th></tr>
              </thead>
              <tbody>
                <tr v-for="d in returnPopup.details" :key="d.detail_id">
                  <td><strong>{{ d.name }}</strong><small class="d-block text-muted">{{ d.code }}</small></td>
                  <td class="text-center">{{ d.max_qty }}</td>
                  <td class="text-center">
                    <div class="qs2-ret-qty">
                      <button type="button" class="btn btn-sm btn-outline-secondary" @click="returnBump(d, -1)">−</button>
                      <input type="number" min="0" :max="d.max_qty" step="any" class="form-control form-control-sm text-center"
                             v-model.number="d.quantity" @input="onReturnQty(d)" />
                      <button type="button" class="btn btn-sm btn-outline-secondary" @click="returnBump(d, 1)">+</button>
                    </div>
                  </td>
                  <td class="text-right">{{ currencySym }} {{ money(d.subtotal) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- EXCHANGE: add replacement / additional items to swap in one screen. -->
          <div class="qs2-ex-section">
            <div class="qs2-ex-head">
              <i class="i-Loop"></i> Exchange — add replacement / new items <span class="text-muted">(optional)</span>
            </div>
            <div class="qs2-ex-search">
              <input type="text" class="form-control form-control-sm" placeholder="Search a product by name / code to add…"
                     v-model="returnPopup.exSearch" @input="exSearchProducts" autocomplete="off"
                     @keydown.down.prevent="exMove(1)" @keydown.up.prevent="exMove(-1)"
                     @keydown.enter.prevent="exEnter" @keydown.esc.prevent="returnPopup.exResults = []" />
              <ul v-if="returnPopup.exResults.length" class="qs2-ex-results">
                <li v-for="(p, i) in returnPopup.exResults" :key="p.id + '-' + (p.product_variant_id||0)"
                    :class="{ 'qs2-ex-active': i === returnPopup.exHighlight, 'qs2-ex-oos': isOutOfStock(p) }"
                    @mouseenter="returnPopup.exHighlight = i" @click="exAddItem(p)">
                  <strong>{{ p.name }}</strong> <small class="text-muted">{{ p.code }}</small>
                  <span v-if="exStockText(p)" class="qs2-ex-stk" :class="{ out: isOutOfStock(p) }">{{ exStockText(p) }}</span>
                  <span class="float-right">{{ currencySym }} {{ money(p.Unit_price) }}</span>
                </li>
              </ul>
            </div>
            <table v-if="returnPopup.exItems.length" class="table table-sm qs2-ret-table mt-2">
              <tbody>
                <tr v-for="(it, i) in returnPopup.exItems" :key="'ex'+i">
                  <td><strong>{{ it.name }}</strong><small class="d-block text-muted">{{ it.code }}<span v-if="it.stock != null" class="qs2-ex-stkin" :class="{ out: it.stock <= 0 }"> · {{ it.stock }} in stock</span></small></td>
                  <td class="text-center" style="width:140px">
                    <div class="qs2-ret-qty">
                      <button type="button" class="btn btn-sm btn-outline-secondary" @click="exBump(it,-1)">−</button>
                      <input type="number" min="1" step="any" class="form-control form-control-sm text-center" v-model.number="it.quantity" @input="exClampQty(it)" />
                      <button type="button" class="btn btn-sm btn-outline-secondary" @click="exBump(it,1)">+</button>
                    </div>
                  </td>
                  <td class="text-right" style="width:110px">{{ currencySym }} {{ money(exLineTotal(it)) }}</td>
                  <td class="text-center" style="width:40px"><button type="button" class="btn btn-sm btn-outline-danger" @click="exRemove(i)"><i class="i-Close"></i></button></td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Settlement bar: Return credit vs New items -> the single NET to collect or refund. -->
          <div class="qs2-ex-settle" v-if="returnPopup.exItems.length">
            <div class="qs2-ex-row"><span>Return credit</span><span>{{ currencySym }} {{ money(returnPopup.grand) }}</span></div>
            <div class="qs2-ex-row"><span>New items</span><span>{{ currencySym }} {{ money(exNewTotal) }}</span></div>
            <div class="qs2-ex-row qs2-ex-net" :class="exNet > 0 ? 'collect' : (exNet < 0 ? 'refund' : '')">
              <span>{{ exNet > 0 ? 'Customer pays' : (exNet < 0 ? 'Refund to customer' : 'Even exchange') }}</span>
              <span>{{ currencySym }} {{ money(Math.abs(exNet)) }}</span>
            </div>
            <div class="qs2-ex-pay" v-if="exNet !== 0">
              <select class="form-control form-control-sm" v-model="returnPopup.exMethod">
                <option value="cash">Cash</option><option value="bank">Bank</option>
                <option value="easypaisa">Easypaisa</option><option value="jazzcash">JazzCash</option><option value="raast">Raast</option>
              </select>
              <select class="form-control form-control-sm" v-model="returnPopup.exAccount">
                <option value="">— account (optional) —</option>
                <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.account_name }}</option>
              </select>
            </div>
            <!-- Positive net: let the cashier collect a PARTIAL amount now; the rest stays as a due. -->
            <div class="qs2-ex-pay" v-if="exNet > 0">
              <div class="qs2-ex-paynow">
                <label>Paying now</label>
                <input type="text" inputmode="decimal" class="form-control form-control-sm text-right"
                       v-model="returnPopup.exPayNow" :placeholder="money(exNet)" @blur="exFormatPayNow" />
                <button type="button" class="btn btn-sm btn-outline-success"
                        :class="{ active: exRemaining === 0 }" @click="returnPopup.exPayNow = exNet.toFixed(2)"
                        title="Pay the full amount now">Full</button>
              </div>
              <div class="qs2-ex-remain" :class="{ due: exRemaining > 0 }">
                Remaining: <strong>{{ currencySym }} {{ money(exRemaining) }}</strong>
                <small v-if="exRemaining > 0" class="d-block text-muted">added to customer due</small>
              </div>
            </div>
          </div>

          <div class="qs2-ret-foot">
            <div>
              <span class="text-muted small">{{ returnCount() }} returning · {{ returnPopup.exItems.length }} new</span>
              <div class="qs2-ret-total" v-if="!returnPopup.exItems.length">Refund total: <strong>{{ currencySym }} {{ money(returnPopup.grand) }}</strong></div>
            </div>
            <div>
              <!-- EXCHANGE mode: new items present -> process the whole swap in one atomic action. -->
              <template v-if="returnPopup.exItems.length">
                <button type="button" class="btn btn-outline-secondary mr-2" @click="$bvModal.hide('qs_return_popup')" :disabled="returnPopup.submitting">Cancel</button>
                <button type="button" class="btn btn-primary" :disabled="returnPopup.submitting || !exValid" @click="submitExchange()">
                  {{ returnPopup.submitting ? 'Processing…' : 'Process Exchange' }}
                </button>
              </template>
              <!-- PURE RETURN: no new items -> the original return flow. -->
              <template v-else-if="!returnPopup.confirm">
                <button type="button" class="btn btn-outline-secondary mr-2" @click="$bvModal.hide('qs_return_popup')">Cancel</button>
                <button type="button" class="btn btn-danger" :disabled="returnCount() === 0 || returnPopup.grand <= 0" @click="askConfirmReturn()">Return items</button>
              </template>
              <template v-else>
                <span class="qs2-ret-confirm-q">Return {{ returnCount() }} item(s) for {{ currencySym }} {{ money(returnPopup.grand) }}? Stock goes back & the refund is recorded.</span>
                <button type="button" class="btn btn-outline-secondary mr-2" @click="returnPopup.confirm = false" :disabled="returnPopup.submitting">No</button>
                <button type="button" class="btn btn-danger" @click="submitReturn()" :disabled="returnPopup.submitting">
                  {{ returnPopup.submitting ? 'Saving…' : 'Yes, return' }}
                </button>
              </template>
            </div>
          </div>
        </div>
      </div>
    </b-modal>

    <!-- Combined EXCHANGE RECEIPT: returned (−) + bought (+) + the money (pay / refund / remaining). -->
    <b-modal id="qs_exchange_receipt" size="sm" title="Exchange Receipt" centered hide-footer @hidden="exReceipt.open = false">
      <div ref="exReceiptBody" class="qs2-rcpt">
        <h4>EXCHANGE RECEIPT</h4>
        <div class="qs2-rcpt-meta">
          <div v-if="exReceipt.saleRef">New sale: <strong>{{ exReceipt.saleRef }}</strong></div>
          <div v-if="exReceipt.returnRef">Return: <strong>{{ exReceipt.returnRef }}</strong></div>
          <div class="text-muted">{{ exReceipt.date }}</div>
        </div>
        <hr />
        <table class="qs2-rcpt-tbl">
          <tbody>
            <template v-if="exReceipt.returned.length">
              <tr><td colspan="3" class="qs2-rcpt-sec">Returned</td></tr>
              <tr v-for="(r, i) in exReceipt.returned" :key="'r'+i">
                <td>{{ r.name }}</td>
                <td class="r">− {{ r.qty }}</td>
                <td class="r minus">− {{ currencySym }} {{ money(r.amount) }}</td>
              </tr>
            </template>
            <template v-if="exReceipt.bought.length">
              <tr><td colspan="3" class="qs2-rcpt-sec">Bought</td></tr>
              <tr v-for="(b, i) in exReceipt.bought" :key="'b'+i">
                <td>{{ b.name }}</td>
                <td class="r">+ {{ b.qty }}</td>
                <td class="r">+ {{ currencySym }} {{ money(b.amount) }}</td>
              </tr>
            </template>
          </tbody>
        </table>
        <hr />
        <table class="qs2-rcpt-tbl">
          <tbody>
            <tr><td>Return credit</td><td class="r">− {{ currencySym }} {{ money(exReceipt.R) }}</td></tr>
            <tr><td>New items</td><td class="r">+ {{ currencySym }} {{ money(exReceipt.N) }}</td></tr>
            <tr class="net">
              <td>{{ exReceipt.direction === 'collect' ? 'Customer pays' : (exReceipt.direction === 'refund' ? 'Refund to customer' : 'Even exchange') }}</td>
              <td class="r">{{ currencySym }} {{ money(Math.abs(exReceipt.net)) }}</td>
            </tr>
            <tr v-if="exReceipt.direction === 'collect'"><td>Paid now ({{ exReceipt.method }})</td><td class="r">{{ currencySym }} {{ money(exReceipt.payNow) }}</td></tr>
            <tr v-if="exReceipt.direction === 'collect' && exReceipt.remaining > 0" class="net"><td>Remaining (due)</td><td class="r">{{ currencySym }} {{ money(exReceipt.remaining) }}</td></tr>
            <tr v-if="exReceipt.direction === 'refund'"><td>Refunded ({{ exReceipt.method }})</td><td class="r">{{ currencySym }} {{ money(exReceipt.refund) }}</td></tr>
          </tbody>
        </table>
      </div>
      <div class="text-center mt-3">
        <button type="button" class="btn btn-outline-secondary mr-2" @click="$bvModal.hide('qs_exchange_receipt')">Close</button>
        <button type="button" class="btn btn-primary" @click="printExchangeReceipt"><i class="i-Billing"></i> Print</button>
      </div>
    </b-modal>

    <!-- Invoice print (thermal/A4 per the shop's paper size) — reuses the shared InvoicePOS component. -->
    <b-modal id="qs_print_invoice" size="sm" scrollable title="Invoice" hide-footer centered>
      <div v-if="printInv.loading" class="text-center py-4"><i class="i-Loading"></i> Loading…</div>
      <div v-else>
        <div class="qs2-print-bar">
          <label class="mb-0 mr-2 small">Paper size</label>
          <select v-model="printInv.paper" class="form-control form-control-sm qs2-print-paper">
            <option value="A4">A4 (full page)</option>
            <option value="80mm">80mm receipt</option>
            <option value="58mm">58mm receipt</option>
            <option value="55mm">55mm receipt</option>
          </select>
          <button type="button" class="btn btn-primary btn-sm ml-2" @click="printInvoiceNow()"><i class="i-Billing"></i> Print receipt</button>
        </div>
        <invoice-pos
          :sale="invoicePosSale"
          :details="(printInv.invoice_pos && printInv.invoice_pos.details) || []"
          :currency="printInv.invoice_pos.symbol"
          :company="invoiceCompany"
          :paper="printInv.paper"
          :fontSize="(printInv.pos_settings && printInv.pos_settings.print_font_size) || 'normal'"
          :note="(printInv.pos_settings && printInv.pos_settings.note_customer) || ''"
          :fbr-enabled="!!(printInv.pos_settings && printInv.pos_settings.fbr_enabled)"
          :fbr-reg="(printInv.pos_settings && printInv.pos_settings.fbr_reg_number) || ''"
          :fbr-verify-text="(printInv.pos_settings && printInv.pos_settings.fbr_verify_text) || ''"
          :fbr-show-qr="!!(printInv.pos_settings && printInv.pos_settings.fbr_show_qr)"
          :fbr-show-barcode="!!(printInv.pos_settings && printInv.pos_settings.fbr_show_barcode)"
        />
      </div>
    </b-modal>

    <!-- Collect a customer's outstanding due right here (spreads across their unpaid bills). -->
    <b-modal id="qs_pay_due" title="Pay due" hide-footer centered size="md">
      <div v-if="payDue.client_id">
        <div class="qs2-dues-summary mb-3">
          <span>{{ payDue.name }}</span>
          <strong>{{ currencySym }} {{ money(payDue.due) }} due</strong>
        </div>
        <b-form @submit.prevent="submitPayDue">
          <div class="row">
            <div class="col-md-6 form-group">
              <label>Amount received</label>
              <input type="number" class="form-control" v-model.number="payDue.amount" min="0" :max="payDue.due" />
              <small class="text-muted">Max {{ currencySym }} {{ money(payDue.due) }}</small>
            </div>
            <div class="col-md-6 form-group">
              <label>Method</label>
              <select class="form-control" v-model="payDue.Reglement">
                <option value="cash">Cash</option>
                <option value="bank">Bank</option>
                <option value="easypaisa">Easypaisa</option>
                <option value="jazzcash">JazzCash</option>
                <option value="transfer">Transfer</option>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label>Note (optional)</label>
            <input class="form-control" v-model="payDue.notes" placeholder="e.g. part payment" />
          </div>
          <div class="text-right">
            <button type="button" class="btn btn-sm btn-outline-secondary mr-2" @click="$bvModal.hide('qs_pay_due')">Cancel</button>
            <button type="submit" class="btn btn-sm btn-success" :disabled="payingDue || !(payDue.amount > 0)">
              {{ payingDue ? 'Saving…' : ('Pay ' + currencySym + ' ' + money(payDue.amount || 0)) }}
            </button>
          </div>
        </b-form>
      </div>
    </b-modal>
    <div class="qs-hints qs2-hints">
      <span><kbd class="qs-kbd">{{ shortcuts.new_sale }}</kbd> New</span>
      <span><kbd class="qs-kbd">{{ shortcuts.product_search }}</kbd> Search</span>
      <span><kbd class="qs-kbd">{{ shortcuts.customer_search }}</kbd> Customer</span>
      <span><kbd class="qs-kbd">{{ shortcuts.new_customer }}</kbd> New customer</span>
      <span><kbd class="qs-kbd">{{ shortcuts.held_bills }}</kbd> Held bills</span>
      <span><kbd class="qs-kbd">{{ shortcuts.discard_bill }}</kbd> Discard bill</span>
      <span><kbd class="qs-kbd">{{ shortcuts.payment }}</kbd> Pay</span>
      <span><kbd class="qs-kbd">{{ shortcuts.hold_bill }}</kbd> Hold</span>
    </div>

    <div class="qs-card qs2-card">
      <!-- ② Compact top bar: customer + warehouse + bill tabs + hold, all in one row -->
      <div class="qs2-cwbar">
        <div class="qs2-tb-field">
          <i class="i-Business-Mens qs2-tb-ico"></i>
          <v-select class="qs2-cust-select" ref="customerSelect" v-model="sale.client_id" :reduce="o => o.value" @input="onCustomerChange"
            :options="clients.map(c => ({label:c.name, value:c.id}))" placeholder="Walk-in customer"/>
        </div>
        <div class="qs2-tb-field">
          <i class="i-Shop qs2-tb-ico"></i>
          <v-select class="qs2-wh-select" v-model="sale.warehouse_id" :reduce="o => o.value" @input="onWarehouseChange"
            :options="warehouses.map(w => ({label:w.name, value:w.id}))" placeholder="Warehouse"/>
        </div>
        <span class="qs2-tb-sep"></span>
        <!-- Multi-bill tabs / hold are hidden while EDITING an existing sale (a single bill). -->
        <template v-if="!editMode">
          <button v-for="(b, i) in bills" :key="b.id" type="button" class="qs-bill-pill"
            :class="{ active: i === activeIndex }" @click="switchBill(i)">
            <i class="i-Receipt-4 mr-1"></i>{{ b.label }}
            <span class="qs-count">{{ b.details.length }}</span>
            <i v-if="bills.length > 1" class="i-Close qs-x" @click.stop="askDiscardBill(i)" title="Discard bill"></i>
          </button>
          <button type="button" class="qs-bill-add" @click="newBill()"><i class="i-Add"></i></button>
          <button type="button" class="qs-hold-btn qs2-hold-tb" :disabled="!details.length" @click="holdBill()">
            <i class="i-Pause"></i> Hold <kbd class="qs-kbd">{{ shortcuts.hold_bill }}</kbd>
          </button>
        </template>
        <span v-else class="qs2-edit-badge"><i class="i-Pen-2 mr-1"></i>Editing invoice #{{ editRef || editId }}</span>
      </div>

      <!-- Add-customer popup: create a customer inline without leaving the sale. -->
      <b-modal id="qs_new_customer" title="New Customer" hide-footer centered size="md" no-close-on-esc @shown="onNewCustShown" @hidden="newCustOpen = false">
        <!-- Enter advances field → field (last → Save). Esc: empty = close; filled = confirm popup. -->
        <b-form class="qs2-nc-form" @submit.prevent="addCustomer" @keydown.esc.prevent="handleNewCustEsc">
          <div class="form-group">
            <label>Name <span class="text-danger">*</span></label>
            <input class="form-control" ref="newCustName" v-model="newCustomer.name" placeholder="Customer name"
              @keydown.enter.prevent="focusNC('ncPhone')" />
          </div>
          <div class="row">
            <div class="col-md-6 form-group">
              <label>Phone</label>
              <input class="form-control" ref="ncPhone" v-model="newCustomer.phone" placeholder="Phone"
                @keydown.enter.prevent="focusNC('ncType')" />
            </div>
            <div class="col-md-6 form-group">
              <label>Customer Type</label>
              <select class="form-control" ref="ncType" v-model="newCustomer.customer_type"
                @keydown.enter.prevent="focusNC('ncEmail')">
                <option value="retail">Retail</option>
                <option value="wholesale">Wholesale</option>
              </select>
            </div>
          </div>
          <div class="row">
            <div class="col-md-6 form-group">
              <label>Email</label>
              <input class="form-control" ref="ncEmail" v-model="newCustomer.email" placeholder="Email"
                @keydown.enter.prevent="focusNC('ncAddress')" />
            </div>
            <div class="col-md-6 form-group">
              <label>Address</label>
              <input class="form-control" ref="ncAddress" v-model="newCustomer.adresse" placeholder="Address"
                @keydown.enter.prevent="focusNC('ncSave')" />
            </div>
          </div>
          <div class="text-right mt-2">
            <button type="button" class="btn btn-sm btn-outline-secondary mr-2" @click="handleNewCustEsc">Cancel</button>
            <button type="submit" ref="ncSave" class="btn btn-sm btn-primary" :disabled="savingCustomer || !newCustomer.name">
              {{ savingCustomer ? 'Saving…' : 'Save & Select' }}
            </button>
          </div>
          <div class="qs2-nc-hint">Enter → next field · Esc → close</div>
        </b-form>
      </b-modal>

      <!-- Discard confirmation: shown when Esc is pressed with the form filled. -->
      <b-modal id="qs_newcust_confirm" hide-header hide-footer centered size="sm" no-close-on-esc no-close-on-backdrop @shown="onConfirmShown" @hidden="confirmOpen = false">
        <div ref="ncConfirmBox" tabindex="0" class="qs2-confirm"
             @keydown.left.prevent="confirmIdx = 0" @keydown.right.prevent="confirmIdx = 1"
             @keydown.enter.prevent="confirmChoose" @keydown.esc.prevent="keepEditingCust">
          <div class="qs2-confirm-msg">Discard this new customer?</div>
          <div class="qs2-confirm-btns">
            <button type="button" class="qs2-cbtn" :class="{ 'qs2-cbtn-on': confirmIdx === 0 }" @click="confirmIdx = 0; confirmChoose()">Discard</button>
            <button type="button" class="qs2-cbtn" :class="{ 'qs2-cbtn-on': confirmIdx === 1 }" @click="confirmIdx = 1; confirmChoose()">Keep editing</button>
          </div>
          <div class="qs2-confirm-hint">← → choose · Enter confirm · Esc keeps editing</div>
        </div>
      </b-modal>

      <!-- Clear-cart confirmation: shown before Alt+C / the Clear-cart button empties the cart. -->
      <b-modal id="qs_clear_confirm" hide-header hide-footer centered size="sm" no-close-on-esc no-close-on-backdrop @shown="onClearShown" @hidden="clearConfirmOpen = false">
        <div ref="clearConfirmBox" tabindex="0" class="qs2-confirm"
             @keydown.left.prevent="clearIdx = 0" @keydown.right.prevent="clearIdx = 1"
             @keydown.enter.prevent="clearConfirmChoose" @keydown.esc.prevent="cancelClear">
          <div class="qs2-confirm-msg">Clear the cart?</div>
          <div class="qs2-confirm-btns">
            <button type="button" class="qs2-cbtn" :class="{ 'qs2-cbtn-on': clearIdx === 0 }" @click="clearIdx = 0; clearConfirmChoose()">Clear</button>
            <button type="button" class="qs2-cbtn" :class="{ 'qs2-cbtn-on': clearIdx === 1 }" @click="clearIdx = 1; clearConfirmChoose()">Cancel</button>
          </div>
          <div class="qs2-confirm-hint">← → choose · Enter confirm · Esc cancels</div>
        </div>
      </b-modal>

      <!-- Discard-bill confirmation: shown before Ctrl+W / the tab "×" removes the whole bill. -->
      <b-modal id="qs_discard_confirm" hide-header hide-footer centered size="sm" no-close-on-esc no-close-on-backdrop @shown="onDiscardShown" @hidden="discardConfirmOpen = false">
        <div ref="discardConfirmBox" tabindex="0" class="qs2-confirm"
             @keydown.left.prevent="discardIdx = 0" @keydown.right.prevent="discardIdx = 1"
             @keydown.enter.prevent="discardConfirmChoose" @keydown.esc.prevent="cancelDiscard">
          <div class="qs2-confirm-msg">Discard this bill?</div>
          <div class="qs2-confirm-btns">
            <button type="button" class="qs2-cbtn" :class="{ 'qs2-cbtn-on': discardIdx === 0 }" @click="discardIdx = 0; discardConfirmChoose()">Discard</button>
            <button type="button" class="qs2-cbtn" :class="{ 'qs2-cbtn-on': discardIdx === 1 }" @click="discardIdx = 1; discardConfirmChoose()">Cancel</button>
          </div>
          <div class="qs2-confirm-hint">← → choose · Enter confirm · Esc cancels</div>
        </div>
      </b-modal>



      <!-- ⑤ Search + scan -->
      <div class="qs-searchwrap">
        <div class="qs-search qs2-search">
          <i class="i-Magnifi-Glass qs-search-icon"></i>
          <input ref="searchBox" v-model="search_input" @input="search()"
            @keydown.down.prevent="moveHighlight(1)" @keydown.up.prevent="moveHighlight(-1)"
            @keydown.enter.prevent="onEnter()" @keydown.esc.prevent="searchEsc()"
            class="qs-search-input" placeholder="Search product, SKU or scan barcode…" autocomplete="off" autofocus/>
          <div class="qs-scan-actions">
            <button type="button" class="qs-scan-btn" @click="showScanner()" title="Scan with camera">
              <i class="i-Bar-Code"></i> <span class="qs-scan-label">SCAN</span>
            </button>
            <button v-if="$featureOn('bill_scanner')" type="button" class="qs-scan-btn" @click="openBillScanner()" title="Scan a previous bill with AI">
              <i class="i-Receipt-4"></i> <span class="qs-scan-label">BILL</span>
            </button>
          </div>
        </div>
        <transition name="fade">
          <div v-if="product_filter.length" class="qs-results">
            <button v-for="(p, i) in product_filter" :key="p.id + '_' + p.product_variant_id"
              :ref="'result_' + i" :disabled="isOutOfStock(p)" type="button" class="qs-result"
              :class="{ highlighted: i === highlightIndex, 'qs-result-oos': isOutOfStock(p) }"
              @click="SearchProduct(p)" @mouseenter="highlightIndex = i">
              <span class="qs-result-name">{{ p.name }} <small>{{ p.code }}</small></span>
              <span class="qs-stock" :class="stockClass(p)">{{ stockLabel(p) }}</span>
            </button>
          </div>
        </transition>
      </div>

      <!-- ⑥ Product grid -->
      <div class="qs2-gridwrap">
        <table class="qs2-grid">
          <thead>
            <tr>
              <th class="qs2-c-no">#</th>
              <th class="qs2-c-prod">Product</th>
              <th class="qs2-c-price">Unit Price</th>
              <th class="qs2-c-stock">Stock</th>
              <th class="qs2-c-qty">Qty</th>
              <th class="qs2-c-amount">Amount</th>
              <th class="qs2-c-disc">Discount</th>
              <th class="qs2-c-flat">Flat Discount</th>
              <th class="qs2-c-tax">Tax</th>
              <th class="qs2-c-total">Total</th>
              <th class="qs2-c-rm"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!details.length"><td colspan="11" class="qs2-empty">Cart is empty — search or scan a product to begin.</td></tr>
            <tr v-for="(detail, idx) in details" :key="detail.detail_id"
                :class="{ 'qs-row-sel': selectedDetailId === detail.detail_id }"
                @mouseenter="selectedDetailId = detail.detail_id"
                @click="selectRow(detail.detail_id)">
              <td class="qs2-c-no">{{ idx + 1 }}</td>
              <td class="qs2-c-prod">
                <div class="qs2-pcode2">{{ detail.code }}</div>
                <span class="badge badge-success qs2-pbadge">{{ detail.name }}</span>
              </td>
              <td class="qs2-c-price" data-label="Unit Price">{{ currencySym }} {{ money(detail.Unit_price) }}
                <span v-if="detail.is_wholesale" class="badge badge-info qs2-wbadge" title="Wholesale price">W</span>
              </td>
              <td class="qs2-c-stock" data-label="Stock">
                <span class="badge badge-warning">{{ detail.current }} {{ detail.unitSale }}</span>
              </td>
              <td class="qs2-c-qty" data-label="Qty">
                <div class="qs-stepper">
                  <button type="button" @click.stop="decrement(detail, detail.detail_id)">−</button>
                  <input v-model.number="detail.quantity" @click.stop :ref="'qty_' + detail.detail_id" inputmode="decimal"
                    @keypress="blockNonNumeric" @paste="sanitizeNumericPaste($event, detail, 'quantity')"
                    @keyup="Verified_Qty(detail, detail.detail_id)"
                    @keydown.up.prevent="increment(detail.detail_id)"
                    @keydown.down.prevent="decrement(detail, detail.detail_id)"
                    @keydown.enter.prevent="focusRowField(detail.detail_id, 'amt')"
                    title="↑/↓ change qty, Enter → Amount"/>
                  <button type="button" @click.stop="increment(detail.detail_id)">+</button>
                </div>
                <div v-if="detail.unitSale" class="qs2-unit">{{ detail.unitSale }}</div>
              </td>
              <!-- Amount = editable Unit Price -->
              <td class="qs2-c-amount" data-label="Amount">
                <div class="qs2-amt-line">
                  <span class="qs2-cur">{{ currencySym }}</span>
                  <input class="qs2-cell-input" :ref="'amt_' + detail.detail_id" inputmode="decimal" min="0"
                    v-model.number="detail.Unit_price" @click.stop @input="recalcLine(detail)"
                    @keypress="blockNonNumeric" @paste="sanitizeNumericPaste($event, detail, 'Unit_price')"
                    @keydown.enter.prevent="focusRowField(detail.detail_id, 'disc')"/>
                </div>
                <small class="qs2-cap">× {{ detail.quantity }} = {{ currencySym }} {{ money((detail.Unit_price || 0) * (detail.quantity || 0)) }}</small>
              </td>
              <!-- Discount % -->
              <td class="qs2-c-disc" data-label="Discount">
                <div class="qs2-inp-suffix">
                  <input class="qs2-cell-input" :ref="'disc_' + detail.detail_id" inputmode="decimal" min="0"
                    v-model.number="detail.discount_input" @click.stop @input="recalcLine(detail)"
                    @keypress="blockNonNumeric" @paste="sanitizeNumericPaste($event, detail, 'discount_input')"
                    :disabled="(parseFloat(detail.discount_flat_input) || 0) > 0"
                    @keydown.enter.prevent="discEnterNext(detail)"/>
                  <span class="qs2-suffix">%</span>
                </div>
                <small class="qs2-cap">= {{ currencySym }} {{ money((detail.DiscountNet || 0) * (detail.quantity || 0)) }} total</small>
              </td>
              <!-- Flat Discount -->
              <td class="qs2-c-flat" data-label="Flat Discount">
                <div class="qs2-inp-suffix">
                  <input class="qs2-cell-input" :ref="'flat_' + detail.detail_id" inputmode="decimal" min="0"
                    v-model.number="detail.discount_flat_input" @click.stop @input="recalcLine(detail)"
                    @keypress="blockNonNumeric" @paste="sanitizeNumericPaste($event, detail, 'discount_flat_input')"
                    :disabled="(parseFloat(detail.discount_input) || 0) > 0"
                    @keydown.enter.prevent="focusSearch()"/>
                  <span class="qs2-suffix">{{ currencySym }}</span>
                </div>
                <small class="qs2-cap">per product</small>
              </td>
              <!-- Tax (read-only from product) -->
              <td class="qs2-c-tax" data-label="Tax">
                <div class="qs2-tax-line">
                  <span class="qs2-tax-pct">{{ money(detail.tax_percent || 0) }} %</span>
                  <span class="qs2-tax-method">{{ String(detail.tax_method) === '2' ? 'Incl' : 'Excl' }}</span>
                </div>
                <small class="qs2-cap">= {{ currencySym }} {{ money((detail.taxe || 0) * (detail.quantity || 0)) }}</small>
              </td>
              <td class="qs2-c-total" data-label="Total">{{ currencySym }} {{ money(detail.subtotal) }}</td>
              <td class="qs2-c-rm"><button type="button" class="qs-remove qs2-rm-btn2" @click.stop="confirmRemove(detail)" title="Remove"><i class="i-Close"></i></button></td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- ⑦ Totals bar -->
      <div class="qs2-totalsbar">
        <div class="qs2-adjust">
          <label>Tax
            <span class="qs2-disc-row">
              <input type="number" min="0" v-model.number="sale.tax_rate" @input="sale.tax_type='percent'; CaclulTotal(); rememberAdjust()"/>
              <span class="qs2-unit-btn qs2-unit-static" title="Tax is entered as a percentage">%</span>
            </span>
          </label>
          <label>Discount
            <span class="qs2-disc-row">
              <input type="number" min="0" v-model.number="sale.discount" @input="sale.discount_type='percent'; CaclulTotal(); rememberAdjust()"/>
              <span class="qs2-unit-btn qs2-unit-static" title="Discount is entered as a percentage">%</span>
            </span>
          </label>
          <label>Shipping<input type="number" min="0" v-model.number="sale.shipping" @input="CaclulTotal(); rememberAdjust()"/></label>
        </div>
        <div class="qs2-breakdown">
          <div><span>Subtotal</span><span>{{ money(total) }}</span></div>
          <div><span>Tax</span><span>{{ money(sale.TaxNet) }}</span></div>
          <div><span>Discount</span><span>{{ money(discountShown || 0) }}</span></div>
          <div><span>Shipping</span><span>{{ money(sale.shipping || 0) }}</span></div>
        </div>
        <div class="qs2-grand">
          <span>Grand Total</span>
          <strong>{{ currencySym }} {{ money(GrandTotal) }}</strong>
        </div>
      </div>

      <!-- ⑧a EDIT action bar — shown instead of the payment panel while editing an existing sale.
           Payments are not re-taken here; the server just recomputes paid/due against the new total. -->
      <div v-if="editMode" class="qs2-editbar">
        <span class="qs2-edit-note">Editing invoice #{{ editRef || editId }} — payments stay as they are; the due updates to match the new total.</span>
        <div class="qs2-edit-actions">
          <button type="button" class="qs2-edit-cancel" @click="cancelEdit">Cancel</button>
          <button type="button" class="qs2-edit-save" :disabled="updating || !details.length" @click="updateSale">
            {{ updating ? 'Updating…' : 'Update Sale' }}
          </button>
        </div>
      </div>

      <!-- ⑧ Payment (inline) -->
      <div v-if="!editMode" class="qs2-payment" :class="{ 'is-active': payOpen }">
        <div class="qs2-pay-head">PAYMENT</div>
        <div v-if="!isOnline" class="qs-offline-banner"><i class="i-Wifi"></i> Offline — saved on device, uploads when back online.</div>
        <b-form @submit.prevent="Submit_Payment" class="qs2-pay-row">
          <div class="qs2-pay-field">
            <label>Amount Received</label>
            <input ref="payAmount" type="number" class="qs2-pay-input" :class="{ 'is-short': payShort && !canCredit, 'is-credit': isCredit }" v-model.number="payment.received_amount"
              @focus="payOpen = true" @blur="payOpen = false" placeholder="0"/>
            <small v-if="isCredit" class="qs2-pay-warn qs2-pay-credit">Credit (udhaar): {{ currencySym }} {{ money(creditDue) }} due from {{ customerLabel }}</small>
            <small v-else-if="payShort" class="qs2-pay-warn">Short by {{ currencySym }} {{ money(creditDue) }} — pick a customer (not Walk-in) to put it on credit</small>
          </div>
          <div class="qs2-pay-field">
            <label>{{ isCredit ? 'Due (credit)' : 'Change' }}</label>
            <div class="qs2-change" :class="{ 'qs2-due': isCredit }">{{ currencySym }} {{ money(isCredit ? creditDue : Math.max(0, (payment.received_amount || 0) - GrandTotal)) }}</div>
          </div>
          <div class="qs2-pay-field qs2-pay-method-field">
            <label>Method <kbd class="qs-kbd" :title="'Jump to Method (' + shortcuts.focus_method + ')'">{{ shortcuts.focus_method }}</kbd></label>
            <select ref="payMethod" v-model="payment.Reglement" class="qs2-pay-method" @change="onMethodChange" @keydown.enter.prevent="methodEnter">
              <option v-for="m in paymentMethods" :key="m" :value="m">{{ methodLabel(m) }}</option>
            </select>
          </div>
          <!-- Payment-proof photo(s) queued for THIS bill — sent from the paired phone, or attached
               below. Preview right here in the payment area; click to open full size, × to drop. -->
          <div v-if="proofThumbs.length || mobileProofUrl" class="qs2-pay-field qs2-pay-proof-field">
            <label>Payment Proof</label>
            <div class="qs2-pay-proof-strip">
              <!-- Proof the phone attached to this loaded mobile sale (read-only; auto-saved on Complete Sale). -->
              <span v-if="mobileProofUrl" class="qs2-pay-proof-thumb" title="From the phone sale — saved automatically">
                <a :href="mobileProofUrl" target="_blank" rel="noopener"><img :src="mobileProofUrl" alt="phone payment proof" /></a>
              </span>
              <span v-for="(t, i) in proofThumbs" :key="i" class="qs2-pay-proof-thumb">
                <a :href="t.url" target="_blank" rel="noopener" title="Open full size"><img :src="t.url" alt="payment proof" /></a>
                <button type="button" class="qs2-pay-proof-x" @click="removeProof(i)" title="Remove this proof">&times;</button>
              </span>
            </div>
          </div>
          <button type="submit" ref="payBtn" class="qs2-pay-btn" :class="{ 'qs2-pay-credit-btn': isCredit }" :disabled="paymentProcessing || !details.length || (payShort && !canCredit)">
            <template v-if="isMobileSaleBill && isCredit">COMPLETE SALE • CREDIT {{ currencySym }} {{ money(creditPaidNow) }}, DUE {{ currencySym }} {{ money(creditDue) }}</template>
            <template v-else-if="isMobileSaleBill">COMPLETE SALE • {{ currencySym }} {{ money(GrandTotal) }}</template>
            <template v-else-if="isCredit">CREDIT • PAY {{ currencySym }} {{ money(creditPaidNow) }}, DUE {{ currencySym }} {{ money(creditDue) }}</template>
            <template v-else>PAY {{ currencySym }} {{ money(GrandTotal) }}</template>
            <kbd class="qs-kbd qs-kbd-on-dark">{{ shortcuts.payment }}</kbd>
          </button>
        </b-form>
        <!-- Payment proof photo: let the cashier snap / attach a picture of the payment
             (Easypaisa / JazzCash / bank screenshot, receipt, signed slip) right at checkout.
             Shown for credit sales AND for any non-cash method (Easypaisa / JazzCash / Bank /
             Raast) — cash never needs a proof. On a phone/tablet the camera opens directly.
             Uploaded against the new sale the moment it saves (online only). -->
        <div v-if="showProofPicker && $featureOn('payment_proof')" class="qs2-proof">
          <!-- Take a live photo with the device camera (desktop webcam or phone). -->
          <button type="button" class="qs2-proof-pick" @click="openCamera">
            <i class="i-Camera"></i> {{ isCredit ? 'Take proof photo' : 'Take payment proof photo' }}
          </button>
          <!-- Or attach an existing image / screenshot. -->
          <label class="qs2-proof-pick mb-0">
            <i class="i-Add"></i> Attach image
            <input type="file" accept="image/*" multiple hidden @change="onProofPick" />
          </label>
          <span v-if="proofFiles.length" class="qs2-proof-count">{{ proofFiles.length }} image(s) will be saved with this sale</span>
          <button v-if="proofFiles.length" type="button" class="qs2-proof-clear" @click="proofFiles = []">clear</button>
        </div>
        <!-- Live camera-capture modal for the proof photo. -->
        <camera-capture ref="cam" modal-id="qs_cam" @captured="onCameraCapture" />
        <!-- AI Previous-Bill Scanner: photograph an old bill → review matched products → add to cart. -->
        <bill-scanner ref="billScanner" :products="products_pos" mode="sale"
          :currency-sym="currencySym" @confirm="onBillScanned" @closed="billScanOpen = false" />
        <!-- Pay by QR (manual confirm): the customer scans the shop's QR & pays from their own
             app, the cashier clicks "Payment received" to complete. Shows whenever "Pay by QR"
             is enabled in Settings → POS Settings. In the modal every method (Easypaisa /
             JazzCash / Bank / Raast) is selectable: the chosen method shows its uploaded QR if
             the shop added one, otherwise a "no QR added" message. Confirmation is manual. -->
        <button v-if="payqrAvailable" type="button" class="qs2-payqr-btn"
                :disabled="paymentProcessing || !details.length" @click="openPayQr">
          <i class="i-Qr-Code"></i> Pay by QR
        </button>
        <!-- Wholesale toggle (narrow) + the after-sale "Send invoice on WhatsApp" button beside it. -->
        <div class="qs2-ws-row">
          <label v-if="$featureOn('wholesale')" class="qs2-wholesale qs2-wholesale-pay" :class="{ 'qs2-wholesale-on': wholesaleOn }"
                 title="Tick to sell every item at its wholesale rate; untick to use the normal price">
            <input type="checkbox" v-model="wholesaleOn" @change="onWholesaleToggle" />
            <span class="qs2-wholesale-txt">Sell at Wholesale Rate</span>
            <span class="qs2-wholesale-state">{{ wholesaleOn ? 'ON' : 'OFF' }}</span>
          </label>
          <!-- Appears after a sale completes: open the invoice preview (view on screen, download,
               send to a typed WhatsApp number, or discard the server-stored copy). -->
          <button v-if="lastSale" type="button" class="qs2-wa-dl" @click="openInvoicePdf"
                  title="View this sale's invoice — preview, download, send on WhatsApp, or discard">
            <i class="fa fa-file-pdf-o"></i> View invoice
          </button>
          <!-- Appears after a sale that had a payment-proof photo: download the proof so the
               cashier can send it to the customer (e.g. attach it in WhatsApp). -->
          <button v-if="lastSale && lastSaleHadProof" type="button" class="qs2-wa-dl" @click="downloadLastProof"
                  title="Download this sale's payment-proof photo (then attach it in WhatsApp)">
            <i class="i-Camera"></i> Download proof
          </button>
          <button v-if="lastSale && $featureOn('whatsapp_invoice')" type="button" class="qs2-wa-send" @click="sendLastWhatsApp"
                  title="Send the last sale's invoice to the customer on WhatsApp">
            <i class="fa fa-whatsapp"></i> Send invoice on WhatsApp <kbd class="qs-kbd qs-kbd-on-dark">{{ shortcuts.send_whatsapp }}</kbd>
          </button>
        </div>
        <div class="qs2-quickcash">
          <button type="button" v-for="q in quickCash" :key="q" @click="payment.received_amount = q">{{ q }}</button>
          <button type="button" @click="payment.received_amount = GrandTotal">Exact</button>
          <button type="button" class="qs2-clear" :disabled="!details.length" @click="askClearCart()" :title="'Clear cart (' + shortcuts.clear_cart + ')'">Clear cart <kbd class="qs-kbd">{{ shortcuts.clear_cart }}</kbd></button>
        </div>
      </div>

      <!-- ③ Invoice details — moved BELOW the payment (fill in after taking payment) -->
      <div class="qs2-details-head">Invoice Details <kbd class="qs-kbd" :title="'Jump to customer name (' + shortcuts.invoice_details + ')'">{{ shortcuts.invoice_details }}</kbd></div>
      <div class="qs-invoice-details">
          <div class="qs-field"><span class="qs-label">Customer name</span>
            <input ref="invCustomerName" class="qs-input" v-model="sale.customer_name"
              @keydown.enter.prevent="focusInvoiceField('invPhone')"
              @keydown.esc.prevent="closeInvoiceDetails()" placeholder="Enter customer name"/></div>
          <div class="qs-field"><span class="qs-label">Phone</span>
            <input ref="invPhone" class="qs-input" v-model="sale.customer_phone"
              @keydown.enter.prevent="focusInvoiceField('invAddress')"
              @keydown.esc.prevent="closeInvoiceDetails()" placeholder="Enter phone"/></div>
          <div class="qs-field"><span class="qs-label">Address</span>
            <input ref="invAddress" class="qs-input" v-model="sale.customer_address"
              @keydown.enter.prevent="focusInvoiceField('invNote')"
              @keydown.esc.prevent="closeInvoiceDetails()" placeholder="Enter address"/></div>
          <div class="qs-field qs-wide"><span class="qs-label">Note</span>
            <input ref="invNote" class="qs-input" v-model="sale.note"
              @keydown.enter.prevent="noteEnter()"
              @keydown.esc.prevent="closeInvoiceDetails()" placeholder="Note (prints on invoice)"/></div>
          <!-- Save the typed name/phone/address as a REAL customer when the sale is taken. When
               ticked, Name + Phone are required (a permanent customer needs both). -->
          <div class="qs-field qs-wide qs-savecust">
            <label class="qs-savecust-lbl">
              <input type="checkbox" v-model="sale.save_customer" />
              <span>Save as a new customer</span>
              <small v-if="sale.save_customer" class="qs-savecust-hint">— Name &amp; Phone required</small>
            </label>
          </div>
      </div>
    </div>

    <!-- Set-wholesale-rate modal: opens when "Sell at Wholesale Rate" is ticked and one or
         more cart items have no wholesale rate saved yet. Enter the rate here and Done writes
         it back to the product so it's used now and on every future sale. -->
    <b-modal id="qs_wholesale_setup" size="lg" title="Set wholesale rate" hide-footer
             @hide="onWholesaleModalHide">
      <p class="qs-ws-hint">These products don't have a wholesale rate yet. Enter one for each
        (leave blank to skip) — it will be saved on the product and applied now.</p>
      <table class="qs-ws-table">
        <thead>
          <tr><th>Product</th><th>Current price</th><th>Wholesale price</th><th>Min qty <small>(optional)</small></th></tr>
        </thead>
        <tbody>
          <tr v-for="row in wholesaleSetupRows" :key="row.detail_id">
            <td>
              <div class="qs-ws-name">{{ row.name }}</div>
              <div class="qs-ws-code">{{ row.code }}</div>
            </td>
            <td class="qs-ws-cur">{{ currencySym }} {{ money(row.current) }}</td>
            <td>
              <div class="qs-ws-inp">
                <span>{{ currencySym }}</span>
                <input type="number" min="0" step="any" v-model.number="row.price"
                       placeholder="0.00" @keydown.enter.prevent="saveWholesaleRates"/>
              </div>
            </td>
            <td>
              <input class="qs-ws-qty" type="number" min="0" step="any" v-model.number="row.qty" placeholder="—"/>
            </td>
          </tr>
        </tbody>
      </table>
      <div class="qs-ws-actions">
        <button type="button" class="qs-ws-cancel" @click="$bvModal.hide('qs_wholesale_setup')">Cancel</button>
        <button type="button" class="qs-ws-done" :disabled="wholesaleSaving" @click="saveWholesaleRates">
          {{ wholesaleSaving ? 'Saving…' : 'Done' }}
        </button>
      </div>
    </b-modal>

    <!-- Pay by QR (manual confirm) modal: shows a QR of the shop's payment number + the amount.
         Customer scans & pays in their own app; cashier confirms with "Payment received". -->
    <b-modal id="qs_payqr" size="md" title="Pay by QR" hide-footer centered @hidden="payqrMethod = ''">
      <div class="qs-payqr">
        <div class="qs-payqr-methods" v-if="payqrMethodList.length > 1">
          <button type="button" v-for="m in payqrMethodList" :key="m.key"
                  class="qs-payqr-tab" :class="{ active: payqrMethod === m.key }"
                  @click="payqrMethod = m.key">{{ m.label }}</button>
        </div>
        <div class="qs-payqr-amount">{{ currencySym }} {{ money(GrandTotal) }}</div>
        <!-- The selected method's uploaded QR image, if the shop added one. -->
        <div class="qs-payqr-box" v-if="payqrImage">
          <img :src="payqrImage" class="qs-payqr-img" alt="Payment QR"/>
        </div>
        <!-- No QR uploaded for the selected method → show a message instead of a blank box. -->
        <div class="qs-payqr-msg" v-else>
          <i class="i-Qr-Code"></i>
          <p>No QR code has been added for <strong>{{ payqrCurrentLabel }}</strong> yet.</p>
          <p class="qs-payqr-msg-sub">Add one in Settings → POS Settings → Pay by QR, or pick another method above.</p>
        </div>
        <div class="qs-payqr-num" v-if="payqrValue">
          <span class="qs-payqr-label">{{ payqrCurrentLabel }}</span>
          <strong>{{ payqrValue }}</strong>
        </div>
        <p class="qs-payqr-hint" v-if="payqrImage || payqrValue">
          Ask the customer to scan the QR<template v-if="payqrValue"> (or use the number above)</template> and pay
          <strong>{{ currencySym }} {{ money(GrandTotal) }}</strong> from their app.
          Confirm you received it, then complete the sale.
        </p>
        <div class="qs-payqr-actions">
          <button type="button" class="qs-payqr-cancel" @click="$bvModal.hide('qs_payqr')">Cancel</button>
          <!-- Disabled for a method that has neither a QR image nor a number set up. -->
          <button type="button" class="qs-payqr-confirm"
                  :disabled="paymentProcessing || !details.length || (!payqrImage && !payqrValue)"
                  @click="confirmPayQr">Payment received — complete sale</button>
        </div>
      </div>
    </b-modal>

    <!-- Camera scanner modal -->
    <b-modal id="qs_scan" size="md" title="Scan barcode" hide-footer @hidden="scanning = false">
      <qrcode-scanner v-if="scanning" :qrbox="250" :fps="10" style="width:100%" @result="onScan"/>
      <p class="text-muted small mt-2 mb-0">Point the camera at the product barcode. A hardware scanner also works directly in the search box.</p>
    </b-modal>

    <!-- Remove-item confirmation (declared modal — reliable like pay_modal; the OK
         button is auto-focused so Enter = Remove, Esc = Keep). -->
    <b-modal id="qs_confirm_remove" title="Remove item" centered
             @shown="onRemoveShown" @hidden="removeConfirming = false">
      <p class="mb-0">Remove "<strong>{{ pendingRemove ? pendingRemove.name : 'this item' }}</strong>" from the sale?</p>
      <p class="qs-confirm-hint"><i class="i-Keyboard"></i> Use ← / → to choose, Enter to confirm.</p>
      <template #modal-footer>
        <button type="button" ref="keepBtn"
                class="btn btn-outline-secondary qs-choice"
                :class="{ 'qs-choice-active': removeChoice === 'keep' }"
                @click="keepRemove"
                @focus="removeChoice = 'keep'"
                @keydown.left.prevent="pickRemoveChoice('keep')"
                @keydown.right.prevent="pickRemoveChoice('remove')"
                @keydown.enter.prevent="applyRemoveChoice">Keep</button>
        <button type="button" ref="removeBtn"
                class="btn btn-danger qs-choice"
                :class="{ 'qs-choice-active': removeChoice === 'remove' }"
                @click="performRemoveAndClose"
                @focus="removeChoice = 'remove'"
                @keydown.left.prevent="pickRemoveChoice('keep')"
                @keydown.right.prevent="pickRemoveChoice('remove')"
                @keydown.enter.prevent="applyRemoveChoice">Remove</button>
      </template>
    </b-modal>

    <!-- After-sale invoice PDF: preview on screen, download, send the invoice to a TYPED WhatsApp
         number, share the real file (where supported), or discard the server-stored copy. -->
    <b-modal id="qs_invoice_pdf" size="lg" title="Invoice PDF" centered hide-footer
             @hidden="onInvoicePdfHidden">
      <div v-if="invoicePdf.loading" class="text-center py-4">Preparing invoice…</div>
      <div v-else>
        <iframe v-if="invoicePdf.url" :src="invoicePdf.url" title="Invoice preview"
                style="width:100%;height:58vh;border:1px solid #e3e7ea;border-radius:8px;background:#fff;"></iframe>
        <div v-else class="text-danger py-3">Could not load the invoice PDF.</div>

        <!-- Send the invoice to a number the cashier types -->
        <div v-if="$featureOn('whatsapp_invoice')" style="margin-top:14px;">
          <span class="qs-label">Send to WhatsApp number</span>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:4px;">
            <input class="qs-input" style="max-width:220px;" v-model="invoicePdf.phone" inputmode="tel"
                   placeholder="e.g. 03001234567" @keydown.enter.prevent="sendInvoiceWhatsAppNumber" />
            <button type="button" class="qs2-wa-send" @click="sendInvoiceWhatsAppNumber">
              <i class="fa fa-whatsapp"></i> Send on WhatsApp
            </button>
          </div>
          <small class="text-muted">Opens the WhatsApp chat with the invoice message. Attach the downloaded PDF, or tap “Share file”.</small>
        </div>

        <!-- Actions -->
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:16px;">
          <button type="button" class="btn btn-outline-secondary btn-sm" @click="downloadInvoicePdf">
            <i class="i-Download"></i> Download
          </button>
          <button v-if="invoicePdf.canShare" type="button" class="btn btn-outline-primary btn-sm" @click="shareInvoicePdf">
            <i class="fa fa-share-alt"></i> Share file
          </button>
          <span style="flex:1 1 auto;"></span>
          <template v-if="!invoicePdf.confirmDiscard">
            <button type="button" class="btn btn-outline-danger btn-sm" @click="invoicePdf.confirmDiscard = true">
              <i class="fa fa-trash"></i> Discard
            </button>
          </template>
          <template v-else>
            <span class="text-muted" style="font-size:13px;">Delete the saved copy?</span>
            <button type="button" class="btn btn-danger btn-sm" @click="discardInvoicePdf">Yes, delete</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" @click="invoicePdf.confirmDiscard = false">No</button>
          </template>
        </div>
      </div>
    </b-modal>

  </div>
</template>

<script>
import axios from "axios";
import NProgress from "nprogress";
// Offline mode (Phase 3): local outbox + 90-day window check.
import offlineDb from "../../../../offline/offlineDb";
import offlineOps from "../../../../offline/offlineOps";
import serverSpool from "../../../../offline/serverSpool";
import { drainOutbox } from "../../../../offline/syncEngine";
import { withinOfflineWindow } from "../../../../offline/refCache";
// Invoice-number pre-allocation: real numbers for offline sales.
import * as numberPool from "../../../../offline/numberPool";
import { openWhatsApp } from "../../../../utils/whatsapp";
import CameraCapture from "../credit/CameraCapture.vue";
import BillScanner from "../../../../components/BillScanner.vue";
import InvoicePos from "./InvoicePOS.vue";

const STORAGE_KEY = "quick_sale_bills_v1";

export default {
  metaInfo: { title: "Sale" },
  components: { CameraCapture, BillScanner, "invoice-pos": InvoicePos },
  data() {
    return {
      bills: [],
      activeIndex: 0,
      mobileSalePending: 0,   // phone "Sell here" sales waiting for cashier approval (feature-gated)
      mobileSales: { list: [], busy: false },   // pending mobile sales shown in the "load into cart" popup
      billScanOpen: false,    // a Bill Scanner review modal is open (manual or pushed from the phone)
      // EDIT MODE: when Quick Sale is opened with ?edit=<id>, it loads that existing sale into a
      // single bill and the primary action becomes "Update Sale" (PUT sales/{id}) instead of a
      // new POS sale. editRef holds the invoice number for the header badge.
      editId: null,
      editRef: "",
      updating: false,
      // Sticky order-level adjustments: Tax / Discount / Shipping (and their %/PKR modes)
      // carry over to every NEW bill so they stay constant across many bills. Still fully
      // editable per bill — changing them on any bill updates these defaults (rememberAdjust).
      adjustDefaults: { tax_rate: 0, tax_type: "percent", discount: 0, discount_type: "percent", shipping: 0 },
      clients: [],
      // Inline "add customer" popup.
      newCustomer: { name: "", phone: "", email: "", adresse: "", customer_type: "retail" },
      savingCustomer: false,
      confirmIdx: 0,   // discard-confirm selection: 0 = Discard, 1 = Keep editing
      newCustOpen: false,   // add-customer popup open (page shortcuts dismiss it)
      confirmOpen: false,   // discard-confirm popup open
      proofFiles: [],       // proof images for the ACTIVE bill (picked here or pushed from the phone) — uploaded after save
      billProofs: {},       // bill.id → File[] : proofs held for NON-active bills so each bill keeps its own (not persisted — File objects)
      lastSale: null,       // { id } of the just-completed sale — enables the Send-via-WhatsApp button
      lastSaleHadProof: false, // true when the just-completed sale had a payment-proof photo (shows "Download proof")
      // "View invoice" preview modal: stored-copy preview + download/share + send-to-typed-number + discard.
      invoicePdf: { open: false, loading: false, url: null, file: null, canShare: false, phone: "", message: "", confirmDiscard: false },
      clearIdx: 0,          // clear-cart confirm selection: 0 = Clear, 1 = Cancel
      clearConfirmOpen: false,  // clear-cart confirm popup open
      discardIdx: 0,            // discard-bill confirm selection: 0 = Discard, 1 = Cancel
      discardConfirmOpen: false,  // discard-bill confirm popup open
      discardTarget: 0,           // which bill index the discard-confirm will remove
      // "Pay due" popup (settle a customer's balance from the pending-credit list).
      payDue: { client_id: null, name: "", due: 0, amount: 0, Reglement: "cash", notes: "" },
      payingDue: false,
      dues: [],              // customers with a pending credit balance (from clients_pending_dues)
      duesLoading: false,    // spinner while the pending-credit list loads
      warehouses: [],
      accounts: [],
      defaultWarehouse: "",
      defaultClient: "",
      products_pos: [],
      offlineStockDeltas: {},   // per-product net offline stock change (sales − / purchases +)
      product_filter: [],
      highlightIndex: -1,
      product: {},
      search_input: "",
      timer: null,
      load_product: true,
      total: 0,
      GrandTotal: 0,
      discountShown: 0,   // order-level discount as a currency amount (for the summary row)
      paymentProcessing: false,
      scanning: false,
      showDetails: false,
      payment: { Reglement: "cash", amount: 0, received_amount: "", account_id: "", notes: "" },
      // ---- keyboard shortcuts (resolved server-side: config -> company -> user) ----
      //
      // SOURCE OF TRUTH = the runtime-resolved map from GET /api/quick_sale/shortcuts,
      // which itself comes from config/shortcuts.php merged with company + user DB
      // overrides. That resolved map REPLACES this object on mount (see loadShortcuts()).
      //
      // The literals below are ONLY a DEFENSIVE FALLBACK, used solely if the API call
      // fails (offline / server error) so the screen still has working keys, and to
      // avoid a blank hint legend during the ~200ms before the API responds.
      //
      // DO NOT:
      //   - treat these values as authoritative or read them as "the shortcut config",
      //   - branch shortcut LOGIC on these literals (the dispatcher keys off keyToAction,
      //     which is rebuilt from whatever `shortcuts` currently holds — see runAction()),
      //   - edit these to change a company/user binding (that is done via Settings/API,
      //     with NO rebuild). Only touch them if the config/shortcuts.php DEFAULTS change,
      //     purely to keep this offline fallback in sync.
      shortcuts: {
        new_sale: "F2", product_search: "F3", customer_search: "F4",
        hold_bill: "F7", held_bills: "F6", payment: "CTRL+P", confirm: "ENTER", cancel: "ESC",
        open_quick_sale: "CTRL+Q", invoice_details: "CTRL+I",
        focus_customer_name: "CTRL+X", focus_phone: "ALT+P", focus_address: "ALT+A", focus_note: "ALT+S",
        new_customer: "ALT+N", focus_method: "CTRL+M",
        clear_cart: "ALT+C", discard_bill: "ALT+W", send_whatsapp: "ALT+I",
        return_sale: "CTRL+ALT+R",
      },
      keyToAction: {},   // reverse lookup, rebuilt whenever `shortcuts` changes
      payOpen: false,    // whether the payment modal is open (affects confirm/cancel)
      payArmed: false,   // set after Note+Enter closes the panel; next Enter opens payment
      removeConfirming: false,  // remove-item confirmation open: page shortcuts stand down
      removeChoice: 'remove',   // highlighted button in the remove dialog (←/→ to switch)
      pendingRemove: null,      // the cart line awaiting remove confirmation
      QTY_MIN: 0.001,           // smallest sellable quantity (decimal products); never 0/negative
      selectedDetailId: null,  // currently selected cart row (for Esc = remove)
      wholesaleSetupRows: [],  // cart lines (missing a wholesale rate) shown in the set-rate modal
      wholesaleSaving: false,  // Done button busy flag while rates are written to the backend
      payGateOpen: false,      // the set-rate popup was opened AT PAYMENT time (resume pay after)
      wholesalePayChecked: false, // the current cart's missing rates have been reviewed at pay time
      lastAddedId: null,       // detail_id of the just-added row (cursor drops into its Qty)
      // Pay-by-QR (manual confirm) settings, loaded with the POS reference data (cached offline).
      posPay: { enabled: 0, easypaisa: "", jazzcash: "", bank: "", raast: "", default_method: "easypaisa",
                easypaisa_img: "", jazzcash_img: "", bank_img: "", raast_img: "" },
      payqrMethod: "",         // method currently shown in the Pay-by-QR modal
      // Sales popup (Alt+R): search/filter any sale → Print / Return / Ignore.
      salesLookup: {
        open: false, loading: false, rows: [], total: 0,
        search: "", date: "", payment: "", page: 1, limit: 10, timer: null,
      },
      // Inline return popup (2nd popup): set per-item return qty → submit a real return,
      // OR add replacement/new items to turn it into a one-screen EXCHANGE (pos/exchange).
      returnPopup: {
        open: false, loading: false, submitting: false, confirm: false,
        saleId: null, saleRef: "", details: [], sale_return: {}, grand: 0,
        // Exchange state: new items being sold back + the net settlement method/account.
        exItems: [], exSearch: "", exResults: [], exHighlight: -1, exMethod: "cash", exAccount: "",
        exPayNow: null,   // amount the customer pays now toward a positive net (null = full net)
        allowClose: false, // set true after a confirmed discard or a successful submit (skips the guard)
      },
      // Combined exchange receipt (shown after a successful exchange): returned (−) + bought (+) + money.
      exReceipt: { open: false, ref: "", date: "", returned: [], bought: [], R: 0, N: 0, net: 0, direction: "none", payNow: 0, remaining: 0, refund: 0, method: "cash" },
      // Thermal/A4 invoice print popup (reuses the shared InvoicePOS component).
      // `paper` lets the cashier pick the size right here (defaults to the shop's setting).
      printInv: { loading: false, invoice_pos: {}, pos_settings: {}, paper: "A4" },
      allowNegativeStock: false,   // shop setting: sell past available stock (stock may go negative)
    };
  },
  computed: {
    details() { return this.bills.length ? this.bills[this.activeIndex].details : []; },
    sale() { return this.bills.length ? this.bills[this.activeIndex].sale : {}; },
    // ---- Exchange (return popup) totals ----
    // N = value of the new items; Net = N − R (R = returnPopup.grand). >0 collect, <0 refund.
    exNewTotal() {
      return parseFloat((this.returnPopup.exItems.reduce((s, it) => s + this.exLineTotal(it), 0)).toFixed(2));
    },
    exNet() {
      return parseFloat((this.exNewTotal - (parseFloat(this.returnPopup.grand) || 0)).toFixed(2));
    },
    // Valid to process: at least one new item, every new line qty > 0, and something is actually
    // moving (items returned and/or sold). A pure even-swap with no returns is still allowed.
    exValid() {
      if (!this.returnPopup.exItems.length) return false;
      return this.returnPopup.exItems.every(it => (parseFloat(it.quantity) || 0) > 0);
    },
    // For a positive net (customer owes): how much they pay NOW. Blank = the full net. Clamped 0..net.
    exPayNowVal() {
      const net = this.exNet;
      if (net <= 0) return 0;
      const v = this.returnPopup.exPayNow;
      if (v === null || v === "" || isNaN(parseFloat(v))) return net;
      return Math.max(0, Math.min(parseFloat(v), net));
    },
    // Remaining the customer still owes after paying now (goes onto their account as a due).
    exRemaining() {
      return this.exNet > 0 ? parseFloat((this.exNet - this.exPayNowVal).toFixed(2)) : 0;
    },
    // TRUE when this screen is editing an existing sale (opened with ?edit=<id>).
    editMode() { return !!this.editId; },
    itemCount() { return this.details.reduce((n, d) => n + (parseFloat(d.quantity) || 0), 0); },
    // TRUE when the cashier has typed an Amount Received that is LESS than the total
    // due. An EMPTY field means "pay exact" (matches Submit_Payment's `received || Grand`),
    // so it is NOT short — only a typed, too-small value blocks the sale.
    payShort() {
      const g = parseFloat(this.GrandTotal) || 0;
      if (g <= 0) return false;
      const raw = this.payment.received_amount;
      const r = (raw === "" || raw === null || raw === undefined) ? g : (parseFloat(raw) || 0);
      return r < g - 1e-6;
    },
    // CREDIT SALE (udhaar) support. A sale can be completed with a partial — or zero —
    // payment; the unpaid balance is recorded against the customer as a due. That only
    // makes sense for a NAMED customer: a Walk-in has no ledger to owe against, so a short
    // payment is allowed on credit ONLY when a real (non-default) customer is selected.
    canCredit() {
      // Gated: when the shop's "Credit / Udhaar sales" feature is OFF, a short payment is never
      // allowed on credit → the cashier must take full payment.
      if (!this.$featureOn('credit_sale')) return false;
      // A credit sale needs a real customer to owe against. That's either a customer already
      // SELECTED (not Walk-in), OR one about to be CREATED from the Invoice Details (name + phone +
      // "Save as a new customer") — the customer is created & attached before the sale is recorded.
      // A plain Walk-in with no new-customer has no ledger, so credit stays blocked.
      const realCustomer = !!this.sale.client_id && String(this.sale.client_id) !== String(this.defaultClient);
      return realCustomer || this.willCreateCustomer;
    },
    // TRUE when the cashier has filled the Invoice Details to create a new customer: "Save as a new
    // customer" ticked WITH both a name and a phone. This lets a credit sale proceed by creating the
    // customer first (saveInvoiceCustomerThenPay), instead of being blocked for being Walk-in.
    willCreateCustomer() {
      return !!this.sale.save_customer
        && (this.sale.customer_name || "").trim() !== ""
        && (this.sale.customer_phone || "").trim() !== "";
    },
    // The bill currently shown in the cart.
    activeBill() { return this.bills[this.activeIndex] || null; },
    // TRUE when this bill was loaded from a phone "Sell here" sale → the PAY button reads "Complete Sale".
    isMobileSaleBill() { return !!(this.activeBill && this.activeBill._mobileSaleId); },
    // TRUE when this sale will complete on credit: the cashier typed less than the total
    // AND a creditable customer is selected. Drives the Due display and the PAY button.
    isCredit() { return this.payShort && this.canCredit; },
    // Outstanding balance that becomes the customer's due on a credit sale. An empty
    // Amount Received field means "pay exact" (no due), matching payShort.
    creditDue() {
      const g = parseFloat(this.GrandTotal) || 0;
      const raw = this.payment.received_amount;
      const r = (raw === "" || raw === null || raw === undefined) ? g : (parseFloat(raw) || 0);
      return Math.max(0, g - r);
    },
    // Amount actually collected now on a credit sale (received, capped at the total).
    creditPaidNow() {
      const g = parseFloat(this.GrandTotal) || 0;
      const raw = this.payment.received_amount;
      const r = (raw === "" || raw === null || raw === undefined) ? g : (parseFloat(raw) || 0);
      return Math.max(0, Math.min(r, g));
    },
    // Display name of the selected customer (for the credit/udhaar message).
    customerLabel() {
      const c = (this.clients || []).find(x => String(x.id) === String(this.sale.client_id));
      if (c) return c.name;
      // No real customer selected yet, but if one is about to be created from the Invoice Details,
      // show that typed name in the credit message instead of a generic "customer".
      const typed = (this.sale.customer_name || "").trim();
      return typed || "customer";
    },
    // Grand total owed across all customers with a pending credit balance.
    duesTotal() { return this.dues.reduce((s, c) => s + (parseFloat(c.due) || 0), 0); },
    // Only show the "Pending credit" button to users who may view customers (the API
    // authorizes on Client view). Missing permission list (super-admin) => allowed.
    canViewDues() {
      const p = this.$store.getters.currentUserPermissions;
      return !p || !p.length || p.includes("Customers_view");
    },
    quickCash() {
      const g = Math.ceil(this.GrandTotal);
      const set = new Set();
      [g, Math.ceil(g / 5) * 5, Math.ceil(g / 10) * 10, Math.ceil(g / 50) * 50, Math.ceil(g / 100) * 100]
        .forEach(v => { if (v > 0) set.add(v); });
      return Array.from(set).slice(0, 4);
    },
    // Live connectivity from the offline store (Phase 2 heartbeat).
    isOnline() { return this.$store.getters["offline/isOnline"]; },
    // Per-company offline toggle (from GetUserAuth). Missing/undefined → enabled.
    offlineEnabled() {
      const u = this.$store.getters.currentUser;
      if (!u || u.offline_enabled === undefined || u.offline_enabled === null) return true;
      return !!u.offline_enabled;
    },
    // Payment methods offered in the Method dropdown. The old generic transfer/check/other
    // were replaced by the real wallet/bank methods the shop uses (Easypaisa / JazzCash /
    // Bank / Raast) — these pair with the Pay-by-QR flow and are stored as a plain string.
    // All work offline too (manual confirmation, no online verification). "credit" is the
    // udhaar / pay-later method — selecting it records the whole sale as the customer's due.
    paymentMethods() {
      return ["cash", "easypaisa", "jazzcash", "bank", "raast", "credit"];
    },
    // TRUE when the selected method is a non-cash wallet/bank transfer where a payment
    // screenshot / receipt proof makes sense (Easypaisa / JazzCash / Bank / Raast). Cash
    // is excluded — it never needs a proof photo.
    proofMethod() {
      return ["easypaisa", "jazzcash", "bank", "raast"].includes(this.payment.Reglement);
    },
    // Show the "Capture payment proof" picker for credit sales (existing behaviour) OR for
    // any non-cash payment method on a sale that has items. Drives the picker in the template.
    showProofPicker() {
      return !!this.details.length && (this.isCredit || this.proofMethod);
    },
    // Preview thumbnails of the proof photos queued for the ACTIVE bill. One object-URL per File,
    // cached on a non-reactive Map so re-renders don't leak (URLs released when the sale completes).
    proofThumbs() {
      if (!this._proofUrls) this._proofUrls = new Map();
      return (this.proofFiles || []).map((f) => {
        if (!this._proofUrls.has(f)) {
          try { this._proofUrls.set(f, URL.createObjectURL(f)); } catch (e) { this._proofUrls.set(f, ""); }
        }
        return { file: f, url: this._proofUrls.get(f) };
      });
    },
    // Proof photo the phone attached to a LOADED mobile sale (read-only; auto-saved on completion).
    mobileProofUrl() { return (this.activeBill && this.activeBill._mobileProofUrl) || ""; },
    // Bumped when queued offline sales finish uploading (see offline store).
    offlineSyncCompletedAt() { return this.$store.getters["offline/offlineSyncCompletedAt"]; },
    // Bumped when the server REFUSES queued offline sales (offline disabled for company).
    offlineSyncRejectedAt() { return this.$store.getters["offline/offlineSyncRejectedAt"]; },
    // Currency symbol for the header/totals (falls back to blank if not set on the user).
    currencySym() { const u = this.$store.getters.currentUser; return (u && u.currency) ? u.currency : ""; },
    // --- Invoice print (map sales_print_invoice payload → the shared InvoicePOS component props) ---
    invoicePosSale() {
      const s = (this.printInv.invoice_pos && this.printInv.invoice_pos.sale) ? this.printInv.invoice_pos.sale : {};
      return Object.assign({}, s, {
        TaxNet: (s.taxe !== undefined && s.taxe !== null) ? s.taxe : (s.TaxNet || 0),
        due: Math.max(0, (parseFloat(s.GrandTotal) || 0) - (parseFloat(s.paid_amount) || 0)),
      });
    },
    invoiceCompany() {
      const st = (this.printInv.invoice_pos && this.printInv.invoice_pos.setting) ? this.printInv.invoice_pos.setting : {};
      return { name: st.CompanyName || "", address: st.CompanyAdress || "", phone: st.CompanyPhone || "", logo: st.logo || "", subtitle: st.footer || "" };
    },
    // Invoice # shown in the header. The real Ref is assigned by the server on save, so this
    // is a friendly placeholder (kept non-consuming so it never eats a pooled number).
    invoicePreview() { return this.isOnline ? "Auto (on save)" : "Offline #"; },
    // customer_type of the currently-selected customer ('retail' | 'wholesale' | '').
    selectedClientType() {
      const c = (this.clients || []).find(x => String(x.id) === String(this.sale.client_id));
      return c ? (c.customer_type || "retail") : "";
    },
    // The wholesale toggle, stored per-bill on sale.wholesale so held bills keep their own
    // pricing mode. Setting it flips the active bill's flag; repriceCart (bound to @change)
    // then re-prices the cart. wholesalePricing reads this single flag.
    wholesaleOn: {
      get() { return !!(this.sale && this.sale.wholesale); },
      set(v) { if (this.bills.length) this.$set(this.bills[this.activeIndex].sale, "wholesale", !!v); },
    },
    // Effective pricing mode used for the ?wholesale flag on product fetches.
    wholesalePricing() { return this.wholesaleOn; },

    // ---------- Pay by QR (manual confirm) ----------
    // ALL payment methods are selectable in the modal so the cashier can pick any one. The
    // selected method shows its uploaded QR image if the shop added one; if it has no QR, the
    // modal shows a short "no QR added" message instead (see payqrImage / the modal template).
    payqrMethodList() {
      return [
        { key: "easypaisa", label: "Easypaisa" },
        { key: "jazzcash",  label: "JazzCash" },
        { key: "bank",      label: "Bank account" },
        { key: "raast",     label: "Raast" },
      ];
    },
    // Show the button whenever Pay by QR is enabled in POS Settings (even if not every method
    // has a QR yet — methods without one just show the message when selected).
    payqrAvailable() { return !!this.posPay.enabled && this.$featureOn('payqr'); },
    // The method the modal is currently showing (falls back to the shop's default / first).
    payqrCurrentKey() {
      if (this.payqrMethod && this.payqrMethodList.some(m => m.key === this.payqrMethod)) return this.payqrMethod;
      const def = this.posPay.default_method;
      if (def && this.payqrMethodList.some(m => m.key === def)) return def;
      return this.payqrMethodList.length ? this.payqrMethodList[0].key : "";
    },
    payqrCurrentLabel() {
      const m = this.payqrMethodList.find(x => x.key === this.payqrCurrentKey);
      return m ? m.label : "";
    },
    // The raw payment number for the current method (shown as text + encoded in the fallback QR).
    payqrValue() { return this.payqrCurrentKey ? (this.posPay[this.payqrCurrentKey] || "") : ""; },
    // The shop-uploaded QR image URL for the current method, if any — shown instead of a
    // system-generated QR when present.
    payqrImage() { return this.payqrCurrentKey ? (this.posPay[this.payqrCurrentKey + "_img"] || "") : ""; },
    // What the QR actually encodes: the number plus the amount + label as a human-readable
    // helper, so a plain camera scan shows everything the customer needs to pay manually.
    payqrQrText() {
      if (!this.payqrValue) return "";
      return this.payqrCurrentLabel + ": " + this.payqrValue +
        "\nAmount: " + this.currencySym + " " + this.money(this.GrandTotal);
    },
  },
  watch: {
    bills: { handler() { this.persist(); }, deep: true },
    activeIndex() { this.persist(); },
    // Auto-hide the "Send invoice on WhatsApp" button the moment the NEXT sale begins
    // (first product added to the fresh cart), so it only shows right after a completed sale.
    "details.length"(n) {
      if (n > 0 && this.lastSale) this.lastSale = null;
    },
    // When we come back online and the queued sales have uploaded, refresh the live
    // product stock so the screen reflects the sales that just synced.
    offlineSyncCompletedAt() {
      if (!this.isOnline) return;
      this.loadProducts();
      this.CaclulTotal();
      const n = this.$store.getters["offline/offlineLastSyncedCount"] || 0;
      if (n > 0) this.makeToast("success", n + " offline sale(s) uploaded — stock refreshed.", "Back online");
    },
    // The server refused queued offline sales (offline mode is disabled for this company).
    // Warn the cashier — those sales did NOT go through and were removed from the queue.
    offlineSyncRejectedAt() {
      const n = this.$store.getters["offline/offlineSyncRejectedCount"] || 0;
      const msg = this.$store.getters["offline/offlineSyncRejectedMsg"] || "Offline sale rejected.";
      if (n > 0) this.makeToast("danger", n + " offline sale(s) rejected — " + msg, "Offline disabled");
    },
    // On reconnect: top up the invoice-number pool AND refresh live reference data +
    // product stock. This replaces any cached data that was shown during an offline boot
    // (when we start from the persisted offline state) with the real server figures.
    isOnline(v) {
      if (v) {
        this.refillNumberPool();
        this.GetElementsPos();
        this.loadProducts();
      }
    },
  },
  methods: {
    // ---------- bills (hold / multi-bill) ----------
    emptyBill(label) {
      // Seed the order-level adjustments from the sticky defaults so a new bill keeps the
      // same Tax / Discount / Shipping (and their %/PKR modes) as the last one used.
      const a = this.adjustDefaults || {};
      return {
        id: Date.now() + "_" + Math.floor(Math.random() * 1e6),
        label: label || ("Bill " + (this.bills.length + 1)),
        details: [],
        sale: { warehouse_id: this.defaultWarehouse, client_id: this.defaultClient,
                tax_rate: a.tax_rate || 0, tax_type: "percent",      // Tax is percentage-only (no PKR toggle)
                discount: a.discount || 0, discount_type: "percent", // Discount is percentage-only (no PKR toggle)
                shipping: a.shipping || 0, notes: "", TaxNet: 0,
                customer_name: "", customer_phone: "", customer_address: "", note: "", wholesale: false,
                save_customer: false, _customer_saved: false },
      };
    },
    // Snapshot the active bill's Tax / Discount / Shipping (+ modes) as the sticky defaults
    // for future bills. Called whenever the cashier edits those fields or flips a %/PKR toggle.
    rememberAdjust() {
      const s = this.sale || {};
      this.adjustDefaults = {
        tax_rate: parseFloat(s.tax_rate) || 0,
        tax_type: s.tax_type === "amount" ? "amount" : "percent",
        discount: parseFloat(s.discount) || 0,
        discount_type: s.discount_type === "amount" ? "amount" : "percent",
        shipping: parseFloat(s.shipping) || 0,
      };
      this.persist();
    },
    newBill() { if (this.editMode) return; this.bills.push(this.emptyBill()); this.switchBill(this.bills.length - 1); },
    holdBill() { if (this.editMode) return; this.newBill(); this.makeToast("info", "Bill held. Started a new bill.", "Hold"); },

    // ---------- EDIT an existing sale (opened with ?edit=<id>) ----------
    // Load the sale via the SAME endpoint the old Edit Sale screen uses, and map it into the
    // single Quick Sale bill: order-level tax/discount/shipping (with the %/PKR mode derived),
    // the customer, and each line (price, qty, per-line discount, tax). Saving later goes through
    // the proven PUT sales/{id} update path (reverses old stock → applies new, keeps the invoice).
    async loadForEdit(id) {
      if (!this.isOnline) {
        this.makeToast("warning", "Editing a sale needs an internet connection.", "Offline");
        this.$router.push({ name: "index_sales" });
        return;
      }
      this.editId = id;
      try {
        const res = await axios.get("sales/" + id + "/edit");
        const d = res.data || {};
        const so = d.sale || {};
        this.editRef = so.Ref || id;
        if (Array.isArray(d.clients) && d.clients.length) this.clients = d.clients;
        const bill = this.bills[this.activeIndex];
        const s = bill.sale;
        s.client_id = so.client_id;
        s.warehouse_id = so.warehouse_id;
        s.date = so.date;
        s.statut = so.statut || "completed";
        s.notes = so.notes || "";
        s.customer_name = so.customer_name || "";
        s.customer_phone = so.customer_phone || "";
        s.customer_address = so.customer_address || "";
        s.note = so.note || "";
        s.is_public = !!Number(so.is_public);
        s.shipping = parseFloat(so.shipping) || 0;
        // Order-level TAX: a stored tax_rate (%) → percent mode; otherwise a fixed TaxNet → amount.
        const taxRate = parseFloat(so.tax_rate) || 0;
        const taxNet  = parseFloat(so.TaxNet) || 0;
        if (taxRate > 0) { s.tax_type = "percent"; s.tax_rate = taxRate; }
        else if (taxNet > 0) { s.tax_type = "amount"; s.tax_rate = taxNet; }
        else { s.tax_type = "percent"; s.tax_rate = 0; }
        // Order-level DISCOUNT: a stored discount_percentage → percent; otherwise a fixed discount.
        const discPct = parseFloat(so.discount_percentage) || 0;
        const discAmt = parseFloat(so.discount) || 0;
        if (discPct > 0) { s.discount_type = "percent"; s.discount = discPct; }
        else if (discAmt > 0) { s.discount_type = "amount"; s.discount = discAmt; }
        else { s.discount_type = "percent"; s.discount = 0; }
        // Lines. `orig_id` is the existing SaleDetail row id — the update path uses it to know
        // which rows to UPDATE vs CREATE (and any original line absent here is deleted + restocked).
        bill.details = (d.details || []).map((row, i) => {
          const method = String(row.discount_Method);
          const line = {
            detail_id: i + 1,
            orig_id: row.id || null,
            product_id: row.product_id,
            product_variant_id: row.product_variant_id || null,
            product_type: row.product_type,
            name: row.name,
            code: row.code,
            Unit_price: parseFloat(row.Unit_price) || 0,
            Net_price: parseFloat(row.Net_price) || 0,
            taxe: parseFloat(row.taxe) || 0,
            tax_method: row.tax_method,
            tax_percent: parseFloat(row.tax_percent) || 0,
            quantity: parseFloat(row.quantity) || 0,
            // Allow editing the qty up to what's physically available PLUS what this sale already
            // held (the update reverses the old qty first), so the existing quantity is never blocked.
            current: (parseFloat(row.stock) || 0) + (parseFloat(row.quantity) || 0),
            discount: parseFloat(row.discount) || 0,
            discount_Method: method === "2" ? "2" : "1",
            discount_mode: method === "2" ? "per_piece" : "percent",
            discount_input: method === "2" ? 0 : (parseFloat(row.discount) || 0),
            discount_flat_input: method === "2" ? (parseFloat(row.discount) || 0) : 0,
            DiscountNet: parseFloat(row.DiscountNet) || 0,
            keep_stock: false,
            sale_unit_id: row.sale_unit_id || null,
            unitSale: row.unitSale || "",
            is_imei: row.is_imei,
            imei_number: row.imei_number || "",
            description_of_work: row.description_of_work || "",
          };
          return line;
        });
        // Recompute each line's display totals from the loaded fields, then the order totals.
        bill.details.forEach(l => this.recalcLine(l));
        this.CaclulTotal();
      } catch (e) {
        this.makeToast("danger", "Could not load this sale for editing.", "Failed");
        this.$router.push({ name: "index_sales" });
      }
    },
    // Save the edited sale through the existing update path (PUT sales/{id}). Payments are left
    // untouched — the server only recomputes paid/unpaid against the new total.
    updateSale() {
      if (!this.editId) return;
      if (!this.isOnline) { this.makeToast("warning", "Saving an edit needs an internet connection.", "Offline"); return; }
      if (!this.details.length) { this.makeToast("warning", "Add at least one product.", "Required"); return; }
      this.CaclulTotal();
      const s = this.sale;
      const payload = {
        id: this.editId,
        date: s.date,
        client_id: s.client_id,
        warehouse_id: s.warehouse_id,
        statut: s.statut || "completed",
        notes: s.notes || "",
        customer_name: s.customer_name || "",
        customer_address: s.customer_address || "",
        customer_phone: s.customer_phone || "",
        note: s.note || "",
        is_public: s.is_public ? 1 : 0,
        // Order tax: percent → tax_rate; fixed → tax_rate 0 with the amount carried in TaxNet.
        tax_rate: s.tax_type === "amount" ? 0 : (parseFloat(s.tax_rate) || 0),
        TaxNet: parseFloat(s.TaxNet) || 0,
        // Order discount: percent in discount_percentage, fixed in discount (never both).
        discount: s.discount_type === "amount" ? (parseFloat(s.discount) || 0) : 0,
        discount_percentage: s.discount_type === "percent" ? Math.min(100, Math.max(0, parseFloat(s.discount) || 0)) : 0,
        shipping: parseFloat(s.shipping) || 0,
        GrandTotal: this.GrandTotal,
        details: this.details.map(dd => {
          const flat = parseFloat(dd.discount_flat_input) || 0;
          const pct  = parseFloat(dd.discount_input) || 0;
          return {
            id: dd.orig_id || null,
            product_id: dd.product_id,
            product_variant_id: dd.product_variant_id || null,
            quantity: parseFloat(dd.quantity) || 0,
            Unit_price: parseFloat(dd.Unit_price) || 0,
            tax_percent: parseFloat(dd.tax_percent) || 0,
            tax_method: dd.tax_method,
            discount: flat > 0 ? flat : pct,
            discount_Method: flat > 0 ? "2" : "1",
            subtotal: parseFloat(dd.subtotal) || 0,
            sale_unit_id: dd.sale_unit_id || null,
            imei_number: dd.imei_number || "",
            description_of_work: dd.description_of_work || "",
          };
        }),
      };
      this.updating = true;
      axios.put("sales/" + this.editId, payload)
        .then(() => {
          this.updating = false;
          this.makeToast("success", "Invoice #" + (this.editRef || this.editId) + " updated.", "Updated");
          this.$router.push({ name: "index_sales" });
        })
        .catch((err) => {
          this.updating = false;
          const msg = (err && err.response && err.response.data && err.response.data.message) ? err.response.data.message : "Could not update the sale.";
          this.makeToast("danger", msg, "Failed");
        });
    },
    // Leave edit mode without saving → back to the sales list.
    cancelEdit() { this.$router.push({ name: "index_sales" }); },
    switchBill(i) {
      if (i < 0 || i >= this.bills.length) return;
      // Park the current bill's proof photos under its id, then load the target bill's own — so a
      // proof the phone sent for one bill stays with THAT bill instead of leaking across tabs.
      const prev = this.bills[this.activeIndex];
      if (prev) this.$set(this.billProofs, prev.id, this.proofFiles);
      this.activeIndex = i;
      const nb = this.bills[i];
      this.proofFiles = (nb && this.billProofs[nb.id]) ? this.billProofs[nb.id] : [];
      this.wholesalePayChecked = false;   // different bill → re-check its items' wholesale rates at pay
      this.loadProducts();
      this.CaclulTotal();
      this.product_filter = [];
      this.search_input = "";
      this.$nextTick(this.focusSearch);
      this.scanHeartbeat();   // tell the phone which bill is now active (plan Phase 3)
    },
    removeBill(i) {
      if (this.bills.length === 1) { this.clearCart(); return; }
      const gone = this.bills[i];
      if (gone) this.$delete(this.billProofs, gone.id);   // discard its parked proof photos too
      const removingActive = (i === this.activeIndex);
      this.bills.splice(i, 1);
      if (this.activeIndex >= this.bills.length) this.activeIndex = this.bills.length - 1;
      // If we discarded the ACTIVE bill, its proofFiles belong to the gone bill — start the next
      // one clean (switchBill below would otherwise park them under the wrong bill's id).
      if (removingActive) this.proofFiles = [];
      this.switchBill(this.activeIndex);
    },
    clearCart() {
      this.bills[this.activeIndex].details = [];
      this.selectedDetailId = null;
      // Drop any queued payment-proof photos too — a proof belongs to the bill it was captured for,
      // so it must never carry over to the next payment.
      this.proofFiles = [];
      const b = this.bills[this.activeIndex];
      if (b) this.$delete(this.billProofs, b.id);
      this.CaclulTotal();
    },
    // Ctrl+X: clear EVERYTHING for the current bill — cart items AND the entered
    // Invoice Details (Name/Phone/Address/Note) plus tax/discount/shipping.
    // Keeps the warehouse + customer defaults so the next sale can start straight away.
    clearAll() {
      this.clearCart();
      const s = this.sale;
      s.customer_name = ""; s.customer_phone = ""; s.customer_address = ""; s.note = "";
      s.save_customer = false; s._customer_saved = false;
      s.tax_rate = 0; s.tax_type = "percent"; s.discount = 0; s.discount_type = "percent"; s.shipping = 0; s.notes = "";
      this.CaclulTotal();
    },
    // SECURITY: the persisted cart MUST be scoped to the current user + company, else a
    // bill saved by one tenant reloads into another tenant's session on a shared browser
    // (cross-tenant product/price/stock leak). Returns null until identity is known, so
    // we never read/write a shared key.
    scopedStorageKey() {
      let u = this.$store.getters.currentUser || {};
      // On a fresh page refresh the Vuex user loads asynchronously (after get_user_auth),
      // so at restore() time it may still be empty — which would drop the cart. Fall back
      // to the persisted auth cache (written on every login, survives reloads) so the
      // scoped key resolves SYNCHRONOUSLY and the cart survives a refresh. Same identity,
      // so no cross-tenant leak.
      if (u.company_id === undefined || u.company_id === null || !(u.username || u.id)) {
        // Fall back to the persisted plaintext identity "company_id:user_id" (elite_cache_identity,
        // written on every login, survives reloads). NOTE: elite_auth_cache may be ENCRYPTED when an
        // offline PIN is enrolled (Phase 4), so we must NOT parse it here — the identity string gives
        // us exactly the same co/uid the key needs, and it's always plaintext.
        try {
          const idStr = localStorage.getItem("elite_cache_identity");
          if (idStr && idStr !== "anon") {
            const idx = idStr.indexOf(":");
            if (idx >= 0) return STORAGE_KEY + "::" + idStr.slice(0, idx) + "::" + idStr.slice(idx + 1);
          }
        } catch (e) { /* ignore */ }
      }
      const co = (u.company_id !== undefined && u.company_id !== null) ? u.company_id : "";
      // Prefer the globally-unique user id; fall back to username. identityOf() (which builds
      // elite_cache_identity) uses the same "id ?? username" rule, so the fallback above and this
      // path always produce the same key.
      const uid = (u.id !== undefined && u.id !== null && u.id !== "") ? u.id : (u.username || "");
      if (co === "" && uid === "") return null;   // identity truly unknown → don't share a key
      return STORAGE_KEY + "::" + co + "::" + uid;
    },
    persist() {
      // While editing an existing sale we work on a single throwaway bill — never write it into
      // the cashier's held-bills cache (that would overwrite their pending bills with the edit).
      if (this.editMode) return;
      const key = this.scopedStorageKey();
      if (!key) return;
      try { localStorage.setItem(key, JSON.stringify({ bills: this.bills, activeIndex: this.activeIndex, adjustDefaults: this.adjustDefaults })); } catch (e) {}
    },
    restore() {
      const key = this.scopedStorageKey();
      if (!key) return false;
      try {
        const raw = JSON.parse(localStorage.getItem(key));
        if (raw && raw.adjustDefaults) {
          // Restore the sticky Tax / Discount / Shipping defaults even if there are no held bills.
          const a = raw.adjustDefaults;
          this.adjustDefaults = {
            tax_rate: parseFloat(a.tax_rate) || 0,
            tax_type: a.tax_type === "amount" ? "amount" : "percent",
            discount: parseFloat(a.discount) || 0,
            discount_type: a.discount_type === "amount" ? "amount" : "percent",
            shipping: parseFloat(a.shipping) || 0,
          };
        }
        if (raw && Array.isArray(raw.bills) && raw.bills.length) {
          this.bills = raw.bills;
          this.activeIndex = Math.min(raw.activeIndex || 0, raw.bills.length - 1);
          return true;
        }
      } catch (e) {}
      return false;
    },

    // ---------- init / product loading ----------
    GetElementsPos() {
      return axios.get("pos/data_create_pos").then(response => {
        this.applyPosData(response.data);
        offlineDb.put("refdata", { key: "pos_data", data: response.data });   // cache for offline
      }).catch(() => {
        // Server unreachable (offline/XAMPP off): use the last cached POS reference data.
        return offlineDb.get("refdata", "pos_data").then(r => {
          if (r && r.data) this.applyPosData(r.data);
        });
      });
    },
    applyPosData(d) {
      this.clients = d.clients;
      this.accounts = d.accounts;
      this.warehouses = d.warehouses;
      this.defaultWarehouse = d.defaultWarehouse;
      this.defaultClient = d.defaultClient;
      if (d.pos_pay) this.posPay = Object.assign({}, this.posPay, d.pos_pay);
      // Shop setting: when ON, selling past stock is allowed → don't block oversell anywhere here.
      if (d.allow_negative_stock !== undefined) this.allowNegativeStock = !!d.allow_negative_stock;
    },
    loadProducts() {
      const wid = this.sale.warehouse_id;
      if (!wid) { this.products_pos = []; return; }
      NProgress.start(); NProgress.set(0.1);
      axios.get("get_Products_by_warehouse/" + wid + "?all_stock=1&is_sale=1&product_service=1&product_combo=1")
        .then(response => {
          this.products_pos = response.data; NProgress.done();
          offlineDb.put("refdata", { key: "pos_products_" + wid, data: response.data });   // cache per warehouse
          this.computeOfflineDeltas();
          this.$nextTick(this.maybeAutoScan);
        })
        .catch(() => {
          NProgress.done();
          // Offline / server down: load this warehouse's cached product list, then apply deltas.
          offlineDb.get("refdata", "pos_products_" + wid).then(r => {
            if (r && r.data && r.data.length) {
              this.products_pos = r.data;
            } else {
              // No products cached for this warehouse on this device → search would silently
              // return nothing. Tell the cashier exactly why and how to fix it.
              this.products_pos = [];
              this.makeToast(
                "warning",
                "Products for this warehouse aren't downloaded for offline use on this device yet. Connect to the internet and open this Sale screen once so it can cache them — then you can sell offline.",
                "Offline — products not cached"
              );
            }
            this.computeOfflineDeltas();
          }).catch(() => { this.products_pos = []; });
        });
    },
    onWarehouseChange() { this.loadProducts(); },
    // When the customer changes, auto-set the bill's wholesale flag from the customer's type
    // (a Wholesale customer → wholesale prices), then re-price the cart. The cashier can still
    // flip the toggle afterwards for a one-off.
    onCustomerChange() {
      const isWhole = this.selectedClientType === "wholesale";
      this.wholesaleOn = isWhole;
      this.repriceCart();
    },
    // Alt+N: the old "+ New Customer" popup was removed in favour of the Invoice Details flow.
    // This now opens Invoice Details, ticks "Save as a new customer", and focuses the Name field,
    // so the cashier types the name/phone and the customer is created when the sale is taken.
    openNewCustomer() {
      this.showDetails = true;
      this.sale.save_customer = true;
      this.$nextTick(() => { if (this.$refs.invCustomerName) this.$refs.invCustomerName.focus(); });
    },
    // Focus Name once the modal is fully shown (BootstrapVue grabs focus on open, so focusing
    // earlier gets overridden — @shown + a 0ms timeout lands the cursor reliably in Name).
    onNewCustShown() {
      this.newCustOpen = true;
      setTimeout(() => { const el = this.$refs.newCustName; if (el && el.focus) el.focus(); }, 0);
    },
    onConfirmShown() {
      this.confirmOpen = true;
      setTimeout(() => { if (this.$refs.ncConfirmBox) this.$refs.ncConfirmBox.focus(); }, 0);
    },
    // Enter-to-advance: focus the next field (or the Save button at the end).
    focusNC(ref) {
      this.$nextTick(() => { const el = this.$refs[ref]; if (el && el.focus) el.focus(); });
    },
    // Esc in the add-customer form: empty → just close; filled → ask to discard first.
    handleNewCustEsc() {
      const nc = this.newCustomer;
      const filled = (nc.name && nc.name.trim()) || nc.phone || nc.email || nc.adresse;
      if (!filled) { this.$bvModal.hide("qs_new_customer"); return; }
      this.confirmIdx = 0;
      this.$bvModal.show("qs_newcust_confirm");
      this.$nextTick(() => { if (this.$refs.ncConfirmBox) this.$refs.ncConfirmBox.focus(); });
    },
    // Act on the discard-confirm choice (0 = Discard & close, 1 = Keep editing).
    confirmChoose() {
      if (this.confirmIdx === 0) {
        this.$bvModal.hide("qs_newcust_confirm");
        this.$bvModal.hide("qs_new_customer");
      } else {
        this.keepEditingCust();
      }
    },
    keepEditingCust() {
      this.$bvModal.hide("qs_newcust_confirm");
      this.$nextTick(() => { if (this.$refs.newCustName) this.$refs.newCustName.focus(); });
    },
    // Alt+C / Clear-cart button: confirm before emptying the cart (nothing to do if empty).
    askClearCart() {
      if (!this.details.length) return;
      this.clearIdx = 0;
      this.$bvModal.show("qs_clear_confirm");
    },
    onClearShown() {
      this.clearConfirmOpen = true;
      setTimeout(() => { if (this.$refs.clearConfirmBox) this.$refs.clearConfirmBox.focus(); }, 0);
    },
    // Act on the clear-confirm choice (0 = Clear the cart, 1 = Cancel).
    clearConfirmChoose() {
      this.$bvModal.hide("qs_clear_confirm");
      if (this.clearIdx === 0) this.clearCart();
    },
    cancelClear() {
      this.$bvModal.hide("qs_clear_confirm");
    },
    // Credit-sale proof images (checkout): collect picked files, upload after the sale saves.
    onProofPick(e) {
      const files = Array.from(e.target.files || []);
      e.target.value = "";
      if (files.length) this.proofFiles = this.proofFiles.concat(files);
    },
    // Drop one queued proof photo from the preview (e.g. a wrong/duplicate screenshot).
    removeProof(i) {
      if (i < 0 || i >= this.proofFiles.length) return;
      const f = this.proofFiles[i];
      if (this._proofUrls && this._proofUrls.has(f)) {
        try { URL.revokeObjectURL(this._proofUrls.get(f)); } catch (e) {}
        this._proofUrls.delete(f);
      }
      this.proofFiles.splice(i, 1);
    },
    // Open the live camera modal to snap a proof photo.
    openCamera() {
      if (this.$refs.cam) this.$refs.cam.open();
    },
    // ---------- AI Previous-Bill Scanner ----------
    // Open the scanner modal (photograph an old bill → review matched products → add).
    openBillScanner() {
      if (!this.sale.warehouse_id) { this.makeToast("warning", "Select a warehouse first.", "Scan bill"); return; }
      if (this.$refs.billScanner) { this.billScanOpen = true; this.$refs.billScanner.open(); }
    },
    // A paired phone scanned a bill for Quick Sale → pull the pending items and open the review
    // (the AI read already happened on the phone). Best-effort; polled with the scan companion.
    billPull() {
      if (!this.isOnline || !this.$featureOn("bill_scanner")) return;
      if (this.billScanOpen || !this.$refs.billScanner) return;   // a review is already open
      axios.get("bill-pull", { params: { target: "quick_sale" } }).then(({ data }) => {
        const bill = data && data.bill;
        if (!bill || !bill.items || !bill.items.length) return;
        this.billScanOpen = true;
        this.$refs.billScanner.openWith(bill.items, "", bill.bill_scan_id || null);   // carry the kept bill → it attaches to the sale as a proof
        this.makeToast("success", "Bill scanned on the phone — review the items.", "Scan bill");
      }).catch(() => {});
    },
    // Auto-open when arriving from the menu "Scan → New Sale" link (?scan=1), once the
    // warehouse + product list are ready (called after products load).
    maybeAutoScan() {
      if (!this.$route.query.scan) return;
      if (!this.sale.warehouse_id || !(this.products_pos && this.products_pos.length)) return;
      this.openBillScanner();
      const q = Object.assign({}, this.$route.query); delete q.scan;
      this.$router.replace({ query: q }).catch(() => {});
    },
    // The cashier confirmed the reviewed rows. Add each matched product to the cart through
    // the SAME add path the search box uses (so pricing/tax/wholesale/stock all behave normally),
    // then set the scanned quantity (and a sane % discount). Added sequentially because the add
    // path is async and guarded by the `load_product` lock.
    onBillScanned(payload) {
      const rows = (payload && payload.rows) || [];
      if (!rows.length) return;
      if (!this.sale.warehouse_id) { this.makeToast("warning", "Select a warehouse first.", "Scan bill"); return; }
      // Remember the kept original-bill id on THIS bill so it links to the sale when it's completed.
      if (payload && payload.billScanId && this.activeBill) this.$set(this.activeBill, "_billScanId", payload.billScanId);
      // A scanned bill records a sale DIRECTLY (cash, paid in full) and jumps to All Sales — it does
      // not linger in the Quick Sale cart for manual payment.
      this.addScannedSequentially(rows, 0, { added: 0, skipped: 0 }, true);
    },
    addScannedSequentially(rows, i, acc, autoComplete) {
      if (i >= rows.length) {
        this.CaclulTotal();
        if (autoComplete && acc.added > 0) {
          // Create the sale automatically (uses the normal pay path = cash, pay-exact) then redirect.
          this._gotoSalesAfterSale = true;
          this.makeToast("success", acc.added + " item(s) from the bill — recording the sale…"
            + (acc.skipped ? " · " + acc.skipped + " skipped (out of stock)" : ""), "Scan bill");
          this.$nextTick(() => this.Submit_Payment());
          return;
        }
        const msg = acc.added + " item(s) added from the bill"
          + (acc.skipped ? " · " + acc.skipped + " skipped (out of stock)" : "") + ".";
        this.makeToast(acc.added ? "success" : "warning", msg, "Scan bill");
        return;
      }
      const row = rows[i];
      const next = () => this.addScannedSequentially(rows, i + 1, acc, autoComplete);
      const p = row && row.product;
      if (!p) { next(); return; }
      if (this.isOutOfStock(p)) { acc.skipped++; next(); return; }
      const tryAdd = (waited) => {
        if (!this.load_product) {                      // another add is mid-flight — wait for the lock
          if (waited > 8000) { next(); return; }
          setTimeout(() => tryAdd(waited + 60), 60);
          return;
        }
        this.SearchProduct(p);                         // reuse the normal add path (async)
        this.waitForScannedLine(p.code, 0, (line) => {
          if (line) { this.applyScannedLine(line, row); acc.added++; }
          next();
        });
      };
      tryAdd(0);
    },
    // Poll until the product's cart line exists and the add lock is released (or time out).
    waitForScannedLine(code, waited, cb) {
      const line = this.details.find(d => d.code === code);
      if (this.load_product && line) { cb(line); return; }
      if (waited > 8000) { cb(this.details.find(d => d.code === code) || null); return; }
      setTimeout(() => this.waitForScannedLine(code, waited + 60, cb), 60);
    },
    // Set the scanned quantity (clamped to stock) and, only when it's a sane percentage,
    // the line discount. Price stays the shop's catalog price (not the old bill's number).
    applyScannedLine(line, row) {
      let q = this.roundQty(row.qty > 0 ? row.qty : 1);
      if (line.product_type !== "is_service" && line.current != null && q > line.current) {
        q = line.current;
        this.makeToast("warning", "Low stock for " + line.name + " — set to " + q + ".", "Scan bill");
      }
      if (q < this.QTY_MIN) q = this.QTY_MIN;
      line.quantity = q;
      const d = parseFloat(row.discount) || 0;
      if (d > 0 && d <= 100) { line.discount_mode = "percent"; line.discount = d; line.discount_input = d; }
      this.applyTierPrice(line);
    },
    // A photo was taken (or picked via the camera modal's fallback): queue it like any proof.
    onCameraCapture(file) {
      if (file) this.proofFiles = this.proofFiles.concat([file]);
    },
    uploadProofs(saleId, files) {
      const fd = new FormData();
      fd.append("type", "sale");
      fd.append("ref_id", saleId);
      files.forEach(f => fd.append("images[]", f));
      axios.post("credit/attachments", fd, { headers: { "Content-Type": "multipart/form-data" } })
        .then(() => this.makeToast("success", files.length + " payment-proof image(s) saved with the sale.", "Proof saved"))
        .catch(() => this.makeToast("warning", "Sale saved, but the proof upload failed — add it later from the sale's detail page.", "Proof not saved"));
    },
    // Auto-save the sale's invoice (PDF) as proof of the credit — viewable in Credit History.
    generateInvoiceProof(saleId) {
      axios.post("credit/generate_invoice", { type: "sale", ref_id: saleId }).then(() => {}).catch(() => {});
    },
    // Download the just-completed sale's invoice PDF (rendered at runtime, NOT stored on the
    // server). The cashier then attaches this file in WhatsApp (message is text-only).
    downloadLastPdf() {
      if (!this.lastSale) {
        this.makeToast("info", "Complete a sale first to download its invoice.", "Invoice");
        return;
      }
      axios.get("sale_pdf/" + this.lastSale.id, { responseType: "blob" }).then(response => {
        const url = window.URL.createObjectURL(new Blob([response.data]));
        const link = document.createElement("a");
        link.href = url;
        link.setAttribute("download", "Sale-" + this.lastSale.id + ".pdf");
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.URL.revokeObjectURL(url);
      }).catch(() => {
        this.makeToast("warning", "Could not download the invoice PDF.", "Invoice");
      });
    },
    // Download the just-completed sale's payment-proof photo(s) so the cashier can forward them
    // to the customer (e.g. attach in WhatsApp). Fetches the saved proof(s) for this sale.
    downloadLastProof() {
      if (!this.lastSale) {
        this.makeToast("info", "Complete a sale first to download its payment proof.", "Proof");
        return;
      }
      axios.get("credit/attachments/sale/" + this.lastSale.id).then(r => {
        const atts = ((r.data && r.data.attachments) || []).filter(a => a && a.url);
        if (!atts.length) {
          this.makeToast("info", "No payment proof was saved for this sale.", "Proof");
          return;
        }
        atts.forEach((a, i) => {
          const link = document.createElement("a");
          link.href = a.url;
          link.setAttribute("download", a.name || ("proof-" + this.lastSale.id + "-" + (i + 1) + ".jpg"));
          link.setAttribute("target", "_blank");
          document.body.appendChild(link);
          link.click();
          link.remove();
        });
      }).catch(() => {
        this.makeToast("warning", "Could not download the payment proof.", "Proof");
      });
    },
    // Open the invoice preview for the just-completed sale: render + STORE a private copy on the
    // server (so it can be re-opened or discarded), show it inline, prefill the customer's phone,
    // and prepare a File for Web Share.
    openInvoicePdf() {
      if (!this.lastSale) {
        this.makeToast("info", "Complete a sale first to view its invoice.", "Invoice");
        return;
      }
      const id = this.lastSale.id;
      if (this.invoicePdf.url) { try { window.URL.revokeObjectURL(this.invoicePdf.url); } catch (e) {} }
      this.invoicePdf = { open: true, loading: true, url: null, file: null, canShare: false, phone: "", message: "", confirmDiscard: false };
      this.$bvModal.show("qs_invoice_pdf");
      // Prefill the phone + invoice message (ignore "no phone" errors — the cashier can type one).
      axios.post("sales_send_whatsapp", { id }).then(r => {
        this.invoicePdf.phone = (r.data && r.data.phone) || "";
        this.invoicePdf.message = (r.data && r.data.message) || "";
      }).catch(() => {});
      // Fetch + store the PDF, then show it inline.
      axios.get("sale_invoice_view/" + id, { responseType: "blob" }).then(response => {
        const blob = new Blob([response.data], { type: "application/pdf" });
        this.invoicePdf.url = window.URL.createObjectURL(blob);
        try {
          const f = new File([blob], "Sale-" + id + ".pdf", { type: "application/pdf" });
          this.invoicePdf.file = f;
          this.invoicePdf.canShare = !!(navigator.canShare && navigator.canShare({ files: [f] }));
        } catch (e) { this.invoicePdf.file = null; this.invoicePdf.canShare = false; }
        this.invoicePdf.loading = false;
      }).catch(() => {
        this.invoicePdf.loading = false;
        this.makeToast("warning", "Could not load the invoice PDF.", "Invoice");
      });
    },
    // Download the previewed invoice (reuses the blob already fetched — no second request).
    downloadInvoicePdf() {
      if (!this.invoicePdf.url) return;
      const id = this.lastSale ? this.lastSale.id : "";
      const link = document.createElement("a");
      link.href = this.invoicePdf.url;
      link.setAttribute("download", "Sale-" + id + ".pdf");
      document.body.appendChild(link);
      link.click();
      link.remove();
    },
    // Web Share API: send the real PDF file into WhatsApp (where the device/browser supports it).
    shareInvoicePdf() {
      const f = this.invoicePdf.file;
      if (!f || !(navigator.canShare && navigator.canShare({ files: [f] }))) {
        this.makeToast("info", "This device can't share the file directly — use Download, then attach it.", "Share");
        return;
      }
      if (this._sharingInvoice) return;
      this._sharingInvoice = true;
      navigator.share({ files: [f], text: this.invoicePdf.message || "", title: "Invoice" })
        .catch(e => { if (e && e.name !== "AbortError") this.makeToast("warning", "Share failed — use Download instead.", "Share"); })
        .finally(() => { this._sharingInvoice = false; });
    },
    // Send the invoice message to a TYPED WhatsApp number (free wa.me). Uses the number box.
    sendInvoiceWhatsAppNumber() {
      const phone = (this.invoicePdf.phone || "").trim();
      if (!phone) { this.makeToast("info", "Enter a WhatsApp number first.", "WhatsApp"); return; }
      const msg = this.invoicePdf.message || "Please find your invoice.";
      const ok = openWhatsApp(phone, msg);
      if (!ok) this.makeToast("warning", "That phone number doesn't look valid.", "WhatsApp");
    },
    // Discard (delete) the server-stored copy of this invoice. The invoice re-generates on demand,
    // so this only removes the saved file.
    discardInvoicePdf() {
      if (!this.lastSale) return;
      const id = this.lastSale.id;
      axios.delete("sale_invoice_discard/" + id).then(() => {
        this.makeToast("success", "Saved invoice copy deleted from the server.", "Discarded");
        this.invoicePdf.confirmDiscard = false;
        this.$bvModal.hide("qs_invoice_pdf");
      }).catch(() => {
        this.makeToast("warning", "Could not delete the saved invoice copy.", "Discard");
      });
    },
    onInvoicePdfHidden() {
      if (this.invoicePdf.url) { try { window.URL.revokeObjectURL(this.invoicePdf.url); } catch (e) {} }
      this.invoicePdf.open = false;
      this.invoicePdf.url = null;
      this.invoicePdf.file = null;
      this.invoicePdf.confirmDiscard = false;
    },
    // Send the just-completed sale's invoice to the customer via free WhatsApp (wa.me).
    sendLastWhatsApp() {
      if (!this.lastSale) {
        this.makeToast("info", "Complete a sale first — then " + this.shortcuts.send_whatsapp + " sends its invoice on WhatsApp.", "WhatsApp");
        return;
      }
      axios.post("sales_send_whatsapp", { id: this.lastSale.id }).then(r => {
        const ok = openWhatsApp(r.data.phone, r.data.message);
        if (!ok) this.makeToast("warning", "No valid phone number for this customer.", "WhatsApp");
      }).catch(e => {
        const d = e.response && e.response.data;
        this.makeToast("warning", (d && (d.error || d.message)) || "Could not open WhatsApp (no phone?).", "WhatsApp");
      });
    },
    // Ctrl+W / the tab "×": discard a WHOLE bill (with confirmation). Defaults to the active bill;
    // the "×" passes its own index. Nothing to do if the only bill is already empty.
    askDiscardBill(index) {
      const i = (typeof index === "number") ? index : this.activeIndex;
      const bill = this.bills[i];
      if (this.bills.length <= 1 && !(bill && bill.details && bill.details.length)) return;
      this.discardTarget = i;
      this.discardIdx = 0;
      this.$bvModal.show("qs_discard_confirm");
    },
    onDiscardShown() {
      this.discardConfirmOpen = true;
      setTimeout(() => { if (this.$refs.discardConfirmBox) this.$refs.discardConfirmBox.focus(); }, 0);
    },
    // Act on the discard-bill choice (0 = Discard the bill, 1 = Cancel).
    discardConfirmChoose() {
      this.$bvModal.hide("qs_discard_confirm");
      if (this.discardIdx === 0) this.removeBill(this.discardTarget);
    },
    cancelDiscard() {
      this.$bvModal.hide("qs_discard_confirm");
    },
    // Create the customer, add it to the dropdown, and select it — without leaving the sale.
    // Create a real customer from the Invoice Details fields (Name + Phone required), select it on
    // the bill, then resume Submit_Payment so the sale is attached to the new customer.
    saveInvoiceCustomerThenPay() {
      const name = (this.sale.customer_name || "").trim();
      const phone = (this.sale.customer_phone || "").trim();
      if (!name) {
        this.makeToast("warning", "Enter the customer name to save them.", "Name required");
        this.showDetails = true;
        this.$nextTick(() => { if (this.$refs.invCustomerName) this.$refs.invCustomerName.focus(); });
        return;
      }
      if (!phone) {
        this.makeToast("warning", "Enter the phone number to save the customer.", "Phone required");
        this.showDetails = true;
        this.$nextTick(() => { if (this.$refs.invPhone) this.$refs.invPhone.focus(); });
        return;
      }
      if (!this.isOnline) {
        this.makeToast("danger", "Saving a new customer needs an internet connection. Uncheck it to sell as walk-in.", "Offline");
        return;
      }
      if (this.savingCustomer) return;
      this.savingCustomer = true;
      axios.post("clients", { name: name, phone: phone, adresse: this.sale.customer_address || "", customer_type: "retail" })
        .then(r => {
          const d = r.data || {};
          if (d.id) {
            this.clients.push({ id: d.id, name: d.name, customer_type: d.customer_type });
            this.sale.client_id = d.id;
            this.sale._customer_saved = true;   // don't recreate on the resumed Submit_Payment
            this.sale.save_customer = false;
            this.onCustomerChange();
            this.makeToast("success", "Customer saved and attached to this sale.", "Saved");
            this.$nextTick(() => this.Submit_Payment());   // continue the sale
          } else {
            this.makeToast("danger", "Could not save the customer.", "Failed");
          }
        })
        .catch(() => this.makeToast("danger", "Could not save the customer.", "Failed"))
        .finally(() => { this.savingCustomer = false; });
    },
    addCustomer() {
      const nc = this.newCustomer;
      if (!nc.name || !nc.name.trim()) { this.makeToast("warning", "Enter a customer name.", "Required"); return; }
      const payload = { name: nc.name.trim(), phone: nc.phone, email: nc.email, adresse: nc.adresse, customer_type: nc.customer_type };

      // OFFLINE: queue it; it syncs later. Can't select yet (no server id until it syncs).
      if (!this.isOnline) {
        offlineOps.queue("client", "create", payload)
          .then(() => { this.makeToast("success", "Saved offline — will sync; select it once back online.", "Saved offline"); this.$bvModal.hide("qs_new_customer"); })
          .catch(() => this.makeToast("danger", "Could not save on this device.", "Failed"));
        return;
      }

      this.savingCustomer = true;
      axios.post("clients", payload)
        .then(r => {
          const d = r.data || {};
          if (d.id) {
            this.clients.push({ id: d.id, name: d.name, customer_type: d.customer_type });
            this.sale.client_id = d.id;
            this.onCustomerChange();   // auto-applies wholesale if the new customer is wholesale
            this.makeToast("success", "Customer added and selected.", "Saved");
          } else {
            this.makeToast("success", "Customer added.", "Saved");
          }
          this.$bvModal.hide("qs_new_customer");
        })
        .catch(() => this.makeToast("danger", "Could not add the customer.", "Failed"))
        .finally(() => { this.savingCustomer = false; });
    },
    // Re-price every cart line to the current pricing mode (wholesale vs retail). Each line's
    // quantity and per-line discount are preserved; only the unit price is refreshed (recalcLine
    // re-derives tax/net). Manual Unit_price overrides are reset to the mode price — expected
    // when switching customer type. Offline: the cached list has no wholesale rate, so mode only
    // affects items added from now on.
    repriceCart() {
      if (!this.details || !this.details.length) return;
      this.details.forEach(d => this.applyTierPrice(d));
    },
    // Cart lines that are sellable at wholesale but have NO wholesale rate saved yet.
    missingWholesaleLines() {
      return this.details.filter(d =>
        d.retail_unit_price != null && d.wholesale_unit_price == null && d.product_type !== 'is_service');
    },
    // Open the set-wholesale-rate popup for the given lines. `fromPay` marks it as a pay-time
    // gate so, once resolved, the sale continues automatically.
    openWholesaleSetup(missing, fromPay) {
      this.wholesaleSetupRows = missing.map(d => ({
        detail_id: d.detail_id,
        product_id: d.product_id,
        product_variant_id: d.product_variant_id || null,
        name: d.name,
        code: d.code,
        current: d.retail_unit_price,
        price: null,
        qty: d.wholesale_qty > 0 ? d.wholesale_qty : null,
      }));
      this.payGateOpen = !!fromPay;
      this.$bvModal.show('qs_wholesale_setup');
    },
    // Fired when the "Sell at Wholesale Rate" checkbox is toggled. Turning it ON while some cart
    // items have no wholesale rate saved opens a popup to enter those rates (saved to the product);
    // the rest of the cart re-prices immediately either way.
    onWholesaleToggle() {
      this.repriceCart();
      this.wholesalePayChecked = false;   // mode changed → re-check missing rates at pay time
      if (!this.wholesaleOn) return;
      const missing = this.missingWholesaleLines();
      if (missing.length) this.openWholesaleSetup(missing, false);
    },
    // Dismissed (Cancel / Esc / ×): the rate-less lines just stay at retail (applyTierPrice
    // handles that). Mark the cart as reviewed so PAY no longer re-prompts until it changes.
    onWholesaleModalHide() {
      this.wholesaleSetupRows = [];
      this.wholesalePayChecked = true;
      this.payGateOpen = false;
    },
    // Save each entered wholesale rate to its product, then switch the matching cart line to it.
    // If the popup was opened as a pay-time gate, resume the sale once rates are saved/skipped.
    saveWholesaleRates() {
      const rows = this.wholesaleSetupRows.filter(r => parseFloat(r.price) > 0);
      const resume = this.payGateOpen;   // capture before hide() resets it via onWholesaleModalHide
      if (!rows.length) {
        this.$bvModal.hide('qs_wholesale_setup');
        if (resume) this.$nextTick(() => this.Submit_Payment());
        return;
      }
      this.wholesaleSaving = true;
      const calls = rows.map(r =>
        axios.post('products/set_wholesale', {
          product_id: r.product_id,
          product_variant_id: r.product_variant_id,
          wholesale_unit_price: parseFloat(r.price),
          wholesale_qty: (parseFloat(r.qty) > 0 ? parseFloat(r.qty) : null),
        }).then(resp => {
          const line = this.details.find(d => d.detail_id === r.detail_id);
          if (line) {
            line.wholesale_unit_price = resp.data.wholesale_unit_price;
            line.wholesale_qty = resp.data.wholesale_qty || 0;
            this.applyTierPrice(line);
          }
          return true;
        }).catch(() => { this.makeToast('danger', 'Could not save wholesale rate for ' + r.name, 'Error'); return false; })
      );
      Promise.all(calls).then(results => {
        this.wholesaleSaving = false;
        const saved = results.filter(Boolean).length;
        this.CaclulTotal();
        this.$bvModal.hide('qs_wholesale_setup');
        if (saved) this.makeToast('success', saved + ' wholesale rate' + (saved > 1 ? 's' : '') + ' saved.', 'Wholesale');
        if (resume) this.$nextTick(() => this.Submit_Payment());
      });
    },
    // Decide a line's price: wholesale when the customer is wholesale OR the line quantity has
    // reached the product's wholesale_qty break (applies to anyone). Falls back to retail. Lines
    // added offline (from cache) have no price bases → left untouched.
    applyTierPrice(detail) {
      if (!detail || detail.retail_unit_price == null) return;
      const qty = parseFloat(detail.quantity) || 0;
      const hasW = detail.wholesale_unit_price != null;
      const qtyBreak = hasW && detail.wholesale_qty > 0 && qty >= detail.wholesale_qty;
      const useW = hasW && (this.wholesalePricing || qtyBreak);
      detail.Unit_price = useW ? detail.wholesale_unit_price : detail.retail_unit_price;
      detail.is_wholesale = useW ? 1 : 0;
      this.recalcLine(detail);
    },
    // Show the TRUE warehouse stock for a dropdown product. Adding items to the cart
    // does NOT change this number — the warehouse stock only officially drops when the
    // sale is paid (then loadProducts() refetches the real figure). Over-selling is
    // still prevented per line: each line's quantity is capped at this stock via
    // Verified_Qty / increment / setLineAmount, and same-product scans merge into one
    // line. Non-stocked products (services, qte '---') keep their raw label.
    remainingStock(p) {
      const base = parseFloat(p.qte_sale);
      if (isNaN(base)) return p.qte_sale;
      // Reflect UNSYNCED offline movements: sales already saved on the device lower the
      // stock, offline purchases raise it. Once everything syncs the queues empty and this
      // returns to the true server figure (loadProducts refetches).
      const delta = this.offlineStockDeltas[p.id] || 0;
      return base + delta;
    },
    // Build a per-product stock delta for the CURRENT warehouse from the offline queues:
    // each queued offline sale subtracts its quantity, each queued offline purchase adds it.
    computeOfflineDeltas() {
      const wid = String(this.sale && this.sale.warehouse_id);
      const deltas = {};
      const add = (pid, q) => { deltas[pid] = (deltas[pid] || 0) + q; };
      return Promise.all([offlineDb.getAll("outbox"), offlineDb.getAll("purchase_outbox")])
        .then((res) => {
          (res[0] || []).forEach((s) => {
            if (String(s.warehouse_id) !== wid) return;
            (s.details || []).forEach((d) => add(d.product_id, -(parseFloat(d.quantity) || 0)));
          });
          (res[1] || []).forEach((p) => {
            if (String(p.warehouse_id) !== wid) return;
            (p.details || []).forEach((d) => add(d.product_id, parseFloat(d.quantity) || 0));
          });
          this.offlineStockDeltas = deltas;
        })
        .catch(() => { this.offlineStockDeltas = {}; });
    },
    stockClass(p) {
      const v = parseFloat(this.remainingStock(p));
      return (isNaN(v) || v > 0) ? 'ok' : 'out';
    },
    // Badge text: "N in stock" while available, "Out of stock" once the cart uses it
    // all up (or it started at 0). Services (qte '---') keep their raw label.
    stockLabel(p) {
      const v = this.remainingStock(p);
      const n = parseFloat(v);
      if (isNaN(n)) return v + ' in stock';
      return n > 0 ? (n + ' in stock') : 'Out of stock';
    },
    // A stock-managed product with nothing left (either truly 0 or fully consumed by
    // the current cart) cannot be sold. Services and non-stock-tracked products are
    // always sellable.
    isOutOfStock(p) {
      if (this.allowNegativeStock) return false;   // shop allows negative sales → never blocked
      if (p.product_type === 'is_service') return false;
      if (!p.manage_stock) return false;
      const r = parseFloat(this.remainingStock(p));
      return !isNaN(r) && r <= 0;
    },

    // ---------- search / scan ----------
    showScanner() { this.scanning = true; this.$bvModal.show("qs_scan"); },
    onScan(decodedText) {
      this.$bvModal.hide("qs_scan");
      this.scanning = false;
      this.search_input = decodedText;
      this.onEnter();
    },

    // ---------- mobile scanner companion (plan Phase 3) ----------
    // A paired phone pushes scanned codes to the server; this till heartbeats "I'm open" and polls
    // for those codes, injecting each into whatever bill is currently active (so switching bills on
    // the till re-targets the phone's scans automatically). Online only — the desktop LAN path (3.2)
    // covers the offline counter. Everything here is best-effort and must never break the POS.
    scanCompanionStart() {
      this.scanCompanionStop();
      this._scanInbox = this._scanInbox || [];
      this.scanHeartbeat();
      this._scanHbTimer = setInterval(() => this.scanHeartbeat(), 15000);
      this._scanPullTimer = setInterval(() => this.scanPull(), 4000);
      // If Mobile Sale approval is on, keep a live count of phone sales waiting for the cashier.
      if (this.$featureOn("mobile_sale_approval")) {
        this.pollMobileSales();
        this._msTimer = setInterval(() => this.pollMobileSales(), 10000);
      }
    },
    scanCompanionStop() {
      if (this._scanHbTimer) { clearInterval(this._scanHbTimer); this._scanHbTimer = null; }
      if (this._scanPullTimer) { clearInterval(this._scanPullTimer); this._scanPullTimer = null; }
      if (this._scanProcTimer) { clearInterval(this._scanProcTimer); this._scanProcTimer = null; }
      if (this._msTimer) { clearInterval(this._msTimer); this._msTimer = null; }
    },
    pollMobileSales() {
      if (!this.isOnline) return;
      axios.get("mobile-sales/pending-count")
        .then(({ data }) => { this.mobileSalePending = (data && data.count) || 0; })
        .catch(() => {});
    },
    goMobileSales() { this.$router.push({ name: "mobile_sales" }); },
    // Open the "load a phone sale into the cart" popup (pending Sell-here requests).
    openMobileSales() {
      this.mobileSales.busy = true;
      this.$bvModal.show("qs_mobile_sales");
      axios.get("mobile-sales", { params: { status: "pending" } })
        .then(({ data }) => { this.mobileSales.list = (data && data.requests) || []; })
        .catch(() => { this.mobileSales.list = []; this.makeToast("danger", "Could not load mobile sales.", "Failed"); })
        .finally(() => { this.mobileSales.busy = false; });
    },
    // Load a phone "Sell here" sale into a NEW bill tab so the cashier can review / add items, then
    // Complete Sale. The bill is tagged with the salesman (_mobileSaleId + _salesman): on completion
    // the request is marked approved and the sale is stamped "Sold by 📱 <salesman>".
    loadMobileSaleToCart(req) {
      if (this.editMode) return;
      const name = req.device_label || "Phone";
      const bill = this.emptyBill("📱 " + name);
      bill._mobileSaleId = req.id;
      bill._salesman = name;
      bill._deviceLabel = name;   // also appends "Scanned by 📱 …" to the sale notes
      bill._mobileProofUrl = req.proof_url || null;   // the phone's payment-proof photo → shown in the payment area
      if (req.warehouse_id) bill.sale.warehouse_id = req.warehouse_id;
      if (req.client_id) bill.sale.client_id = req.client_id;
      if (req.discount) { bill.sale.discount = req.discount; bill.sale.discount_type = "amount"; }
      this.bills.push(bill);
      this.switchBill(this.bills.length - 1);
      if (req.payment) this.payment.Reglement = req.payment;
      // Resolve + add each item into this (now active) bill via the normal scan pipeline.
      (req.items || []).forEach(it => {
        const code = String(it.code || "").trim();
        if (code) this.enqueueScan(code, parseInt(it.qty, 10) || 1, "add", null, null, 1);
      });
      this.$bvModal.hide("qs_mobile_sales");
      this.makeToast("success", "Loaded 📱 " + name + "'s sale — review, add items if needed, then Complete Sale.", "Mobile sale");
    },
    // Queue payment-proof photos delivered on the scan poll (uploaded with the sale on completion).
    // Each proof is routed to the bill it belongs to: a proof tagged with the sending phone's
    // device_id (+ its bill_seq) lands on THAT phone's bill tab — even if the cashier is viewing a
    // different one — otherwise it falls back to the active bill (back-compat / untagged proofs).
    handlePhoneProofs(proofs) {
      if (!proofs || !proofs.length) return;
      let activeAdded = 0;
      const parked = {};   // label → count, for a heads-up toast on non-active bills
      proofs.forEach(p => {
        let file = null;
        try { file = this.dataUrlToFile(p.data, p.name || ("phone_proof_" + Date.now() + ".jpg")); } catch (e) {}
        if (!file) return;
        // Find this proof's target bill tab (the phone's own), if it's open.
        let idx = this.activeIndex;
        if (p.device_id) {
          const key = p.device_id + "#" + (p.bill_seq || 1);
          let found = this.bills.findIndex(b => b._deviceKey === key);
          if (found < 0) found = this.bills.findIndex(b => b._deviceId === p.device_id);
          if (found >= 0) idx = found;
        }
        if (idx === this.activeIndex) {
          this.proofFiles.push(file);
          activeAdded++;
        } else {
          const b = this.bills[idx];
          const arr = (this.billProofs[b.id] || []).slice();
          arr.push(file);
          this.$set(this.billProofs, b.id, arr);
          parked[b.label] = (parked[b.label] || 0) + 1;
        }
      });
      if (activeAdded) this.makeToast("success", activeAdded + " payment-proof photo(s) received from the phone — shown in the payment area.", "Proof from phone");
      Object.keys(parked).forEach(label => this.makeToast("info", "📱 Payment proof received for " + label + " — open that bill to see it.", "Proof from phone"));
    },
    dataUrlToFile(dataUrl, name) {
      const parts = String(dataUrl || "").split(",");
      if (parts.length < 2) return null;
      const mime = (parts[0].match(/:(.*?);/) || [])[1] || "image/jpeg";
      const bin = atob(parts[1]);
      const arr = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) arr[i] = bin.charCodeAt(i);
      return new File([arr], name, { type: mime });
    },
    scanHeartbeat() {
      if (!this.isOnline) return;
      // NOTE: no company_id guard — a super-admin running the till has a null company_id, but the
      // server resolves the SELECTED site (companyIdForWrite), so the heartbeat must still fire or
      // the phone wrongly shows "no bill open".
      const label = (this.bills[this.activeIndex] && this.bills[this.activeIndex].label) || "";
      axios.post("scan/session", { bill_label: label, warehouse_id: this.sale.warehouse_id || null }).catch(() => {});
    },
    scanPull() {
      if (!this.isOnline) return;
      this.billPull();                       // scanned bills open a review modal (no warehouse needed yet)
      if (!this.sale.warehouse_id) return;   // wait for a warehouse — don't consume scans we can't apply yet
      axios.get("scan/pull").then(({ data }) => {
        const events = (data && data.events) || [];
        events.forEach(e => this.enqueueScan(e.code, e.qty || 1, e.op || "add", e.device_id || null, e.device_label || null, e.bill_seq || 1));
        if (this.$featureOn("payment_proof")) this.handlePhoneProofs((data && data.proofs) || []);
      }).catch(() => {});
    },
    enqueueScan(code, qty, op, deviceId, deviceLabel, billSeq) {
      if (!code) return;
      this._scanInbox = this._scanInbox || [];
      // Preserve remove/clear ops (previously only 'remove' survived — 'clear' fell through to
      // 'add', so the phone's Clear never emptied the till). (deviceId, billSeq) route this scan to
      // that phone's OWN bill — and to the right one of its bills ("＋ New bill" bumps billSeq).
      const o = (op === "remove" || op === "clear") ? op : "add";
      const n = o === "clear" ? 1 : Math.max(1, Math.min(999, parseInt(qty, 10) || 1));
      for (let i = 0; i < n; i++) this._scanInbox.push({ code: String(code), op: o, deviceId: deviceId || null, deviceLabel: deviceLabel || null, billSeq: billSeq || 1 });
      this.processScanQueue();
    },
    // Find (or create) the bill tab for a given phone + its bill number, so each connected phone
    // gets its own bill(s) — one phone can run several bills at once ("＋ New bill" per customer).
    // The cashier can serve an in-person customer on their active tab while phones fill their own.
    ensureDeviceBill(deviceId, label, billSeq) {
      const seq = billSeq || 1;
      const key = deviceId + "#" + seq;
      let idx = this.bills.findIndex(b => b._deviceKey === key);
      if (idx >= 0) return idx;
      const name = label || "Phone";
      const tabLabel = seq > 1 ? ("📱 " + name + " #" + seq) : ("📱 " + name);
      const bill = this.emptyBill(tabLabel);
      bill._deviceId = deviceId;
      bill._deviceKey = key;
      bill._deviceLabel = name;   // tags the sale (who scanned it) when this bill is paid
      this.bills.push(bill);
      return this.bills.length - 1;
    },
    // Append the phone's name to a sale's notes when the bill being paid came from a paired phone,
    // so reports/records show WHO made the sale (the QR name entered on "Connect a phone").
    phoneBillNote(base) {
      const b = this.bills[this.activeIndex];
      if (b && b._deviceLabel) {
        const tag = "Scanned by 📱 " + b._deviceLabel;
        return base ? (base + " — " + tag) : tag;
      }
      return base;
    },
    // A gentle, throttled heads-up when a phone adds to its (non-active) bill — "stay put + badge".
    notePhoneBill(idx, label) {
      this._phoneToastAt = this._phoneToastAt || {};
      const now = Date.now();
      if (this._phoneToastAt[idx] && now - this._phoneToastAt[idx] < 5000) return;
      this._phoneToastAt[idx] = now;
      if (idx !== this.activeIndex && this.bills[idx]) {
        this.makeToast("info", "📱 " + (label || "Phone") + " is adding items to " + this.bills[idx].label + ".", "Phone bill");
      }
    },
    // Drain the inbox one at a time. ADD paces on load_product (async product lookup); REMOVE is a
    // local cart edit (instant). Each scan is routed to its phone's own bill (scanTargetBillId); a
    // scan with no device id falls back to the active bill (back-compat / local scanner).
    processScanQueue() {
      if (this._scanProcTimer) return;
      this._scanProcTimer = setInterval(() => {
        if (!this._scanInbox || !this._scanInbox.length) { clearInterval(this._scanProcTimer); this._scanProcTimer = null; return; }
        const next = this._scanInbox[0];
        const targetIdx = next.deviceId ? this.ensureDeviceBill(next.deviceId, next.deviceLabel, next.billSeq) : this.activeIndex;
        if (next.op === "clear") {
          this._scanInbox.shift();
          this.clearBillAt(targetIdx);   // phone pressed Clear → empty that phone's bill
          return;
        }
        if (next.op === "remove") {
          this._scanInbox.shift();
          this.removeScannedCode(next.code, targetIdx);
          return;
        }
        if (!this.load_product) return;          // previous add still resolving
        if (!this.sale.warehouse_id) return;     // can't add without a warehouse
        this._scanInbox.shift();
        // Route the add: a device scan targets its own bill (even while the cashier views another);
        // add_product reads scanTargetBillId and clears it once consumed.
        this.scanTargetBillId = next.deviceId ? this.bills[targetIdx].id : null;
        if (next.deviceId) this.notePhoneBill(targetIdx, next.deviceLabel);
        this.search_input = String(next.code);
        this.onEnter();
      }, 200);
    },
    // Empty a specific bill (phone Clear). The active bill goes through clearCart (resets UI state).
    clearBillAt(idx) {
      if (idx == null || !this.bills[idx] || this.bills[idx] === this.bills[this.activeIndex]) { this.clearCart(); return; }
      this.bills[idx].details = [];
    },
    // Phone "remove" → take one off the matching line in the TARGET bill (its own phone's bill).
    removeScannedCode(code, idx) {
      const details = (idx != null && this.bills[idx]) ? this.bills[idx].details : this.details;
      const line = details.find(d => d.code === code);
      if (!line) return;
      if (parseFloat(line.quantity) > 1) {
        line.quantity = this.roundQty(parseFloat(line.quantity) - 1);
        this.applyTierPrice(line);
      } else {
        const i = details.indexOf(line);
        if (i >= 0) details.splice(i, 1);
      }
      if (idx == null || this.bills[idx] === this.bills[this.activeIndex]) this.CaclulTotal();
    },
    // ↑ / ↓ move the highlight through the results list (keyboard-only cashiering)
    moveHighlight(dir) {
      if (!this.product_filter.length) return;
      const n = this.product_filter.length;
      this.highlightIndex = (this.highlightIndex + dir + n) % n;
      this.$nextTick(() => {
        const el = this.$refs["result_" + this.highlightIndex];
        const node = Array.isArray(el) ? el[0] : el;
        if (node && node.scrollIntoView) node.scrollIntoView({ block: "nearest" });
      });
    },
    search() {
      this.payArmed = false;   // user is back to adding products — cancel pending pay
      this.scanTargetBillId = null;   // manual typing always targets the ACTIVE bill
      if (this.timer) { clearTimeout(this.timer); this.timer = null; }
      if (this.search_input.length < 1) { this.product_filter = []; this.highlightIndex = -1; return; }
      if (!this.sale.warehouse_id) { this.makeToast("warning", "Select a warehouse", "Warning"); return; }
      this.timer = setTimeout(() => {
        const term = this.search_input;
        const trimmed = term.trim();
        // AUTO-ADD only for a real BARCODE scan — a purely numeric code (3+ digits) that EXACTLY
        // matches one product. Typing a product's name/code (e.g. "pipe 2", "engine oil") must NOT
        // auto-add; it shows the results list so the cashier picks it (Enter adds the highlighted one).
        if (/^\d{3,}$/.test(trimmed)) {
          const exact = this.products_pos.filter(p => p.code === trimmed || p.barcode === trimmed);
          if (exact.length === 1) {
            this.Check_Product_Exist(exact[0], exact[0].id);
            this.search_input = ""; this.product_filter = []; this.highlightIndex = -1;
            return;
          }
        }
        // Smart search: match every typed word anywhere in the name/code (ANY ORDER, multi-word),
        // then fall back to fuzzy (typo-tolerant) matching if nothing matched exactly.
        this.product_filter = this.smartSearch(term).slice(0, 60);
        this.highlightIndex = this.product_filter.length ? 0 : -1;
        if (!this.product_filter.length) this.makeToast("warning", "Product not found", "Warning");
      }, 250);
    },
    // Order-independent, multi-word, typo-tolerant product search over products_pos.
    // Pass 1: every query word must appear (as a substring) somewhere in the product text — so
    //         "engine oil", "oil engine", "honda oil", partials and swapped words all match.
    // Pass 2 (only if pass 1 found nothing): fuzzy — each query word matches a product word within
    //         a small edit distance, so misspellings ("engien oil", "oyl") still find the product.
    smartSearch(term) {
      const q0 = this.qnorm(term);
      let qtoks = q0.split(" ").filter(Boolean);
      if (!qtoks.length) return [];

      // "salt" keyword → "<brand> salt": find the named medicine, then show EVERY product that
      // shares its SALT (generic). e.g. "panadol salt" → Panadol's salt is Paracetamol → list all
      // Paracetamol products. (Typing the salt itself, e.g. "paracetamol", already works directly.)
      if (qtoks.includes("salt")) {
        const rest = qtoks.filter(t => t !== "salt");
        if (rest.length) {
          // Salts of the product(s) whose name/code matches the brand part.
          const salts = [];
          for (const p of this.products_pos) {
            const s = this.qnorm(p.salt || "");
            if (!s) continue;
            const text = this.productText(p);
            let ok = true;
            for (const t of rest) { if (text.indexOf(t) < 0) { ok = false; break; } }
            if (ok && salts.indexOf(s) < 0) { salts.push(s); if (salts.length >= 6) break; }
          }
          if (salts.length) {
            const out = [];
            for (const p of this.products_pos) {
              const ps = this.qnorm(p.salt || "");
              if (ps && salts.some(s => ps.indexOf(s) >= 0 || s.indexOf(ps) >= 0)) out.push(p);
            }
            if (out.length) return out;
          }
        }
        // Couldn't resolve a salt group → search the brand name alone (drop the "salt" keyword).
        qtoks = rest.length ? rest : qtoks;
      }
      const q = qtoks.join(" ");

      const subHits = [];
      for (const p of this.products_pos) {
        const text = this.productText(p);
        let ok = true, score = 0;
        for (const qt of qtoks) {
          const idx = text.indexOf(qt);
          if (idx < 0) { ok = false; break; }
          score += (idx === 0 ? 5 : 2) + qt.length / 4;   // word at the start + longer word = better
        }
        if (ok) { if (text.indexOf(q) >= 0) score += 20; subHits.push({ p, score }); }
      }
      if (subHits.length) { subHits.sort((a, b) => b.score - a.score); return subHits.map(x => x.p); }

      // Fuzzy fallback (typos) — only runs when nothing matched above, so it's cheap.
      const fuzHits = [];
      for (const p of this.products_pos) {
        const ptoks = this.productTokens(p);
        let ok = true, dist = 0;
        for (const qt of qtoks) {
          let best = 99;
          for (const pt of ptoks) {
            if (pt.indexOf(qt) >= 0 || qt.indexOf(pt) >= 0) { best = 0; break; }
            const d = this.lev(qt, pt, 2);
            if (d < best) best = d;
          }
          const allow = qt.length <= 4 ? 1 : 2;   // short words: 1 typo, longer: 2
          if (best > allow) { ok = false; break; }
          dist += best;
        }
        if (ok) fuzHits.push({ p, dist });
      }
      fuzHits.sort((a, b) => a.dist - b.dist);
      return fuzHits.map(x => x.p);
    },
    // Normalized searchable text / word list per product (cached on the object for speed).
    qnorm(s) { return String(s || "").toLowerCase().replace(/[^a-z0-9]+/g, " ").replace(/\s+/g, " ").trim(); },
    productText(p) {
      // Include `salt` (generic / formula) so pharmacy staff can find a medicine by its ingredient.
      if (p.__qtext == null) p.__qtext = this.qnorm((p.name || "") + " " + (p.code || "") + " " + (p.barcode || "") + " " + (p.salt || ""));
      return p.__qtext;
    },
    productTokens(p) {
      if (p.__qtoks == null) p.__qtoks = this.qnorm((p.name || "") + " " + (p.code || "") + " " + (p.salt || "")).split(" ").filter(Boolean);
      return p.__qtoks;
    },
    // Bounded Levenshtein edit distance (early-exits once it exceeds `max`).
    lev(a, b, max) {
      const al = a.length, bl = b.length;
      if (Math.abs(al - bl) > max) return max + 1;
      let prev = new Array(bl + 1);
      for (let j = 0; j <= bl; j++) prev[j] = j;
      for (let i = 1; i <= al; i++) {
        const cur = [i]; let rowMin = i;
        for (let j = 1; j <= bl; j++) {
          const cost = a[i - 1] === b[j - 1] ? 0 : 1;
          cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + cost);
          if (cur[j] < rowMin) rowMin = cur[j];
        }
        if (rowMin > max) return max + 1;
        prev = cur;
      }
      return prev[bl];
    },
    onEnter() {
      // If a result is highlighted, Enter adds it; otherwise fall back to exact code/barcode match
      if (this.product_filter.length && this.highlightIndex >= 0) {
        this.SearchProduct(this.product_filter[this.highlightIndex]);
        this.highlightIndex = -1;
        return;
      }
      const term = this.search_input;
      if (!term) return;
      const exact = this.products_pos.filter(p => p.code === term || (p.barcode && p.barcode === term));
      if (exact.length >= 1) { this.Check_Product_Exist(exact[0], exact[0].id); this.search_input = ""; this.product_filter = []; this.highlightIndex = -1; }
      else this.search();
    },
    SearchProduct(result) {
      if (!this.load_product) { this.makeToast("warning", "Please wait until the product is loaded", "Warning"); return; }
      if (this.isOutOfStock(result)) {
        this.makeToast("warning", result.name + " is out of stock and cannot be added.", "Out of stock");
        this.search_input = ""; this.product_filter = []; this.highlightIndex = -1; return;
      }
      this.load_product = false;
      this.product = {};
      if (result.product_type === "is_service") this.product.quantity = 1;
      else { this.product.current = result.qte_sale; this.product.fix_stock = result.qte; this.product.quantity = (result.qte_sale > 0 && result.qte_sale < 1) ? result.qte_sale : 1; }
      this.product.code = result.code;
      this.product.product_variant_id = result.product_variant_id;
      this.Get_Product_Details(result.id, result.product_variant_id);
      this.search_input = ""; this.product_filter = []; this.highlightIndex = -1;
    },
    Check_Product_Exist(product, id) {
      if (!this.load_product) { this.makeToast("warning", "Please wait until the product is loaded", "Warning"); return; }
      if (this.isOutOfStock(product)) {
        this.makeToast("warning", product.name + " is out of stock and cannot be added.", "Out of stock");
        this.search_input = ""; this.product_filter = []; this.highlightIndex = -1; return;
      }
      this.load_product = false;
      this.product = {};
      if (product.product_type === "is_service") this.product.quantity = 1;
      else { this.product.current = product.qte_sale; this.product.fix_stock = product.qte; this.product.quantity = (product.qte_sale > 0 && product.qte_sale < 1) ? product.qte_sale : 1; }
      this.product.code = product.code;
      this.product.product_variant_id = product.product_variant_id;
      this.Get_Product_Details(id, product.product_variant_id);
    },
    Get_Product_Details(product_id, variant_id) {
      // OFFLINE: /show_product_data can't be fetched, so build the cart line straight from the
      // cached warehouse product list (enriched by Products_by_Warehouse with the same price/
      // tax/sale_unit fields). Without this, selecting a product offline added nothing.
      if (!this.isOnline) {
        this.buildLineFromCache(product_id, variant_id);
        return;
      }
      axios.get("/show_product_data/" + product_id + "/" + variant_id + (this.wholesalePricing ? "?wholesale=1" : "")).then(response => {
        // Per-line discount is a PERCENTAGE (method "1"); keep_stock=false means this
        // line reduces inventory normally when the bill is paid.
        this.product.discount = 0; this.product.DiscountNet = 0; this.product.discount_Method = "1"; this.product.discount_mode = "percent";
        this.product.discount_input = 0; this.product.discount_flat_input = 0;
        this.product.keep_stock = false;
        this.product.product_id = response.data.id;
        this.product.product_type = response.data.product_type;
        this.product.name = response.data.name;
        this.product.Net_price = response.data.Net_price;
        this.product.Total_price = response.data.Total_price;
        this.product.Unit_price = response.data.Unit_price;
        this.product.taxe = response.data.tax_price;
        this.product.tax_method = response.data.tax_method;
        this.product.tax_percent = response.data.tax_percent;
        this.product.unitSale = response.data.unitSale;
        this.product.product_variant_id = variant_id;
        this.product.code = response.data.code;
        this.product.fix_price = response.data.fix_price;
        this.product.is_wholesale = response.data.is_wholesale;
        // Quantity-based wholesale: keep BOTH prices + the qty break on the line so applyTierPrice
        // can switch the rate as the quantity changes, with no further server round-trip.
        this.product.retail_unit_price = response.data.retail_unit_price;
        this.product.wholesale_unit_price = response.data.wholesale_unit_price;
        this.product.wholesale_qty = response.data.wholesale_qty;
        this.product.sale_unit_id = response.data.sale_unit_id;
        this.product.is_imei = response.data.is_imei;
        this.product.imei_number = "";
        // Per-product default discount → pre-fill the new line's discount.
        this.product.default_discount = parseFloat(response.data.default_discount) || 0;
        this.product.default_discount_type = response.data.default_discount_type || "percent";
        this.applyDefaultDiscount(this.product);
        this.add_product(response.data.code);
        const _line = this.details.find(d => d.code === response.data.code);
        if (_line) { this.applyTierPrice(_line); this.recalcLine(_line); }
        this.CaclulTotal();
        this.load_product = true;
        this.$nextTick(this.focusNewRowQty);
        NProgress.done();
      }).catch(() => {
        // Server/DB dropped mid-session → use the cached list instead of silently failing.
        this.buildLineFromCache(product_id, variant_id);
      });
    },
    // Build the cart line from the cached product list (offline / server-down). Mirrors the
    // online .then() above, sourcing fields from Products_by_Warehouse's enriched item.
    buildLineFromCache(product_id, variant_id) {
      const norm = (v) => String(v == null ? "" : v);
      const p = (this.products_pos || []).find(
        (x) => norm(x.id) === norm(product_id) && norm(x.product_variant_id) === norm(variant_id)
      );
      if (!p || p.Unit_price === undefined) {
        this.load_product = true; NProgress.done();
        this.makeToast(
          "warning",
          "This product's price isn't cached for offline sale yet. Open the Sale screen once while online to refresh, then try again.",
          "Offline"
        );
        return;
      }
      this.product.discount = 0; this.product.DiscountNet = 0; this.product.discount_Method = "1"; this.product.discount_mode = "percent";
      this.product.keep_stock = false;
      this.product.product_id = p.id;
      this.product.product_type = p.product_type;
      this.product.name = p.name;
      this.product.Net_price = p.Net_price;
      this.product.Total_price = p.Total_price;
      this.product.Unit_price = p.Unit_price;
      this.product.taxe = p.tax_price;
      this.product.tax_method = p.tax_method;
      this.product.tax_percent = p.tax_percent;
      this.product.unitSale = p.unitSale;
      this.product.product_variant_id = variant_id;
      this.product.code = p.code;
      this.product.fix_price = p.fix_price;
      this.product.sale_unit_id = p.sale_unit_id;
      this.product.is_imei = p.is_imei;
      this.product.imei_number = "";
      this.product.discount_input = 0; this.product.discount_flat_input = 0;
      // Per-product default discount (from the cached warehouse list) → pre-fill the line.
      this.product.default_discount = parseFloat(p.default_discount) || 0;
      this.product.default_discount_type = p.default_discount_type || "percent";
      this.applyDefaultDiscount(this.product);
      this.add_product(p.code);
      const _line = this.details.find(d => d.code === p.code);
      if (_line) this.recalcLine(_line);
      this.CaclulTotal();
      this.load_product = true;
      this.$nextTick(this.focusNewRowQty);
      NProgress.done();
    },

    // ---------- cart ops ----------
    add_product(code) {
      // Scan routing: a phone scan targets its OWN bill (scanTargetBillId), even while the cashier
      // is viewing a different tab, so it never disturbs the active bill. Null → normal active add.
      const targetBill = this.scanTargetBillId ? this.bills.find(b => b.id === this.scanTargetBillId) : null;
      this.scanTargetBillId = null;   // consume (applies to exactly this one add)
      const isActive = !targetBill || targetBill === this.bills[this.activeIndex];
      const details = isActive ? this.details : targetBill.details;

      if (details.some(d => d.code === code)) {
        // Existing line → bump qty. Active bill keeps the full flow; a background phone bill just
        // increments (its totals recompute when the cashier opens that tab).
        if (isActive) {
          this.increment_qty_scanner(code);
          this.lastAddedId = null;
        } else {
          const line = details.find(d => d.code === code);
          line.quantity = this.roundQty((parseFloat(line.quantity) || 0) + 1);
        }
      } else {
        // New product → goes to the TOP of that bill's cart. Unique id = current max + 1.
        const ids = details.map(d => d.detail_id);
        this.product.detail_id = ids.length ? Math.max.apply(null, ids) + 1 : 1;
        details.unshift(Object.assign({}, this.product));
        if (isActive) {
          this.lastAddedId = this.product.detail_id;
          this.wholesalePayChecked = false;   // a new line may lack a wholesale rate → re-check at pay
        }
      }
    },
    // Focus a specific cart row's field (qty → disc → amt). Refs are per-row arrays in v-for.
    focusRowField(id, which) {
      this.$nextTick(() => {
        const el = this.$refs[which + "_" + id];
        const input = Array.isArray(el) ? el[0] : el;
        if (input && input.focus) { input.focus(); if (input.select) input.select(); }
      });
    },
    // After a product is added, drop the cursor into the new (top) row's Qty so the
    // Enter-to-advance flow (Qty → Discount → Amount → back to search) can start right away.
    focusNewRowQty() {
      if (this.lastAddedId == null) { this.focusSearch(); return; } // scan/re-add → stay on search
      this.focusRowField(this.lastAddedId, "qty");
    },
    // Enter within a cart row advances to the next field; after the last field (Amount) the
    // cursor returns to the product search box for the next item.
    qtyEnter(detail) { this.focusRowField(detail.detail_id, "disc"); },
    // Enter on the discount NUMBER moves onto the %/PKR toggle button (↑/↓ switch it there);
    // Enter on the toggle then continues to Amount.
    discountEnter(detail) { this.normalizeDiscount(detail); this.focusRowField(detail.detail_id, "disctoggle"); },
    amountEnter(detail, id) { this.setLineAmount(detail, id); this.focusSearch(); },
    // Round quantities to 3 decimals to avoid float drift (e.g. 0.1+0.2). Keeps
    // fractional selling (0.200 L, 2.750 KG) exact enough for stock + money.
    roundQty(v) { return Math.round((parseFloat(v) || 0) * 1000) / 1000; },
    // The price the customer pays per sale-unit for this line = pre-tax Net_price +
    // the per-unit tax (taxe). For the tax-free case this is just the unit price
    // (e.g. Rs.500/L), so amount ÷ this = quantity matches the plan's Oil example.
    // Per-unit discount for a line, matching the main Create Sale: fixed amount
    // (discount_Method "2") = the value off each unit; percentage ("1") = price × %.
    // Single source of truth used by both CaclulTotal and unitLinePrice.
    // Compact label for the per-line discount toggle button.
    discLabel(detail) {
      if (detail.discount_mode === "per_piece") return "PKR";
      return "%";                                                 // % of each piece
    },
    lineDiscountPerUnit(detail) {
      let disc = parseFloat(detail.discount) || 0;
      if (disc < 0) disc = 0;
      const baseNet = parseFloat(detail.Net_price) || 0;
      const qty = parseFloat(detail.quantity) || 1;
      // Fixed amount off EACH piece.
      if (detail.discount_mode === "per_piece") return Math.min(disc, baseNet);
      // Fixed amount off the WHOLE line → spread across the pieces (÷ qty).
      if (detail.discount_mode === "whole_line") return Math.min(qty > 0 ? disc / qty : disc, baseNet);
      // Percentage of the unit price.
      if (disc > 100) disc = 100;
      return baseNet * disc / 100;
    },
    unitLinePrice(detail) {
      const baseNet = parseFloat(detail.Net_price) || 0;
      return (baseNet - this.lineDiscountPerUnit(detail)) + (parseFloat(detail.taxe) || 0);
    },
    // "Sell by amount": the cashier types a money amount into the line total and we
    // back-calculate the quantity (amount ÷ unit line price). The quantity then flows
    // through the SAME cart/sale/stock engine — no separate inventory path (plan §7).
    setLineAmount(detail, id) {
      const price = this.unitLinePrice(detail);
      for (let i = 0; i < this.details.length; i++)
        if (this.details[i].detail_id === id) {
          const amount = parseFloat(this.details[i].subtotal);
          if (isNaN(amount) || price <= 0) return;      // can't derive a quantity
          let q = this.roundQty(amount / price);
          if (q < this.QTY_MIN) q = this.QTY_MIN;
          if (q > this.details[i].current) { this.makeToast("warning", "Low stock", "Warning"); q = this.details[i].current; }
          this.details[i].quantity = q;
        }
      this.CaclulTotal();   // re-derives the exact (qty-rounded) line total
    },
    increment_qty_scanner(code) {
      for (let i = 0; i < this.details.length; i++)
        if (this.details[i].code === code) {
          const next = this.roundQty(this.details[i].quantity + 1);
          if (!this.allowNegativeStock && next > this.details[i].current) this.makeToast("warning", "Low stock", "Warning");
          else { this.details[i].quantity = next; this.applyTierPrice(this.details[i]); }
        }
      this.CaclulTotal();
    },
    increment(id) {
      for (let i = 0; i < this.details.length; i++)
        if (this.details[i].detail_id === id) {
          const next = this.roundQty(this.details[i].quantity + 1);
          if (!this.allowNegativeStock && next > this.details[i].current) this.makeToast("warning", "Low stock", "Warning");
          else { this.details[i].quantity = next; this.applyTierPrice(this.details[i]); }
        }
      this.CaclulTotal();
    },
    decrement(detail, id) {
      for (let i = 0; i < this.details.length; i++)
        if (this.details[i].detail_id === id) {
          const next = this.roundQty(detail.quantity - 1);
          // Floor at the smallest sellable quantity, not at 1 — so decimal lines
          // (e.g. 2.5) can step down without being blocked or forced to an integer.
          if (next < this.QTY_MIN) this.makeToast("warning", "Minimum quantity reached", "Warning");
          else { this.details[i].quantity = next; this.applyTierPrice(this.details[i]); }
        }
      this.CaclulTotal();
    },
    Verified_Qty(detail, id) {
      for (let i = 0; i < this.details.length; i++)
        if (this.details[i].detail_id === id) {
          // NaN only while mid-typing (empty / "0.") — leave the value alone until a
          // number exists, so decimals like "0.2" can be typed digit by digit.
          if (isNaN(detail.quantity)) return;
          if (!this.allowNegativeStock && detail.quantity > detail.current) { this.makeToast("warning", "Low stock", "Warning"); this.details[i].quantity = detail.current; }
          else this.details[i].quantity = detail.quantity;
          this.applyTierPrice(this.details[i]);
        }
      this.CaclulTotal();
    },
    delete_Product_Detail(id) {
      this.bills[this.activeIndex].details = this.details.filter(d => d.detail_id !== id);
      if (this.selectedDetailId === id) this.selectedDetailId = null;
      this.CaclulTotal();
    },
    // Ask before removing a line from the sale — used by the cart "×" button AND by
    // the Esc-to-remove shortcut. Uses a DECLARED modal (reliable like pay_modal),
    // not msgBoxConfirm. While it's open the page keyboard dispatcher stands down
    // (removeConfirming), and @hidden always resets the flag so it can never stick.
    confirmRemove(detail) {
      if (!detail) return;
      this.pendingRemove = detail;
      this.removeConfirming = true;
      this.$bvModal.show('qs_confirm_remove');
    },
    // Fired when the Remove choice is confirmed.
    performRemove() {
      if (this.pendingRemove) this.delete_Product_Detail(this.pendingRemove.detail_id);
      this.pendingRemove = null;
      this.$nextTick(this.focusSearch);
    },
    // ----- Remove-dialog keyboard nav (← / → choose Keep vs Remove, Enter confirms) -----
    onRemoveShown() {
      this.removeChoice = 'remove';                 // default highlight = Remove (Enter removes)
      this.$nextTick(() => { const b = this.$refs.removeBtn; if (b && b.focus) b.focus(); });
    },
    pickRemoveChoice(choice) {
      this.removeChoice = choice;
      this.$nextTick(() => {
        const b = choice === 'remove' ? this.$refs.removeBtn : this.$refs.keepBtn;
        if (b && b.focus) b.focus();
      });
    },
    applyRemoveChoice() {
      if (this.removeChoice === 'remove') this.performRemoveAndClose();
      else this.keepRemove();
    },
    keepRemove() {
      this.pendingRemove = null;
      this.$bvModal.hide('qs_confirm_remove');
      this.$nextTick(this.focusSearch);
    },
    performRemoveAndClose() {
      this.performRemove();
      this.$bvModal.hide('qs_confirm_remove');
    },
    // ---------- cart selection + Esc/Ctrl+X behaviour ----------
    selectRow(id) { this.selectedDetailId = this.selectedDetailId === id ? null : id; },
    // The cart row currently targeted by hover / arrow keys (the highlighted one).
    activeCartDetail() {
      if (this.selectedDetailId == null) return null;
      return this.details.find(d => d.detail_id === this.selectedDetailId) || null;
    },
    // Move the active (highlighted) cart row up/down and keep it in view.
    moveCartSelection(dir) {
      const n = this.details.length;
      if (!n) return;
      let idx = this.details.findIndex(d => d.detail_id === this.selectedDetailId);
      if (idx === -1) idx = dir > 0 ? -1 : 0;   // nothing selected yet → step onto the first/last
      idx = (idx + dir + n) % n;
      this.selectedDetailId = this.details[idx].detail_id;
      this.$nextTick(() => {
        const el = this.$el.querySelector(".qs2-grid tbody tr.qs-row-sel");
        if (el && el.scrollIntoView) el.scrollIntoView({ block: "nearest" });
      });
    },
    // ↑/↓ = move the highlight between cart rows; Ctrl+D = remove the highlighted row.
    // Returns true when the event was consumed so the caller stops processing it.
    handleCartNav(e) {
      // F5 = jump into the cart list: highlight the first row (or keep the current one)
      // and drop focus out of any input so the ↑/↓ keys navigate rows right away.
      if (e.key === "F5") {
        if (!this.details.length) return false;
        e.preventDefault();
        if (this.activeCartDetail() == null) this.selectedDetailId = this.details[0].detail_id;
        if (this.isEditableTarget(document.activeElement) && document.activeElement.blur) document.activeElement.blur();
        this.$nextTick(() => {
          const el = this.$el.querySelector(".qs2-grid tbody tr.qs-row-sel");
          if (el && el.scrollIntoView) el.scrollIntoView({ block: "nearest" });
        });
        return true;
      }
      // Ctrl+D (or Cmd+D) removes the hovered / highlighted product — works even while
      // the cursor is in the search box, since the target row is tracked by hover/arrows.
      if ((e.ctrlKey || e.metaKey) && (e.key === "d" || e.key === "D")) {
        const detail = this.activeCartDetail();
        if (!detail) return false;
        e.preventDefault();
        this.confirmRemove(detail);
        return true;
      }
      // Arrow navigation only when NOT typing in a field and the search dropdown is closed
      // (inside inputs ↑/↓ stay native for qty/results; the dropdown owns them when open).
      if (e.key === "ArrowDown" || e.key === "ArrowUp") {
        if (this.isEditableTarget(e.target)) return false;
        if (this.product_filter.length) return false;
        if (!this.details.length) return false;
        e.preventDefault();
        this.moveCartSelection(e.key === "ArrowDown" ? 1 : -1);
        return true;
      }
      return false;
    },
    // Esc while focused in the SEARCH box: if the results dropdown is open, close
    // it first; otherwise remove the selected / most-recently-added product (so a
    // cashier can delete the last item without leaving the search field).
    searchEsc() {
      if (this.product_filter.length) { this.product_filter = []; this.highlightIndex = -1; }
      else this.removeSelectedOrLast();
    },
    // Esc in the cart area: remove the selected row, or the most-recently-added.
    // New products are prepended (added to the TOP), so the latest item is at index 0 —
    // NOT details[length-1] (that's the oldest / first-added).
    removeSelectedOrLast() {
      if (!this.details.length) return;
      if (this.removeConfirming) return;   // dialog already open — ignore repeat Esc
      const selected = this.selectedDetailId != null
        && this.details.some(d => d.detail_id === this.selectedDetailId);
      const detail = selected
        ? this.details.find(d => d.detail_id === this.selectedDetailId)
        : this.details[0];
      this.confirmRemove(detail);
    },
    // Esc inside Invoice Details: hide the panel; entered data is retained.
    closeInvoiceDetails() { this.showDetails = false; },
    // Fired on blur / Enter of a line's discount box: treat empty as 0, and cap at 100
    // ONLY in percent mode (a fixed amount can exceed 100). Kept OUT of CaclulTotal so
    // mid-typing (an empty box) is never overwritten.
    normalizeDiscount(detail) {
      let d = parseFloat(detail.discount);
      if (isNaN(d) || d < 0) d = 0;
      if ((detail.discount_mode === "percent" || detail.discount_mode === "percent_line") && d > 100) d = 100;   // percent capped at 100%
      detail.discount = d;
      this.CaclulTotal();
    },
    // Cycle a line's discount mode: percent → per piece → whole line → percent.
    // discount_Method is kept in sync for the server ("1" = %, "2" = fixed).
    toggleLineDiscountType(detail) {
      const order = ["percent", "per_piece"];
      const next = order[(order.indexOf(detail.discount_mode) + 1) % order.length];
      detail.discount_mode = next;
      detail.discount_Method = (next === "percent" || next === "percent_line") ? "1" : "2";
      this.normalizeDiscount(detail);   // re-clamp for the new mode (e.g. % ≤ 100)
    },
    // Dual per-line discount columns (grid): DISC % and FLAT DISC are two inputs backed by the
    // SAME single discount value + mode. Typing in one sets its mode (and clears the other,
    // since a line can carry ONE discount). normalizeDiscount() clamps + recalculates totals.
    setDiscPercent(detail, v) {
      detail.discount_mode = "percent";
      detail.discount_Method = "1";
      detail.discount = parseFloat(v) || 0;
      this.normalizeDiscount(detail);
    },
    setDiscFlat(detail, v) {
      detail.discount_mode = "per_piece";
      detail.discount_Method = "2";
      detail.discount = parseFloat(v) || 0;
      this.normalizeDiscount(detail);
    },
    // Estimate-style per-line recalc: editable Amount (Unit Price) + Discount % + Flat Discount,
    // with the product's tax (read-only, Excl/Incl). Feeds Quick Sale's CaclulTotal, which does
    // `net = Net_price − lineDiscountPerUnit` then `subtotal = qty*net + qty*taxe`. So we express
    // the combined discount as a per-piece amount (mode per_piece → lineDiscountPerUnit returns it)
    // and set Net_price/taxe so the sums land exactly right for both Excl and Incl tax.
    // Seed a line's discount from the product's default discount (percent → %, amount → PKR/unit).
    applyDefaultDiscount(line) {
      const v = parseFloat(line.default_discount) || 0;
      if (v <= 0) return;
      if ((line.default_discount_type || "percent") === "amount") {
        line.discount_flat_input = v;                        // fixed PKR off each unit
      } else {
        line.discount_input = Math.min(100, v);              // percentage
      }
    },
    recalcLine(detail) {
      const unitPrice = parseFloat(detail.Unit_price) || 0;
      // Keep the raw discount inputs valid: % within 0–100, flat within 0–unit price (never
      // negative). Blank is preserved; only an out-of-range value is corrected.
      if (detail.discount_input !== "" && detail.discount_input != null) {
        let p = parseFloat(detail.discount_input); if (isNaN(p) || p < 0) p = 0; if (p > 100) p = 100;
        if (p !== parseFloat(detail.discount_input)) detail.discount_input = p;
      }
      if (detail.discount_flat_input !== "" && detail.discount_flat_input != null) {
        let fl = parseFloat(detail.discount_flat_input); if (isNaN(fl) || fl < 0) fl = 0; if (fl > unitPrice) fl = unitPrice;
        if (fl !== parseFloat(detail.discount_flat_input)) detail.discount_flat_input = fl;
      }
      const pct  = parseFloat(detail.discount_input) || 0;
      const flat = parseFloat(detail.discount_flat_input) || 0;
      const taxPct = parseFloat(detail.tax_percent) || 0;
      let discNet = (unitPrice * pct / 100) + flat;      // combined per-piece discount
      if (discNet < 0) discNet = 0;
      if (discNet > unitPrice) discNet = unitPrice;
      detail.DiscountNet = discNet;
      detail.discount = discNet;
      detail.discount_mode = "per_piece";   // lineDiscountPerUnit returns discNet
      detail.discount_Method = "2";
      const base = unitPrice - discNet;      // pre-tax, post-discount unit price
      if (String(detail.tax_method) === "2") {
        // Inclusive: tax is already inside the price
        detail.taxe = (100 + taxPct) > 0 ? (base * taxPct / (100 + taxPct)) : 0;
        detail.Net_price = unitPrice - detail.taxe;
      } else {
        // Exclusive: tax added on top
        detail.taxe = taxPct * base / 100;
        detail.Net_price = unitPrice;
      }
      this.CaclulTotal();
    },
    // Discount % and Flat Discount are mutually exclusive per line. On Enter in the % field:
    // if a % is set, the Flat field is disabled → jump to search; otherwise move into Flat.
    discEnterNext(detail) {
      if ((parseFloat(detail.discount_input) || 0) > 0) this.focusSearch();
      else this.focusRowField(detail.detail_id, "flat");
    },
    // ↑/↓ arrows in a line's discount box: step by 1, clamp like normalizeDiscount
    // (floor 0; percent mode also capped at 100), then recalc totals.
    stepLineDiscount(detail, delta) {
      let d = (parseFloat(detail.discount) || 0) + delta;
      if (d < 0) d = 0;
      if ((detail.discount_mode === "percent" || detail.discount_mode === "percent_line") && d > 100) d = 100;   // percent capped at 100%
      detail.discount = d;
      this.CaclulTotal();
    },
    // ↑/↓ arrows in a line's amount box: step the amount by 1 (floor 0), then
    // re-derive the quantity through the same "sell by amount" path (setLineAmount).
    stepLineAmount(detail, id, delta) {
      let a = (parseFloat(detail.subtotal) || 0) + delta;
      if (a < 0) a = 0;
      detail.subtotal = a;
      this.setLineAmount(detail, id);
    },
    CaclulTotal() {
      // Order-level tax AND discount each support a fixed amount (PKR) OR a percentage,
      // chosen by the PKR/% toggle (sale.tax_type / sale.discount_type). Default any bill
      // restored from an older saved state (missing the field) to percent.
      if (this.sale.discount_type !== "amount") this.sale.discount_type = "percent";
      if (this.sale.tax_type !== "amount") this.sale.tax_type = "percent";
      // Tax / discount / shipping can never be negative — clamp any typed negative back to 0
      if (!(this.sale.tax_rate >= 0)) this.sale.tax_rate = 0;
      if (!(this.sale.discount >= 0)) this.sale.discount = 0;
      if (!(this.sale.shipping >= 0)) this.sale.shipping = 0;
      this.total = 0;
      for (let i = 0; i < this.details.length; i++) {
        // Coerce quantity to a number so an empty / mid-typing field never turns the
        // whole total into NaN; a blank line just contributes 0 until filled.
        const q = parseFloat(this.details[i].quantity) || 0;
        // Per-line discount — percentage (discount_Method "1") or fixed amount per unit
        // ("2"), chosen by the per-line %/PKR toggle. Read-only here: compute the math
        // but DON'T write the typed value back to the field, otherwise clearing the box
        // would instantly refill it and the cashier could never edit it. Final clamp
        // runs on blur / Enter via normalizeDiscount(); an empty field counts as 0.
        const baseNet = parseFloat(this.details[i].Net_price) || 0;
        const discPerUnit = this.lineDiscountPerUnit(this.details[i]);
        this.details[i].DiscountNet = discPerUnit;
        const net = baseNet - discPerUnit;
        const tax = (this.details[i].taxe || 0) * q;
        this.details[i].subtotal = Math.round((q * net + tax) * 100) / 100;
        this.total = parseFloat(this.total + this.details[i].subtotal);
      }
      // Order-level discount: either a flat amount or a percentage of the subtotal,
      // chosen by the amount/% toggle (sale.discount_type, default "amount"). Clamp the
      // percentage to 100 for the MATH only — the input value itself is left as typed
      // (normalised at submit) so the box can be cleared/edited freely.
      let od = parseFloat(this.sale.discount) || 0;
      if (od < 0) od = 0;
      let discountAmount;
      if (this.sale.discount_type === "percent") {
        discountAmount = this.total * Math.min(od, 100) / 100;
      } else {
        discountAmount = od;
      }
      this.discountShown = Math.round(discountAmount * 100) / 100;
      // Post-discount subtotal — clamp at 0 so an over-large fixed discount can't drive the
      // base (and the server's matching recompute) negative.
      const twd = Math.max(parseFloat(this.total - discountAmount) || 0, 0);
      if (this.sale.tax_type === "amount") {
        // Fixed tax amount (PKR), clamped ≥ 0, applied on top of the post-discount subtotal.
        this.sale.TaxNet = Math.max(parseFloat(this.sale.tax_rate) || 0, 0);
      } else {
        this.sale.TaxNet = parseFloat((twd * (this.sale.tax_rate || 0)) / 100) || 0;
      }
      // Automatic round-off: always round the grand total UP to a whole number so there are
      // never paise/decimals to collect (e.g. 1908.10 → 1909, 1908.5 → 1909). This is what
      // "Total due", the Pay button, and the offline payload all use.
      this.GrandTotal = Math.ceil(twd + this.sale.TaxNet + (this.sale.shipping || 0)) || 0;
    },
    // Flip the order-level discount between a fixed amount (PKR) and a percentage.
    toggleDiscountType() {
      this.sale.discount_type = this.sale.discount_type === "percent" ? "amount" : "percent";
      this.CaclulTotal();
      this.rememberAdjust();
    },
    // Flip the order-level tax between a fixed amount (PKR) and a percentage.
    toggleTaxType() {
      this.sale.tax_type = this.sale.tax_type === "percent" ? "amount" : "percent";
      this.CaclulTotal();
      this.rememberAdjust();
    },

    // ---------- pending credit (udhaar) ----------
    // Open the popup listing every customer who still owes on a credit sale. Needs the
    // server (the figures are computed from live sales), so it's online-only.
    openPendingDues() {
      if (!this.isOnline) { this.makeToast("warning", "Pending credit is available online.", "Offline"); return; }
      this.duesLoading = true;
      this.dues = [];
      this.$bvModal.show("qs_pending_dues");
      axios.get("clients_pending_dues").then(r => {
        this.dues = (r.data && r.data.clients) ? r.data.clients : [];
      }).catch(() => {
        this.makeToast("danger", "Could not load pending credit.", "Failed");
      }).finally(() => { this.duesLoading = false; });
    },
    // Pick a debtor into the current bill (e.g. to sell them more or take a payment),
    // then close the popup.
    pickDueCustomer(c) {
      this.sale.client_id = c.id;
      this.$bvModal.hide("qs_pending_dues");
      this.makeToast("success", c.name + " selected (" + this.currencySym + " " + this.money(c.due) + " due).", "Customer");
    },
    // Open the "Pay due" popup for a debtor (amount defaults to the full due).
    openPayDue(c) {
      const due = parseFloat(c.due) || 0;
      this.payDue = { client_id: c.id, name: c.name, due: due, amount: due, Reglement: "cash", notes: "" };
      this.$bvModal.show("qs_pay_due");
    },
    // Record the payment against the customer's unpaid bills (server spreads it oldest-first),
    // then refresh the pending-credit list so the balance updates in place.
    submitPayDue() {
      let amt = parseFloat(this.payDue.amount) || 0;
      if (amt <= 0) { this.makeToast("warning", "Enter an amount.", "Required"); return; }
      if (amt > this.payDue.due + 0.009) amt = this.payDue.due;   // never over-pay the due
      this.payingDue = true;
      axios.post("clients_pay_due", {
        client_id: this.payDue.client_id,
        amount: amt,
        Reglement: this.payDue.Reglement,
        account_id: null,
        notes: this.payDue.notes || "",
      })
        .then(() => {
          this.makeToast("success", this.currencySym + " " + this.money(amt) + " received from " + this.payDue.name + ".", "Paid");
          this.$bvModal.hide("qs_pay_due");
          // Refresh the open pending-credit list in place.
          axios.get("clients_pending_dues").then(r => { this.dues = (r.data && r.data.clients) ? r.data.clients : []; }).catch(() => {});
        })
        .catch(e => {
          const s = e && e.response && e.response.status;
          this.makeToast("danger", s === 403 ? "You don't have permission to collect dues." : "Could not record the payment.", "Failed");
        })
        .finally(() => { this.payingDue = false; });
    },
    // Friendly label for a payment method value (the stored Reglement stays lowercase).
    methodLabel(m) {
      const labels = {
        cash: "Cash", easypaisa: "Easypaisa", jazzcash: "JazzCash",
        bank: "Bank Account", raast: "Raast", credit: "Credit (Udhaar)",
      };
      if (labels[m]) return labels[m];
      return m ? m.charAt(0).toUpperCase() + m.slice(1) : m;
    },
    // "Credit (Udhaar)" selected in the Method dropdown = put the WHOLE sale on the
    // customer's account (pay nothing now). Needs a named customer; if none is selected
    // we revert to cash. Sets Amount Received to 0 so the sale completes as full credit.
    onMethodChange() {
      if (this.payment.Reglement !== "credit") return;
      if (!this.canCredit) {
        this.makeToast("warning",
          this.$featureOn('credit_sale')
            ? "Select a customer, or tick “Save as a new customer” with a name and phone, before choosing Credit (Udhaar)."
            : "Credit (Udhaar) sales are turned off for this shop.", "Select the customer");
        this.payment.Reglement = "cash";
        return;
      }
      this.payment.received_amount = 0;   // full credit → entire GrandTotal becomes due
      this.payOpen = true;
    },
    // ---------- payment ----------
    openPayment() {
      if (!this.sale.client_id) { this.makeToast("danger", "Choose a customer", "Failed"); return; }
      if (!this.sale.warehouse_id) { this.makeToast("danger", "Choose a warehouse", "Failed"); return; }
      if (!this.details.length) return;
      this.payment.received_amount = this.GrandTotal;
      // Keep whatever method the cashier picked (e.g. Easypaisa). It defaults to Cash on load
      // and is reset to Cash after each completed sale (resetPayment), so opening the panel must
      // NOT force it back to cash — that was overwriting a deliberate selection on Ctrl+P.
      // Payment is now INLINE (bottom of the page). Focus + select the Amount Received field
      // and scroll it into view; @focus sets payOpen so Enter confirms the sale.
      this.payOpen = true;
      this.$nextTick(() => {
        const el = this.$refs.payAmount;
        if (el) { if (el.scrollIntoView) el.scrollIntoView({ block: "center" }); el.focus(); if (el.select) el.select(); }
      });
    },
    closePayment() { this.payOpen = false; },
    // Reset the payment panel back to its defaults after a sale completes, so the NEXT sale
    // always starts on Cash (the method is a single shared object, not per-bill — without this
    // it would keep whatever the last sale used, e.g. Easypaisa).
    resetPayment() {
      this.payment.Reglement = "cash";
      this.payment.received_amount = "";
      this.payment.account_id = "";
      this.payment.notes = "";
      this.payment.amount = 0;
    },

    // ---------- Pay by QR (manual confirm) ----------
    // Open the QR modal for the current bill. Needs a non-empty cart; the modal shows the
    // shop's payment number as a QR + the amount. Confirmation is manual (confirmPayQr).
    openPayQr() {
      if (!this.details.length) {
        this.makeToast("warning", "Add at least one item first.", "Nothing to pay");
        return;
      }
      if (!this.payqrAvailable) {
        this.makeToast("warning", "Set a payment number in POS Settings → Pay by QR.", "Not configured");
        return;
      }
      // Open the modal on the method chosen in the Method dropdown (Easypaisa / JazzCash /
      // Bank / Raast). If that method has no QR, the modal shows the "no QR added" message.
      // For a non-QR method (cash / credit) fall back to the shop's default/first QR method.
      const sel = this.payment.Reglement;
      this.payqrMethod = this.payqrMethodList.some(m => m.key === sel) ? sel : this.payqrCurrentKey;
      this.$bvModal.show("qs_payqr");
    },
    // The cashier has visually confirmed the customer paid: record it as a normal, fully-paid
    // sale through the existing payment path. The method is the wallet the QR showed
    // (easypaisa / jazzcash / bank / raast), so the payment records exactly how it was paid.
    confirmPayQr() {
      if (!this.details.length) return;
      this.payment.Reglement = this.payqrCurrentKey || "cash";
      this.payment.received_amount = this.GrandTotal;   // mark as paid in full
      this.$bvModal.hide("qs_payqr");
      this.$nextTick(() => this.Submit_Payment());
    },

    // Build the exact payload posted to pos/create_pos. Reused for BOTH the online
    // POST and the offline outbox, so a synced offline sale is byte-for-byte the same
    // request the server would have received online.
    buildSalePayload(received, amount) {
      return {
        client_id: this.sale.client_id,
        warehouse_id: this.sale.warehouse_id,
        // Order-level tax: a percentage in `tax_rate` OR a fixed PKR amount in `tax_amount`
        // (never both). `TaxNet` is the resolved tax in currency either way. The server
        // re-verifies the grand total using the same two-field split, so a fixed tax survives.
        tax_rate: this.sale.tax_type === "amount" ? 0 : (this.sale.tax_rate || 0),
        tax_amount: this.sale.tax_type === "amount" ? Math.max(0, parseFloat(this.sale.tax_rate) || 0) : 0,
        TaxNet: this.sale.TaxNet || 0,
        // Store discount the same way the main Create Sale does: a flat amount in
        // `discount` OR a percentage (0–100) in `discount_percentage`, never both.
        discount: this.sale.discount_type === "percent" ? 0 : (parseFloat(this.sale.discount) || 0),
        discount_percentage: this.sale.discount_type === "percent" ? Math.min(100, Math.max(0, parseFloat(this.sale.discount) || 0)) : 0,
        shipping: this.sale.shipping || 0,
        notes: this.phoneBillNote(this.sale.notes || ""),
        // When this bill was loaded from a phone "Sell here" sale: tell the server which request to
        // mark approved, and stamp "Sold by 📱 <salesman>" on the completed sale.
        mobile_sale_id: (this.activeBill && this.activeBill._mobileSaleId) || null,
        sold_by_label: (this.activeBill && this.activeBill._salesman) ? ("📱 " + this.activeBill._salesman) : null,
        // Keep the scanned original bill: link it to this sale once created (record-keeping).
        bill_scan_id: (this.activeBill && this.activeBill._billScanId) || null,
        customer_name: this.sale.customer_name || "",
        customer_phone: this.sale.customer_phone || "",
        customer_address: this.sale.customer_address || "",
        note: this.sale.note || "",
        // Send line discounts in the two forms the server understands (method "1" = %,
        // "2" = fixed PER PIECE). A "whole line" discount is spread across the pieces
        // (÷ qty) and sent per-piece, so the stored sale + reports stay consistent.
        details: this.details.map(d => {
          if (d.discount_mode === "whole_line") {
            const qty = parseFloat(d.quantity) || 1;
            return { ...d, discount_Method: "2", discount: qty > 0 ? (parseFloat(d.discount) || 0) / qty : (parseFloat(d.discount) || 0) };
          }
          return { ...d, discount_Method: (d.discount_mode === "percent" || d.discount_mode === "percent_line") ? "1" : "2" };
        }),
        GrandTotal: this.GrandTotal,
        payment: this.payment,
        account_id: this.payment.account_id,
        amount: parseFloat(amount).toFixed(2),
        received_amount: parseFloat(received).toFixed(2),
        change: parseFloat(Math.max(0, received - amount)).toFixed(2),
      };
    },
    // Pay-time stock guard: a product added earlier may now be OUT OF STOCK (or the quantity
    // exceeds what's left). Return the offending lines so the sale can be blocked with a clear,
    // product-named message. Skips services, non-stock-managed items and "keep stock" lines.
    stockIssues() {
      // When EDITING an existing sale, the live warehouse stock already excludes the quantities
      // this sale previously consumed, so a client-side "out of stock" guard would wrongly block
      // the edit. The backend update() atomically reverses the old quantities then re-applies the
      // new ones, so stock is enforced there — skip the pay-time guard in edit mode.
      if (this.editMode) return [];
      if (this.allowNegativeStock) return [];   // shop allows negative sales → no oversell block
      const issues = [];
      for (const d of this.details) {
        if (d.keep_stock || d.product_type === "is_service") continue;
        const p = (this.products_pos || []).find(
          (x) => String(x.id) === String(d.product_id) && String(x.product_variant_id) === String(d.product_variant_id)
        );
        let avail;
        if (p) {
          if (!p.manage_stock) continue;   // this product doesn't track stock → never blocked
          avail = parseFloat(this.remainingStock(p));
        } else {
          avail = parseFloat(d.current);   // fall back to the stock captured when it was added
        }
        if (isNaN(avail)) continue;
        const qty = parseFloat(d.quantity) || 0;
        if (avail <= 0 || qty > avail) issues.push({ name: d.name, available: avail });
      }
      return issues;
    },
    Submit_Payment() {
      // EDIT MODE: the payment panel is hidden, but the pay shortcut (e.g. CTRL+P) still maps
      // here — route it to the update path so an edit can never create a second POS sale.
      if (this.editMode) { this.updateSale(); return; }
      // A line with no quantity would be a zero-total sale — never let it complete. Name the lines
      // and drop the cursor into the first one's Qty.
      const noQty = (this.details || []).filter(d => !(parseFloat(d.quantity) > 0));
      if (noQty.length) {
        this.makeToast("danger", "Enter a quantity for: " + noQty.map(d => d.name || d.code).join(", "), "Quantity needed");
        this.$nextTick(() => { if (noQty[0]) this.focusRowField(noQty[0].detail_id, "qty"); });
        return;
      }
      // SAVE-AS-NEW-CUSTOMER: if the cashier ticked it in Invoice Details, create the customer
      // (Name + Phone required) and attach the sale to it, THEN continue the payment.
      if (this.sale.save_customer && !this.sale._customer_saved) {
        this.saveInvoiceCustomerThenPay();
        return;
      }
      // WHOLESALE GATE: if "Sell at Wholesale Rate" is on and some cart items still have no
      // wholesale rate (e.g. the toggle was ticked before the products were added), prompt for
      // those rates before taking payment. Entering them (or skipping) resumes the sale, so the
      // cashier is never silently charged retail on a wholesale bill.
      if (this.wholesaleOn && !this.wholesalePayChecked) {
        const missing = this.missingWholesaleLines();
        if (missing.length) { this.openWholesaleSetup(missing, true); return; }
      }
      // A SHORT payment (less than the total due) is allowed ONLY as a CREDIT sale
      // (udhaar): the unpaid balance is recorded against the customer. That needs a real,
      // named customer — a Walk-in has no ledger to owe against — so block a short payment
      // when none is selected. Overpayment is always fine (→ change) and an empty field
      // counts as "pay exact", so neither is short. Guarded here too so the CTRL+P
      // shortcut can't bypass the disabled button.
      if (this.payShort && !this.canCredit) {
        this.makeToast("danger",
          "Short payment (" + this.currencySym + " " + this.money(parseFloat(this.payment.received_amount) || 0) +
          " of " + this.currencySym + " " + this.money(this.GrandTotal) +
          "). Select a customer, or tick “Save as a new customer” with a name and phone, to put the " +
          this.currencySym + " " + this.money(this.creditDue) +
          " balance on credit — or collect the full amount.", "Select the customer");
        this.$nextTick(() => { if (this.$refs.payAmount) { this.$refs.payAmount.focus(); this.$refs.payAmount.select(); } });
        return;
      }
      // Block the sale if any cart item is now out of stock / oversold, naming the product(s).
      const issues = this.stockIssues();
      if (issues.length) {
        const msg = issues.length === 1
          ? ('"' + issues[0].name + '" is out of stock (available: ' + issues[0].available + '). Remove it or reduce the quantity to continue.')
          : (issues.length + " items are out of stock: " + issues.map((i) => i.name).join(", ") + ". Remove them or reduce quantities to continue.");
        this.makeToast("danger", msg, "Out of stock");
        return;
      }
      this.paymentProcessing = true;
      NProgress.start(); NProgress.set(0.1);
      // An EMPTY field means "pay exact" (= GrandTotal); a typed value (including 0) is
      // taken as-is so a full-credit sale (pay nothing now) is possible.
      const rawReceived = this.payment.received_amount;
      const received = (rawReceived === "" || rawReceived === null || rawReceived === undefined)
        ? this.GrandTotal
        : (parseFloat(rawReceived) || 0);
      // The money that counts as PAID is capped at what was received (never more than the
      // total). When received < total the shortfall becomes the customer's due — the server
      // computes payment_statut (partial/unpaid) and skips the payment row when amount is 0.
      const amount = Math.min(received, this.GrandTotal);
      this.payment.amount = amount;
      // Capture credit details now — the cart/payment may be reset before the response.
      const wasCredit = this.isCredit;
      const creditDueAmt = this.creditDue;
      const creditCustomer = this.customerLabel;
      const payload = this.buildSalePayload(received, amount);

      // OFFLINE: don't hit the network — queue the sale on the device instead.
      if (!this.isOnline) {
        if (!this.offlineEnabled) {
          this.paymentProcessing = false; NProgress.done();
          this.makeToast("danger", "Offline mode is disabled for your company. Reconnect to the internet to complete the sale.", "Offline disabled");
          return;
        }
        this._gotoSalesAfterSale = false;   // offline sale isn't in All Sales yet — no redirect
        this.saveOfflineSale(payload); return;
      }

      // ONLINE: unchanged behaviour.
      axios.post("pos/create_pos", payload).then(response => {
        this.paymentProcessing = false; NProgress.done();
        if (response.data.success === true) {
          this.payOpen = false;
          this.makeToast("success",
            wasCredit
              ? ("Credit sale saved — " + this.currencySym + " " + this.money(creditDueAmt) + " due from " + creditCustomer)
              : "Sale completed",
            "Success");
          // Save proof: a credit sale always auto-saves the invoice PDF as proof; and for ANY
          // sale we upload the payment-proof photos the cashier captured (Easypaisa / JazzCash /
          // bank screenshot, receipt, signed slip, etc.) against the new sale.
          const proofs = this.proofFiles.slice();
          this.proofFiles = [];
          const paidBill = this.bills[this.activeIndex];
          if (paidBill) this.$delete(this.billProofs, paidBill.id);   // the bill is finished — drop its parked proofs
          this.lastSaleHadProof = proofs.length > 0;   // enables the after-sale "Download proof" button
          if (response.data.id) {
            if (wasCredit) this.generateInvoiceProof(response.data.id);
            if (proofs.length) this.uploadProofs(response.data.id, proofs);
          }
          // Offer to WhatsApp the invoice to the customer (free wa.me link).
          this.lastSale = response.data.id ? { id: response.data.id } : null;
          // If a phone sale was just completed, drop the "Mobile sales" badge count.
          if (paidBill && paidBill._mobileSaleId) this.pollMobileSales();
          this.bills.splice(this.activeIndex, 1);
          if (!this.bills.length) this.bills.push(this.emptyBill("Bill 1"));
          this.activeIndex = 0;
          this.resetPayment();          // next sale starts on Cash
          this.loadProducts();
          this.CaclulTotal();
          this.$nextTick(this.focusSearch);
          // Scanned-bill workflow: go straight to the All Sales list where the new sale appears.
          if (this._gotoSalesAfterSale) {
            this._gotoSalesAfterSale = false;
            this.$router.push("/app/sales/list").catch(() => {});
          }
        }
      }).catch((e) => {
        this._gotoSalesAfterSale = false;   // don't carry a scanned-bill redirect into a later sale
        const resp = e && e.response;
        const status = resp ? resp.status : 0;
        // NEVER LOSE A SALE. A 422/403 is a genuine business rejection (out of stock /
        // validation / not allowed) — show it and stop. ANYTHING ELSE (the bundled DB is down
        // → 500/401, or the server is unreachable → no response) is an INFRASTRUCTURE failure:
        // the sale is valid, we just couldn't reach the database this instant. Fall back to the
        // offline save path (device outbox + server-side spool file), exactly as if we'd been
        // offline — it uploads automatically the moment the DB/connection is back (the desktop's
        // self-heal restarts the DB within a few seconds). This closes the window where a sale
        // made during a DB blip was lost.
        if (status !== 422 && status !== 403 && this.offlineEnabled) {
          this.saveOfflineSale(payload); // sets paymentProcessing=false + shows "Saved offline"
          return;
        }
        this.paymentProcessing = false; NProgress.done();
        const msg = (resp && resp.data && resp.data.message)
          ? resp.data.message
          : "Payment failed — nothing was saved";
        this.makeToast("danger", msg, "Failed");
      });
    },
    // Save a sale to the device outbox while offline. Enforces the 90-day window
    // (decision #4): after 90 days without a successful sync the device must reconnect
    // before selling again. The queued sale uploads automatically on reconnect
    // (Phase 4) and only then gets its real invoice number.
    saveOfflineSale(payload) {
      // Images can't ride the offline queue (no server sale id yet) — tell the cashier to add
      // the proof from Credit History once it syncs, and drop the picked files.
      if (this.proofFiles.length) {
        this.makeToast("info", "Saved offline — add the payment-proof photo from the sale's detail page once this sale syncs.", "Proof pending");
        this.proofFiles = [];
      }
      withinOfflineWindow().then(allowed => {
        if (!allowed) {
          this.paymentProcessing = false; NProgress.done();
          this.makeToast("danger", "Offline limit reached (90 days). Reconnect to the internet and sync before making more sales.", "Offline limit");
          return;
        }
        // Take a REAL invoice number from the pre-allocated pool if one is available,
        // so the receipt shows its final number now; else fall back to a provisional.
        // getNext() failing must NEVER block the sale — treat any error as "no number".
        numberPool.getNext().catch(() => null).then((realRef) => {
          const uuid = this.uuidv4();
          const displayRef = realRef ? realRef : ("OFFLINE-" + uuid.slice(0, 8).toUpperCase());
          const record = Object.assign({}, payload, {
            client_uuid: uuid,
            offline_saved_at: Date.now(),
            reserved_ref: realRef || null,       // server uses this exact number on sync
            provisional_ref: displayRef,
          });
          offlineDb.put("outbox", record).then(() => {
            // Belt-and-suspenders: also back this sale up to the SERVER spool file, so it
            // survives even if this browser's storage is wiped before it syncs. Fire-and-
            // forget — the outbox above is the primary store; this must never block the sale.
            serverSpool.push("sale", record);
            this.paymentProcessing = false; NProgress.done();
            this.payOpen = false;
            const msg = realRef
              ? ("Saved offline — invoice " + realRef + ". Uploads automatically when online.")
              : ("Saved offline — " + displayRef + ". Final invoice is assigned when this uploads.");
            this.makeToast("success", msg, "Saved offline");
            this.bills.splice(this.activeIndex, 1);
            if (!this.bills.length) this.bills.push(this.emptyBill("Bill 1"));
            this.activeIndex = 0;
            this.resetPayment();          // next sale starts on Cash
            this.CaclulTotal();
            this.computeOfflineDeltas();   // badge reflects the just-sold quantity immediately
            this.$store.dispatch("offline/refreshPending");
            // Kick the outbox drain so this sale uploads as soon as the DB/connection is back.
            // On the desktop the connection never "flips" (local server is always up), so the
            // normal reconnect-trigger never fires — without this, a sale queued during a DB
            // blip would sit until the next launch. drainOutbox self-retries with backoff, so
            // one nudge (after the self-heal has had a moment to restart the DB) is enough.
            setTimeout(() => { try { drainOutbox(); } catch (e) { /* ignore */ } }, 3500);
            this.$nextTick(this.focusSearch);
          }).catch(() => {
            this.paymentProcessing = false; NProgress.done();
            this.makeToast("danger", "Could not save the sale on this device.", "Failed");
          });
        });
      });
    },
    // Keep the offline invoice-number pool topped up while online (no-op offline / when
    // healthy). Passing the warehouse lets the server resolve the company for a super-admin.
    refillNumberPool() {
      if (!this.isOnline) return;
      numberPool.refillIfLow(this.sale && this.sale.warehouse_id).catch(() => {});
    },
    // RFC-4122 v4 UUID, minted on the device as the sale's idempotency key.
    uuidv4() {
      if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID();
      return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, c => {
        const r = window.crypto && window.crypto.getRandomValues
          ? window.crypto.getRandomValues(new Uint8Array(1))[0] & 15
          : Math.floor(Math.random() * 16);
        const v = c === "x" ? r : (r & 0x3) | 0x8;
        return v.toString(16);
      });
    },

    // ---------- keyboard shortcuts (single source of truth) ----------
    // Load the effective map for THIS user (config -> company -> user). Fetched
    // from the API so a refresh always reflects the user's current config and
    // no Quick Sale code changes are needed to rebind a key.
    loadShortcuts() {
      axios.get("quick_sale/shortcuts").then(response => {
        if (response.data && response.data.shortcuts) {
          this.shortcuts = Object.assign({}, this.shortcuts, response.data.shortcuts);
        }
        this.buildReverseMap();
      }).catch(() => { this.buildReverseMap(); });
    },
    buildReverseMap() {
      const map = {};
      Object.keys(this.shortcuts).forEach(action => {
        const key = (this.shortcuts[action] || "").toUpperCase();
        if (key) map[key] = action;
      });
      this.keyToAction = map;
    },
    // Turn a keydown event into the same canonical token the backend stores.
    eventToToken(e) {
      let k = e.key;
      if (!k) return "";
      if (["Control", "Alt", "Shift", "Meta"].includes(k)) return ""; // modifier alone
      k = k.toUpperCase();
      if (k === "ESCAPE") k = "ESC";
      if (k === "RETURN") k = "ENTER";
      if (k === " ") k = "SPACE";
      const parts = [];
      if (e.ctrlKey) parts.push("CTRL");
      if (e.altKey) parts.push("ALT");
      parts.push(k);
      return parts.join("+");
    },
    isEditableTarget(el) {
      if (!el) return false;
      const tag = el.tagName;
      return tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT" || el.isContentEditable;
    },
    // A focused button / link activates itself on Enter (and Space) natively — so if
    // the user Tabs to the "×" remove button and presses Enter, that must trigger the
    // button, not the page's "Enter = add product" shortcut.
    isActivatableTarget(el) {
      if (!el) return false;
      const tag = el.tagName;
      return tag === "BUTTON" || tag === "A" || (el.getAttribute && el.getAttribute("role") === "button");
    },
    onGlobalKey(e) {
      // While the remove-confirmation dialog is open, let it own the keyboard
      // (Enter = Remove, Esc = Keep) instead of the page shortcuts.
      if (this.removeConfirming) return;
      // Add-customer popup open: any page shortcut (F2/F3/F4/Ctrl+I/Alt+N…) dismisses it instead
      // of acting behind it. Enter/Esc/Tab/Arrows stay native so the in-popup field flow + the
      // discard-confirm box keep working.
      if (this.newCustOpen || this.confirmOpen || this.clearConfirmOpen || this.discardConfirmOpen) {
        const t = this.eventToToken(e);
        // Keep in-popup keys native so the field flow + the confirm boxes keep working.
        if (!t || t === "ENTER" || t === "ESC" || t === "TAB" || t.indexOf("ARROW") === 0) return;
        // ANY shortcut-style key (an F-key or a modifier combo like Ctrl+Alt+A) dismisses the
        // popup — including app-shell nav shortcuts handled by a different listener. We do NOT
        // preventDefault, so that nav shortcut still fires (e.g. opens its top-menu/submenu).
        if (/^F\d+$/.test(t) || t.indexOf("+") !== -1) {
          this.$bvModal.hide("qs_newcust_confirm");
          this.$bvModal.hide("qs_new_customer");
          this.$bvModal.hide("qs_clear_confirm");
          this.$bvModal.hide("qs_discard_confirm");
        }
        return;
      }
      // Cart-row navigation (↑/↓ move the active row, Ctrl+D removes it) is handled
      // before the configurable-shortcut lookup so it works regardless of key config.
      if (this.handleCartNav(e)) return;
      const token = this.eventToToken(e);
      if (!token) return;
      const action = this.keyToAction[token];
      if (!action) return; // not one of our shortcuts — leave default behaviour
      // While typing in a field (incl. barcode scanner + search box), only
      // F-keys and modifier combos act globally; ENTER/ESC/ARROWS/TAB stay
      // native so search, scanning and inline navigation keep working.
      const isFnOrCombo = /^F\d+$/.test(token) || token.indexOf("+") !== -1;
      if (this.isEditableTarget(e.target) && !isFnOrCombo) return;
      // Enter on a focused button/link (e.g. the "×" remove button reached via Tab)
      // must activate that control natively rather than be hijacked as "add product".
      if (token === "ENTER" && this.isActivatableTarget(e.target)) return;
      e.preventDefault();
      this.runAction(action);
    },
    // ---------- Sales popup (Alt+R): find any sale → Print / Return / Ignore ----------
    openSalesLookup() {
      this.salesLookup.open = true;
      this.salesLookup.page = 1;
      this.$bvModal.show("qs_sales_lookup");
      this.fetchSalesLookup();
    },
    // Debounced search/filter change → reset to page 1 and reload.
    salesLookupSearch() {
      if (this.salesLookup.timer) clearTimeout(this.salesLookup.timer);
      this.salesLookup.timer = setTimeout(() => {
        this.salesLookup.page = 1;
        this.fetchSalesLookup();
      }, 300);
    },
    fetchSalesLookup() {
      if (!this.isOnline) { this.makeToast("warning", "You're offline — the sales list needs a connection.", "Sales"); return; }
      this.salesLookup.loading = true;
      const p = this.salesLookup;
      axios.get("sales", {
        params: {
          page: p.page, limit: p.limit, SortField: "id", SortType: "desc",
          search: p.search || "", date: p.date || "", payment_statut: p.payment || "",
        },
      }).then(({ data }) => {
        // SalesController@index returns { sales: [...], totalRows }.
        this.salesLookup.rows = (data && (data.sales || data.data)) || [];
        this.salesLookup.total = (data && data.totalRows) || this.salesLookup.rows.length;
      }).catch(() => {
        this.makeToast("warning", "Could not load sales. Try again.", "Sales");
      }).then(() => { this.salesLookup.loading = false; });
    },
    salesLookupPage(delta) {
      const next = this.salesLookup.page + delta;
      const maxPage = Math.max(1, Math.ceil(this.salesLookup.total / this.salesLookup.limit));
      if (next < 1 || next > maxPage) return;
      this.salesLookup.page = next;
      this.fetchSalesLookup();
    },
    // Print a sale's THERMAL/A4 invoice (respects the shop's paper size). Loads the same payload the
    // sales list uses, renders the shared InvoicePOS component in a modal, then prints it.
    printSaleRow(row) {
      if (!row || !row.id) return;
      if (!this.isOnline) { this.makeToast("warning", "You're offline — printing needs a connection.", "Print"); return; }
      this.printInv.loading = true;
      axios.get("sales_print_invoice/" + row.id).then(({ data }) => {
        this.printInv.invoice_pos = data || {};
        this.printInv.pos_settings = (data && data.pos_settings) || {};
        // Default to the shop's configured paper size; the cashier can change it in the popup.
        this.printInv.paper = (this.printInv.pos_settings && this.printInv.pos_settings.invoice_paper_size) || "A4";
        this.$bvModal.show("qs_print_invoice");
      }).catch(() => {
        this.makeToast("warning", "Could not load the invoice to print.", "Print");
      }).then(() => { this.printInv.loading = false; });
    },
    // Open the invoice in a print window using the rendered receipt (keeps the thermal @page size).
    printInvoiceNow() {
      const el = document.getElementById("invoice-POS");
      const divContents = el ? el.outerHTML : "";
      const a = window.open("", "", "height=600, width=500");
      if (!a) { this.makeToast("warning", "Allow pop-ups for this site to print the receipt.", "Print"); return; }
      a.document.write('<html><head>');
      a.document.write('<link rel="stylesheet" href="/css/pos_print.css">');
      a.document.write('<link rel="stylesheet" href="/css/master.css">');
      a.document.write('<style>body { max-width: 100%; margin: auto; }</style>');
      a.document.write('</head><body>');
      a.document.write(divContents);
      a.document.write("</body></html>");
      a.document.close();
      setTimeout(() => { a.print(); }, 800);
    },
    // Return: open a 2nd popup to set per-item return quantities, then submit a REAL return
    // (stock back + refund) through the same backend the full Return page uses — no screen change.
    returnSaleRow(row) {
      if (!row || !row.id) return;
      const perms = this.$store.getters.currentUserPermissions || [];
      if (!perms.includes("Sale_Returns_add")) {
        this.makeToast("warning", "You don't have permission to make a sale return.", "Return");
        return;
      }
      if (!this.isOnline) { this.makeToast("warning", "You're offline — a return needs a connection.", "Return"); return; }
      this.returnPopup.saleId = row.id;
      this.returnPopup.saleRef = row.Ref || ("#" + row.id);
      this.returnPopup.confirm = false;
      this.returnPopup.details = [];
      this.returnPopup.sale_return = {};
      this.returnPopup.grand = 0;
      this.returnPopup.exItems = [];
      this.returnPopup.exSearch = "";
      this.returnPopup.exResults = [];
      this.returnPopup.exMethod = "cash";
      this.returnPopup.exAccount = "";
      this.returnPopup.exPayNow = null;
      this.returnPopup.exHighlight = -1;
      this.returnPopup.allowClose = false;
      this.returnPopup.loading = true;
      this.$bvModal.show("qs_return_popup");
      axios.get("returns/sale/create_sell_return/" + row.id).then(({ data }) => {
        const details = (data && data.details) || [];
        // Start every line at 0 to return (cashier enters how many); remember the max (sold qty).
        details.forEach(d => { d.max_qty = parseFloat(d.sale_quantity) || 0; d.quantity = 0; d.subtotal = 0; });
        this.returnPopup.details = details;
        this.returnPopup.sale_return = (data && data.sale_return) || {};
        this.recomputeReturn();
      }).catch(() => {
        this.makeToast("warning", "Could not load this bill for return.", "Return");
        this.$bvModal.hide("qs_return_popup");
      }).then(() => { this.returnPopup.loading = false; });
    },
    // Clamp a line's return qty to 0..sold, then recompute totals (same formula as the Return page).
    onReturnQty(d) {
      let q = parseFloat(d.quantity);
      if (isNaN(q) || q < 0) q = 0;
      if (q > d.max_qty) q = d.max_qty;
      d.quantity = q;
      this.recomputeReturn();
    },
    returnBump(d, delta) {
      this.onReturnQty(Object.assign(d, { quantity: (parseFloat(d.quantity) || 0) + delta }));
    },
    recomputeReturn() {
      const sr = this.returnPopup.sale_return;
      let total = 0;
      this.returnPopup.details.forEach(d => {
        const tax = (parseFloat(d.taxe) || 0) * (parseFloat(d.quantity) || 0);
        d.subtotal = (parseFloat(d.quantity) || 0) * (parseFloat(d.Net_price) || 0) + tax;
        total += d.subtotal;
      });
      const discount = parseFloat(sr.discount) || 0;
      const withoutDisc = total - discount;
      sr.TaxNet = (withoutDisc * (parseFloat(sr.tax_rate) || 0)) / 100;
      this.returnPopup.grand = parseFloat((withoutDisc + sr.TaxNet + (parseFloat(sr.shipping) || 0)).toFixed(2));
    },
    returnCount() {
      return this.returnPopup.details.filter(d => (parseFloat(d.quantity) || 0) > 0).length;
    },
    askConfirmReturn() {
      if (this.returnCount() === 0 || this.returnPopup.grand <= 0) {
        this.makeToast("warning", "Enter how many of at least one item to return.", "Return");
        return;
      }
      this.returnPopup.confirm = true;
    },
    submitReturn() {
      if (this.returnPopup.submitting) return;
      const sr = this.returnPopup.sale_return;
      const lines = this.returnPopup.details.filter(d => (parseFloat(d.quantity) || 0) > 0);
      if (!lines.length) { this.returnPopup.confirm = false; return; }
      this.returnPopup.submitting = true;
      const payload = {
        date: new Date().toISOString().slice(0, 10),
        client_id: sr.client_id,
        sale_id: this.returnPopup.saleId,
        warehouse_id: sr.warehouse_id,
        statut: sr.statut || "received",
        notes: "Return from Quick Sale",
        tax_rate: sr.tax_rate ? sr.tax_rate : 0,
        TaxNet: sr.TaxNet ? sr.TaxNet : 0,
        discount: sr.discount ? sr.discount : 0,
        shipping: sr.shipping ? sr.shipping : 0,
        GrandTotal: this.returnPopup.grand,
        details: lines,
      };
      axios.post("returns/sale", payload).then(() => {
        this.makeToast("success", "Return saved for " + this.returnPopup.saleRef + ".", "Return");
        this.returnPopup.allowClose = true;   // processed → no "discard?" prompt on close
        this.$bvModal.hide("qs_return_popup");
        this.returnPopup.open = false;
        this.fetchSalesLookup();   // refresh so the row shows "returned"
      }).catch((err) => {
        const msg = (err && err.response && err.response.data && err.response.data.message) || "Could not save the return.";
        this.makeToast("danger", msg, "Return");
      }).then(() => { this.returnPopup.submitting = false; this.returnPopup.confirm = false; });
    },
    // ---- Exchange helpers (inside the Return popup) ----
    // Per-line total for a NEW item — same formula the server recomputes (tamper-safe): tax-exclusive
    // ('1') adds tax on top, tax-inclusive ('2') is price as-is. New items carry no per-line discount.
    exLineTotal(it) {
      const price = parseFloat(it.Unit_price) || 0;
      const qty = parseFloat(it.quantity) || 0;
      const taxPct = parseFloat(it.tax_percent) || 0;
      const base = price * qty;
      const t = (String(it.tax_method) === "2") ? base : base * (1 + taxPct / 100);
      return parseFloat(t.toFixed(2));
    },
    // Filter the already-loaded warehouse product list (works online + offline-cached). Matches each
    // whitespace-separated word against name/code/barcode in any order; caps the dropdown at 8.
    exSearchProducts() {
      const term = (this.returnPopup.exSearch || "").trim().toLowerCase();
      if (!term) { this.returnPopup.exResults = []; return; }
      const words = term.split(/\s+/);
      const hit = (p) => {
        const hay = ((p.name || "") + " " + (p.code || "") + " " + (p.barcode || "")).toLowerCase();
        return words.every(w => hay.indexOf(w) !== -1);
      };
      this.returnPopup.exResults = (this.products_pos || []).filter(hit).slice(0, 8);
      this.returnPopup.exHighlight = this.returnPopup.exResults.length ? 0 : -1;
    },
    // ↑/↓ move the highlight through the dropdown (wraps around); Enter adds the highlighted row.
    exMove(delta) {
      const n = this.returnPopup.exResults.length;
      if (!n) return;
      let i = this.returnPopup.exHighlight + delta;
      if (i < 0) i = n - 1;
      if (i >= n) i = 0;
      this.returnPopup.exHighlight = i;
    },
    exEnter() {
      const r = this.returnPopup.exResults;
      if (!r.length) return;
      const i = this.returnPopup.exHighlight >= 0 ? this.returnPopup.exHighlight : 0;
      if (r[i]) this.exAddItem(r[i]);
    },
    // Available stock for a product (null = service / non-stock-tracked → no cap, no badge).
    exStockOf(p) {
      if (p.product_type === "is_service" || !p.manage_stock) return null;
      const r = parseFloat(this.remainingStock(p));
      return isNaN(r) ? null : r;
    },
    exStockText(p) {
      if (p.product_type === "is_service" || !p.manage_stock) return "";
      return this.stockLabel(p);   // "N in stock" / "Out of stock"
    },
    exAddItem(p) {
      // Block a stock-managed product that has nothing left.
      if (this.isOutOfStock(p)) {
        this.makeToast("warning", (p.name || "This product") + " is out of stock — can't add it.", "Exchange");
        return;
      }
      // Merge into an existing new-item line (same product + variant) instead of duplicating it,
      // capping at the available stock with a notification.
      const vid = p.product_variant_id || null;
      const stock = this.exStockOf(p);
      const found = this.returnPopup.exItems.find(x => x.product_id === p.id && (x.product_variant_id || null) === vid);
      if (found) {
        const next = (parseFloat(found.quantity) || 0) + 1;
        if (found.stock != null && next > found.stock) {
          this.makeToast("warning", "Only " + found.stock + " in stock for " + found.name + ".", "Exchange");
        } else { found.quantity = next; }
      } else {
        this.returnPopup.exItems.push({
          product_id: p.id, product_variant_id: vid, code: p.code, name: p.name,
          Unit_price: parseFloat(p.Unit_price) || 0,
          tax_percent: parseFloat(p.tax_percent) || 0, tax_method: String(p.tax_method || "1"),
          sale_unit_id: p.sale_unit_id || null, quantity: 1, stock: stock,
        });
      }
      this.returnPopup.exSearch = ""; this.returnPopup.exResults = []; this.returnPopup.exHighlight = -1;
    },
    // Normalise the typed "Paying now" to a clean 2-decimal string (clamped 0..net) on blur.
    exFormatPayNow() {
      const v = this.returnPopup.exPayNow;
      if (v === null || v === "" || isNaN(parseFloat(v))) { this.returnPopup.exPayNow = null; return; }
      this.returnPopup.exPayNow = Math.max(0, Math.min(parseFloat(v), this.exNet)).toFixed(2);
    },
    exClampQty(it) {
      let q = parseFloat(it.quantity); if (isNaN(q) || q < 1) q = 1;
      if (it.stock != null && q > it.stock) {
        q = it.stock;
        this.makeToast("warning", "Only " + it.stock + " in stock for " + it.name + ".", "Exchange");
      }
      it.quantity = q;
    },
    exBump(it, d) {
      let q = Math.max(1, (parseFloat(it.quantity) || 1) + d);
      if (it.stock != null && q > it.stock) {
        this.makeToast("warning", "Only " + it.stock + " in stock for " + it.name + ".", "Exchange");
        q = it.stock;
      }
      it.quantity = q;
    },
    exRemove(i) { this.returnPopup.exItems.splice(i, 1); },
    submitExchange() {
      if (this.returnPopup.submitting || !this.exValid) return;
      const sr = this.returnPopup.sale_return;
      // Returned lines (qty>0). Backend recomputes every total — these fields match its expected shape.
      const retLines = this.returnPopup.details.filter(d => (parseFloat(d.quantity) || 0) > 0).map(d => ({
        quantity: d.quantity, Unit_price: d.Unit_price, sale_unit_id: d.sale_unit_id,
        tax_percent: d.tax_percent, tax_method: d.tax_method, discount: d.discount || 0,
        discount_Method: d.discount_Method || "2", product_id: d.product_id,
        product_variant_id: d.product_variant_id || null, subtotal: d.subtotal,
        imei_number: d.imei_number || null, code: d.code,
      }));
      const saleLines = this.returnPopup.exItems.map(it => ({
        quantity: it.quantity, Unit_price: it.Unit_price, sale_unit_id: it.sale_unit_id,
        tax_percent: it.tax_percent, tax_method: it.tax_method, discount: 0, discount_Method: "1",
        product_id: it.product_id, product_variant_id: it.product_variant_id || null,
        code: it.code, name: it.name, keep_stock: 0, imei_number: null,
      }));
      const net = this.exNet;
      // Positive net → collect (possibly partial, rest becomes a due); negative → refund the full |net|.
      const settleAmt = net > 0 ? this.exPayNowVal : Math.abs(net);
      const payload = {
        client_id: sr.client_id,
        warehouse_id: sr.warehouse_id,
        sale_id: this.returnPopup.saleId,
        date: new Date().toISOString().slice(0, 10),
        return: retLines.length ? { notes: "Exchange from Quick Sale", details: retLines } : { details: [] },
        sale: { GrandTotal: this.exNewTotal, tax_rate: 0, TaxNet: 0, tax_amount: 0, discount: 0,
                discount_percentage: 0, shipping: 0, notes: "Exchange from Quick Sale", details: saleLines },
        settlement: {
          direction: net > 0 ? "collect" : (net < 0 ? "refund" : "none"),
          amount: settleAmt, method: this.returnPopup.exMethod, account_id: this.returnPopup.exAccount || null,
        },
      };
      // Snapshot the lines/money NOW so the receipt is accurate even after we clear the popup.
      const returnedSnap = this.returnPopup.details.filter(d => (parseFloat(d.quantity) || 0) > 0)
        .map(d => ({ name: d.name, code: d.code, qty: parseFloat(d.quantity) || 0, amount: parseFloat(d.subtotal) || 0 }));
      const boughtSnap = this.returnPopup.exItems
        .map(it => ({ name: it.name, code: it.code, qty: parseFloat(it.quantity) || 0, amount: this.exLineTotal(it) }));
      const snap = {
        parentRef: this.returnPopup.saleRef, R: this.returnPopup.grand, N: this.exNewTotal, net,
        direction: net > 0 ? "collect" : (net < 0 ? "refund" : "none"),
        payNow: settleAmt, remaining: this.exRemaining, refund: net < 0 ? Math.abs(net) : 0,
        method: this.returnPopup.exMethod, returned: returnedSnap, bought: boughtSnap,
      };
      this.returnPopup.submitting = true;
      axios.post("pos/exchange", payload).then(({ data }) => {
        this.makeToast("success", "Exchange completed for " + this.returnPopup.saleRef + ".", "Exchange");
        this.returnPopup.allowClose = true;   // processed → no "discard?" prompt on close
        this.$bvModal.hide("qs_return_popup");
        this.returnPopup.open = false;
        this.fetchSalesLookup();
        this.openExchangeReceipt(snap, data || {});
      }).catch((err) => {
        const msg = (err && err.response && err.response.data && err.response.data.message) || "Could not complete the exchange.";
        this.makeToast("danger", msg, "Exchange");
      }).then(() => { this.returnPopup.submitting = false; });
    },
    // Build + show the combined exchange receipt (returned − / bought + / money). Uses the backend's
    // authoritative refs + paid/due where available, falling back to the pre-post snapshot.
    openExchangeReceipt(snap, data) {
      // Prefer the backend's authoritative cash figures (they may be capped) over the local snapshot.
      const refund = data.cash_refund != null ? parseFloat(data.cash_refund) : snap.refund;
      const payNow = data.cash_collected != null ? parseFloat(data.cash_collected) : snap.payNow;
      const remaining = snap.direction === "collect" ? Math.max(0, Math.abs(snap.net) - payNow) : 0;
      this.exReceipt = {
        open: true,
        ref: data.sale_ref || data.return_ref || snap.parentRef,
        saleRef: data.sale_ref || "", returnRef: data.return_ref || "",
        date: new Date().toLocaleString(),
        returned: snap.returned, bought: snap.bought,
        R: snap.R, N: snap.N, net: snap.net, direction: snap.direction,
        payNow: payNow, remaining: remaining, refund: refund, method: snap.method,
      };
      this.$bvModal.show("qs_exchange_receipt");
    },
    printExchangeReceipt() {
      const el = this.$refs.exReceiptBody;
      if (!el) { window.print(); return; }
      const w = window.open("", "_blank", "width=380,height=640");
      w.document.write('<html><head><title>Exchange Receipt</title><style>'
        + 'body{font-family:monospace;font-size:12px;padding:10px;color:#000}'
        + 'h4{text-align:center;margin:4px 0}table{width:100%;border-collapse:collapse}'
        + 'td{padding:2px 0;vertical-align:top}.r{text-align:right}.minus{color:#000}'
        + 'hr{border:none;border-top:1px dashed #000;margin:6px 0}.net{font-weight:bold;font-size:14px}'
        + '</style></head><body>' + el.innerHTML + '</body></html>');
      w.document.close(); w.focus(); setTimeout(() => { w.print(); w.close(); }, 250);
    },
    // Guard: if the cashier has entered return quantities or added exchange items, confirm before
    // the popup closes (Cancel / X / Esc / backdrop). Yes → discard & close; No → keep editing.
    onReturnPopupHide(bvModalEvt) {
      if (this.returnPopup.allowClose) return;   // a confirmed discard, or a successful submit
      const dirty = this.returnCount() > 0 || this.returnPopup.exItems.length > 0;
      if (!dirty) return;
      bvModalEvt.preventDefault();
      this.$bvModal.msgBoxConfirm("You've entered return / exchange items that haven't been processed. Discard and close?", {
        title: "Discard this return / exchange?",
        okTitle: "Yes, discard", okVariant: "danger",
        cancelTitle: "No, keep editing", centered: true,
      }).then(ok => {
        if (ok) { this.returnPopup.allowClose = true; this.$bvModal.hide("qs_return_popup"); }
      }).catch(() => {});
    },
    // Ignore this sale → just drop it from the current list view (no action taken on the sale).
    ignoreSaleRow(row) {
      this.salesLookup.rows = this.salesLookup.rows.filter((s) => s.id !== row.id);
    },
    closeSalesLookup() {
      this.salesLookup.open = false;
      this.$bvModal.hide("qs_sales_lookup");
    },
    runAction(action) {
      // Any action other than confirm cancels a pending "next Enter opens payment".
      if (action !== "confirm") this.payArmed = false;
      switch (action) {
        case "new_sale":        this.newBill(); break;
        case "product_search":  this.focusSearch(); break;
        case "customer_search": this.focusCustomer(); break;
        case "hold_bill":       if (this.details.length) this.holdBill(); break;
        case "held_bills":      this.cycleBills(); break;
        case "payment":         if (!this.payOpen) this.openPayment(); break;
        case "confirm":
          if (this.payOpen) this.Submit_Payment();
          else if (this.payArmed) { this.payArmed = false; this.openPayment(); } // 2nd Enter after panel close
          else this.onEnter();
          break;
        case "cancel":
          // Esc from the product/cart area (Esc inside Invoice Details is handled
          // by the fields themselves). Priority: modal > open search results >
          // remove selected/last cart item.
          if (this.payOpen) { this.payOpen = false; if (this.$refs.payAmount) this.$refs.payAmount.blur(); this.focusSearch(); }
          else if (this.product_filter.length) { this.product_filter = []; this.highlightIndex = -1; }
          else this.removeSelectedOrLast();
          break;
        case "clear_cart":       this.askClearCart(); break;
        // The Invoice Details panel is always visible, so CTRL+I just drops the
        // cursor into the customer Name field (focusInvoiceField handles focus).
        case "invoice_details":  this.focusInvoiceField("invCustomerName"); break;
        case "focus_customer_name": this.focusInvoiceField("invCustomerName"); break;
        case "focus_phone":         this.focusInvoiceField("invPhone"); break;
        case "focus_address":       this.focusInvoiceField("invAddress"); break;
        case "focus_note":          this.focusInvoiceField("invNote"); break;
        case "new_customer":        this.openNewCustomer(); break;
        case "focus_method":        this.focusMethod(); break;
        case "discard_bill":        this.askDiscardBill(); break;
        case "send_whatsapp":       this.sendLastWhatsApp(); break;
        case "return_sale":         this.openSalesLookup(); break;
      }
    },
    // Ctrl+M: jump to the payment Method dropdown (opens it where supported). Arrow ↑/↓ change
    // the method; Enter confirms and moves to the Pay button (never submits from the select).
    focusMethod() {
      this.payOpen = true;
      this.$nextTick(() => {
        const el = this.$refs.payMethod;
        if (!el) return;
        el.focus();
        if (el.showPicker) { try { el.showPicker(); } catch (e) {} }
      });
    },
    methodEnter() {
      // Enter on the method select confirms the current choice and focuses Pay (so the next
      // Enter pays) — the @keydown.enter.prevent stops it from submitting the form here.
      const btn = this.$refs.payBtn;
      if (btn && btn.focus) btn.focus();
    },
    focusCustomer() {
      const c = this.$refs.customerSelect;
      if (c && c.$refs && c.$refs.search) c.$refs.search.focus();
    },
    // Focus an Invoice Details field from anywhere. Opens the panel first if it
    // is collapsed (v-if), then focuses on the next tick once the input exists.
    focusInvoiceField(refName) {
      this.payArmed = false;                     // still editing — cancel any pending pay
      if (!this.showDetails) this.showDetails = true;
      this.$nextTick(() => {
        const el = this.$refs[refName];
        if (el && el.focus) el.focus();
      });
    },
    // Note + Enter: STEP 1 closes the Invoice Details panel and "arms" payment;
    // the NEXT Enter (handled by the confirm action) opens the Payment modal.
    noteEnter() {
      this.showDetails = false;
      this.payArmed = true;
      // Drop focus from the (now-removed) Note input so the next Enter reaches
      // the global handler instead of a field.
      if (document.activeElement && document.activeElement.blur) document.activeElement.blur();
    },
    cycleBills() {
      if (this.bills.length < 2) { this.makeToast("info", "No other held bills", "Held bills"); return; }
      this.switchBill((this.activeIndex + 1) % this.bills.length);
    },

    // ---------- misc ----------
    focusSearch() { if (this.$refs.searchBox) this.$refs.searchBox.focus(); },
    money(v) { return (parseFloat(v || 0)).toFixed(2); },
    makeToast(variant, msg, title) { this.$bvToast.toast(msg, { variant, solid: true, title: title || "Sale" }); },
    // Block letters/symbols in the numeric cart inputs (Qty / Amount / Discount / Flat).
    // Allows digits and a single decimal point; leaves control keys and shortcuts alone.
    blockNonNumeric(e) {
      if (e.ctrlKey || e.metaKey || e.altKey) return;        // copy/paste/select-all/shortcuts
      const k = e.key;
      if (!k || k.length > 1) return;                        // Backspace, Tab, Enter, arrows…
      if (k >= "0" && k <= "9") return;                      // digits
      if (k === "." && String(e.target.value || "").indexOf(".") === -1) return; // one decimal
      e.preventDefault();
    },
    // Sanitize a pasted value so only a valid number lands in the field (keypress can't catch paste).
    sanitizeNumericPaste(e, obj, field) {
      const text = ((e.clipboardData || window.clipboardData) || { getData: () => "" }).getData("text");
      let cleaned = String(text).replace(/[^0-9.]/g, "");
      const i = cleaned.indexOf(".");
      if (i !== -1) cleaned = cleaned.slice(0, i + 1) + cleaned.slice(i + 1).replace(/\./g, "");
      e.preventDefault();
      const num = cleaned === "" ? "" : parseFloat(cleaned);
      this.$set(obj, field, isNaN(num) ? "" : num);
      if (field === "quantity") this.Verified_Qty(obj, obj.detail_id);
      else this.recalcLine(obj);
    },
  },
  async mounted() {
    this.buildReverseMap();
    this.loadShortcuts();
    window.addEventListener("keydown", this.onGlobalKey);
    // One-time purge of the OLD un-scoped cart key so any bill left behind by a previous
    // (possibly different-tenant) user on this browser can never load into this session.
    try { localStorage.removeItem(STORAGE_KEY); } catch (e) {}
    await this.GetElementsPos();
    // EDIT MODE: ?edit=<id> → load that existing sale into a single bill instead of the
    // normal held-bills restore. Everything else (search, add, tax/discount) works as usual.
    const editId = this.$route.query.edit || this.$route.params.id;
    if (editId) {
      this.bills = [this.emptyBill("Bill 1")]; this.activeIndex = 0;
      await this.loadForEdit(editId);
    } else if (!this.restore()) { this.bills = [this.emptyBill("Bill 1")]; this.activeIndex = 0; }
    else this.bills.forEach(b => { if (!b.sale.warehouse_id) b.sale.warehouse_id = this.defaultWarehouse; if (!b.sale.client_id) b.sale.client_id = this.defaultClient; });
    this.loadProducts();
    this.CaclulTotal();
    this.refillNumberPool();   // make sure the offline invoice-number pool is stocked
    this.$nextTick(this.focusSearch);
    this.scanCompanionStart();   // listen for scans pushed from a paired phone (plan Phase 3)
  },
  beforeDestroy() {
    window.removeEventListener("keydown", this.onGlobalKey);
    this.scanCompanionStop();
  },
};
</script>

<style scoped>
.quick-sale { min-height: 78vh; }
/* ---- Compact single-row top bar (customer · warehouse · bills · hold) ---- */
.qs2-cwbar { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:12px; }
/* A dropdown wrapped with a leading icon so it reads as one rounded pill. */
.qs2-tb-field { display:inline-flex; align-items:center; gap:4px; height:40px; padding:0 4px 0 10px;
  border:1px solid #d7d9e3; border-radius:12px; background:#fff; transition:border-color .15s; }
.qs2-tb-field:focus-within { border-color:#a78bfa; box-shadow:0 0 0 3px rgba(124,77,255,.12); }
.qs2-tb-ico { color:#8a90a2; font-size:16px; flex-shrink:0; line-height:1; }
.qs2-cust-select { width:230px; }
.qs2-wh-select { width:210px; }
/* Strip vue-select's own border/padding so the wrapper provides the box. */
.qs2-tb-field ::v-deep .v-select { width:100%; }
.qs2-tb-field ::v-deep .vs__dropdown-toggle { border:none; padding:0; background:transparent; }
.qs2-tb-field ::v-deep .vs__selected-options { padding:0; flex-wrap:nowrap; }
.qs2-tb-field ::v-deep .vs__selected { margin:0; max-width:100%; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.qs2-tb-field ::v-deep .vs__search { margin:0; padding:0 2px; }
.qs2-tb-field ::v-deep .vs__actions { padding:0 2px; }
/* Small round "add customer" button next to the customer pill. */
.qs2-add-cust-ico { flex-shrink:0; width:40px; height:40px; display:inline-flex; align-items:center; justify-content:center;
  border:1px solid #c9b6ff; background:#f3efff; color:#6a3ff0; border-radius:12px; font-size:17px; cursor:pointer; transition:all .15s; }
.qs2-add-cust-ico:hover { background:#7c4dff; color:#fff; border-color:#7c4dff; }
/* Thin spacer between the warehouse pill and the bill tabs. */
.qs2-tb-sep { width:1px; align-self:stretch; margin:4px 4px; background:#e4e6f0; }
/* Hold button sitting at the end of the top bar. */
.qs2-hold-tb { height:40px; display:inline-flex; align-items:center; gap:6px; margin-left:auto; }
/* Add-customer popup: purple focus ring on the active field + keyboard hint. */
.qs2-nc-form .form-control:focus { border-color:#7c4dff; box-shadow:0 0 0 .18rem rgba(124,77,255,.25); }
.qs2-nc-hint { margin-top:10px; font-size:11px; color:#9a9aad; text-align:right; }
/* Discard-confirm popup. */
.qs2-confirm { text-align:center; padding:6px 4px; outline:none; }
.qs2-confirm-msg { font-size:15px; font-weight:700; color:#3b3b52; margin-bottom:14px; }
.qs2-confirm-btns { display:flex; gap:10px; justify-content:center; }
.qs2-cbtn { border:1.5px solid #d7d7e0; background:#fff; border-radius:8px; padding:8px 18px; font-size:14px; font-weight:600; color:#55556a; cursor:pointer; transition:all .12s; }
.qs2-cbtn-on { border-color:#7c4dff; background:#f3efff; color:#6a3ff0; box-shadow:0 0 0 3px rgba(124,77,255,.15); }
.qs2-confirm-hint { margin-top:12px; font-size:11px; color:#9a9aad; }

/* Toolbar / bills */
.qs-toolbar { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px; }
.qs-bills { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.qs-bill-pill { display:inline-flex; align-items:center; border:1px solid #d7d9e3; background:#fff; color:#4b5563;
  padding:7px 14px; border-radius:999px; font-weight:600; font-size:13px; cursor:pointer; transition:.15s; }
.qs-bill-pill:hover { border-color:#a78bfa; }
.qs-bill-pill.active { background:linear-gradient(135deg,#7c4dff,#9c6bff); color:#fff; border-color:transparent; box-shadow:0 4px 12px rgba(124,77,255,.35); }
.qs-count { background:rgba(0,0,0,.08); color:inherit; border-radius:999px; padding:0 7px; margin-left:7px; font-size:11px; }
.qs-bill-pill.active .qs-count { background:rgba(255,255,255,.25); }
.qs-x { margin-left:7px; font-size:11px; opacity:.7; }
.qs-x:hover { opacity:1; }
.qs-bill-add { width:34px; height:34px; border-radius:50%; border:1px dashed #b9bccc; background:#fff; color:#7c4dff; cursor:pointer; }
.qs-bill-add:hover { border-color:#7c4dff; }
.qs-hold-btn { border:none; background:#fff; color:#6b7280; border:1px solid #e2e4ee; padding:8px 16px; border-radius:10px; font-weight:600; cursor:pointer; }
.qs-hold-btn:hover:not(:disabled) { color:#7c4dff; border-color:#c4b5fd; }
.qs-hold-btn:disabled { opacity:.5; cursor:not-allowed; }

/* Shortcut hints */
.qs-hints { display:flex; flex-wrap:wrap; gap:14px; margin:-4px 0 14px; font-size:12px; color:#8a8fa3; }
.qs-hints span { display:inline-flex; align-items:center; gap:5px; }
.qs-kbd { display:inline-block; min-width:20px; text-align:center; padding:1px 6px; border-radius:6px;
  border:1px solid #d7d9e3; border-bottom-width:2px; background:#f6f7fb; color:#4b5563;
  font-size:11px; font-weight:700; font-family:inherit; line-height:1.5; }
.qs-kbd-on-dark { border-color:rgba(255,255,255,.5); background:rgba(255,255,255,.2); color:#fff; margin-left:6px; }

/* Cards */
.qs-card { background:#fff; border-radius:16px; box-shadow:0 6px 22px rgba(20,20,43,.06); padding:18px; margin-bottom:18px; }

/* Meta */
.qs-meta { display:flex; gap:14px; margin-bottom:14px; flex-wrap:wrap; }
.qs-field { flex:1; min-width:180px; }
.qs-label { display:block; font-size:12px; font-weight:600; color:#8a8fa3; margin-bottom:5px; }
.qs-details-toggle { align-self:flex-end; height:38px; border:1px solid #e2e4ee; background:#fff; color:#7c4dff; border-radius:10px; padding:0 14px; font-weight:600; font-size:13px; cursor:pointer; }
.qs-details-toggle:hover { border-color:#c4b5fd; background:#f7f5ff; }
.qs-invoice-details { display:flex; flex-wrap:wrap; gap:6px 10px; background:#faf9ff; border:1px solid #efecfd; border-radius:10px; padding:8px 10px; margin-bottom:10px; }
.qs-invoice-details .qs-field { flex:1; min-width:150px; }
.qs-invoice-details .qs-wide { flex-basis:100%; }
.qs-invoice-details .qs-label { font-size:11px; margin-bottom:2px; }
.qs-savecust { display:flex; align-items:center; }
.qs-savecust-lbl { display:flex; align-items:center; gap:7px; margin:0; font-size:13px; font-weight:600; color:#3b4252; cursor:pointer; }
.qs-savecust-lbl input { width:16px; height:16px; }
.qs-savecust-hint { color:#d98200; font-weight:600; }
.qs-input { width:100%; height:30px; border:1px solid #e2e4ee; border-radius:8px; padding:0 10px; outline:none; font-size:13px; }
.qs-input:focus { border-color:#7c4dff; box-shadow:0 0 0 3px rgba(124,77,255,.1); }

/* Search */
.qs-search { position:relative; display:flex; align-items:center; }
.qs-search-icon { position:absolute; left:16px; color:#9aa0b4; font-size:18px; }
.qs-search-input { width:100%; height:52px; border:2px solid #ece9fb; border-radius:12px; padding:0 200px 0 44px; font-size:16px; outline:none; transition:.15s; }
.qs-search-input:focus { border-color:#7c4dff; box-shadow:0 0 0 4px rgba(124,77,255,.12); }
/* Both scan buttons sit side-by-side (not stacked) at the right edge of the search box. */
.qs-scan-actions { position:absolute; right:6px; top:50%; transform:translateY(-50%); display:flex; gap:6px; align-items:center; }
/* On phones, show the scan buttons icon-only so they don't crowd the search box. */
@media (max-width: 576px) {
  .qs-scan-label { display:none; }
  .qs-scan-btn { padding:0 11px; }
  .qs-search-input { padding-right:98px; }
}
.qs-scan-btn { position:static; height:40px; border:none; background:linear-gradient(135deg,#7c4dff,#9c6bff); color:#fff; border-radius:10px; padding:0 14px; font-weight:700; cursor:pointer; white-space:nowrap; display:inline-flex; align-items:center; gap:4px; }
.qs-scan-btn:hover { filter:brightness(1.05); }

/* Results — floating overlay docked to the right so the cart below doesn't shift down */
.qs-searchwrap { position:relative; margin-bottom:12px; z-index:30; }
.qs-results { position:absolute; top:calc(100% + 6px); right:0; left:auto; width:50%; min-width:360px; background:#fff; border:1px solid #eee; border-radius:12px; overflow:hidden; max-height:420px; overflow-y:auto; box-shadow:0 12px 32px rgba(40,30,90,.18); z-index:30; }
.qs-result { width:100%; display:flex; justify-content:space-between; align-items:center; padding:11px 15px; border:none; background:#fff; border-bottom:1px solid #f2f2f7; cursor:pointer; text-align:left; }
.qs-result:hover, .qs-result.highlighted { background:#f0ebff; }
.qs-result.highlighted { box-shadow:inset 3px 0 0 #7c4dff; }
.qs-result-oos { opacity:.55; cursor:not-allowed; }
.qs-result-oos:hover { background:#fff; }
.qs-result-name { font-weight:600; color:#333; }
.qs-result-name small { color:#9aa0b4; font-weight:400; margin-left:6px; }
.qs-stock { font-size:12px; font-weight:700; padding:3px 10px; border-radius:999px; }
.qs-stock.ok { background:#e7f8ee; color:#1e9e57; }
.qs-stock.out { background:#fdeaea; color:#e04b4b; }

/* Cart */
.qs-empty { text-align:center; color:#b6bacb; padding:46px 0; }
.qs-empty i { font-size:44px; display:block; margin-bottom:10px; }
/* Cart scrolls horizontally on narrow screens instead of crushing/overlapping controls */
.qs-cart { overflow-x:auto; -webkit-overflow-scrolling:touch; }
.qs-cart-table { width:100%; min-width:620px; border-collapse:separate; border-spacing:0 6px; }
/* keep numeric/control columns on a single line so controls never overlap */
.qs-cart-table td:not(:first-child), .qs-cart-table th:not(:first-child) { white-space:nowrap; }
.qs-cart-table thead th { font-size:11px; text-transform:uppercase; letter-spacing:.4px; color:#9aa0b4; padding:0 10px 4px; }
.qs-cart-table td { background:#faf9ff; padding:10px; vertical-align:middle; }
.qs-cart-table tr td:first-child { border-radius:10px 0 0 10px; }
.qs-cart-table tr td:last-child { border-radius:0 10px 10px 0; }
.qs-cart-table tr { cursor:pointer; }
.qs-cart-table tr.qs-row-sel td { background:#ede8ff; box-shadow:inset 0 0 0 1px #b9a6ff; }
.ar { text-align:right; } .ac { text-align:center; }
.qs-pname { font-weight:600; color:#333; }
.qs-pcode { font-size:12px; color:#9aa0b4; }
.qs-linetotal { font-weight:700; color:#5b2be0; }
.qs-amount { width:92px; height:32px; text-align:right; font-weight:700; color:#5b2be0;
  border:1px solid #e2e4ee; border-radius:9px; padding:0 8px; outline:none; background:#fff; }
.qs-amount:focus { border-color:#7c4dff; box-shadow:0 0 0 2px #efe9ff; }
/* One unified block: the container carries the single border + rounded corners and
   clips both children (input + toggle) into it; children are borderless with one divider. */
.qs-disc-line { display:inline-flex; align-items:stretch; height:32px; background:#fff;
  border:1px solid #e2e4ee; border-radius:9px; overflow:hidden; }
.qs-disc-line:focus-within { border-color:#7c4dff; box-shadow:0 0 0 2px #efe9ff; }
.qs-disc { box-sizing:border-box; width:58px; height:100%; line-height:normal;
  text-align:center; font-weight:600; color:#333;
  border:none; border-radius:0; padding:0 6px; outline:none; background:transparent; }
.qs-disc-toggle-sm { box-sizing:border-box; flex:0 0 auto; min-width:38px; height:100%;
  display:inline-flex; align-items:center; justify-content:center;
  padding:0 8px; border:none; border-left:1px solid #e2e4ee; border-radius:0;
  background:#f3efff; color:#7c4dff; font-weight:700; font-size:11px; cursor:pointer; }
.qs-disc-toggle-sm:hover { background:#e9e2ff; }
.qs-keepstock { display:inline-flex; align-items:center; gap:5px; margin-top:4px; margin-bottom:0;
  font-size:11px; font-weight:600; color:#e0803a; cursor:pointer; user-select:none; }
.qs-keepstock input { cursor:pointer; margin:0; }
.qs-perunit { color:#9aa0b4; font-weight:400; }
.qs-unit { text-align:center; font-size:11px; font-weight:600; color:#7c4dff; margin-top:2px; text-transform:uppercase; }
.qs-stepper { display:inline-flex; align-items:center; border:1px solid #e2e4ee; border-radius:9px; overflow:hidden; }
.qs-stepper button { width:30px; height:32px; border:none; background:#fff; color:#7c4dff; font-size:17px; cursor:pointer; }
.qs-stepper button:hover { background:#f3efff; }
.qs-stepper input { width:46px; height:32px; border:none; border-left:1px solid #eee; border-right:1px solid #eee; text-align:center; outline:none; }
.qs-remove { border:none; background:transparent; color:#e04b4b; cursor:pointer; }

/* Remove-item dialog: keyboard choice highlight (← / → to switch, Enter confirms) */
.qs-confirm-hint { margin:12px 0 0; font-size:12px; color:#8a8fa3; }
.qs-choice { outline:none; }
.qs-choice-active {
  box-shadow: 0 0 0 3px rgba(124,77,255,.45);
  transform: translateY(-1px);
}

/* Summary */
.qs-summary { position:sticky; top:14px; }
.qs-summary-title { font-weight:700; color:#333; margin-bottom:12px; }
.qs-adjust { display:flex; gap:8px; margin-bottom:12px; }
.qs-adjust label { flex:1; font-size:11px; font-weight:600; color:#8a8fa3; }
.qs-adjust input { width:100%; height:34px; border:1px solid #e2e4ee; border-radius:8px; text-align:left; padding:0 8px; margin-top:3px; }
.qs-disc-group { display:flex; margin-top:3px; }
.qs-disc-group input { flex:1 1 auto; min-width:0; width:auto; margin-top:0; border-top-right-radius:0; border-bottom-right-radius:0; border-right:none; }
.qs-disc-toggle { flex:0 0 auto; min-width:44px; height:34px; padding:0 8px; border:1px solid #e2e4ee; border-left:none;
  border-radius:0 8px 8px 0; background:#f3efff; color:#7c4dff; font-weight:700; font-size:12px; cursor:pointer; }
.qs-disc-toggle:hover { background:#e9e2ff; }
.qs-line { display:flex; justify-content:space-between; color:#6b7280; padding:5px 0; font-size:14px; }
.qs-grand { display:flex; justify-content:space-between; align-items:center; margin:12px 0; padding-top:12px; border-top:2px dashed #ece9fb; font-weight:800; font-size:22px; color:#333; }
.qs-pay { width:100%; border:none; background:linear-gradient(135deg,#16b364,#0ea55a); color:#fff; height:52px; border-radius:12px; font-weight:800; font-size:16px; cursor:pointer; box-shadow:0 6px 16px rgba(14,165,90,.3); }
.qs-pay:hover:not(:disabled) { filter:brightness(1.05); }
.qs-pay:disabled { opacity:.5; cursor:not-allowed; box-shadow:none; }
.qs-clear { width:100%; border:none; background:transparent; color:#e04b4b; margin-top:8px; font-weight:600; cursor:pointer; }
.qs-clear:disabled { opacity:.4; cursor:not-allowed; }
.qs-hint { text-align:center; color:#b6bacb; font-size:12px; margin:12px 0 0; }

/* Payment modal */
.qs-offline-banner { background:#fff4e5; color:#b25a00; border:1px solid #ffd8a8; border-radius:9px; padding:8px 12px; font-size:13px; font-weight:600; margin-bottom:12px; }
.qs-pay-total { display:flex; justify-content:space-between; font-size:18px; margin-bottom:14px; }
.qs-change { display:flex; justify-content:space-between; align-items:center; background:#e7f8ee; color:#1e9e57; padding:10px 14px; border-radius:10px; font-weight:700; margin-bottom:12px; }
.qs-quickcash { display:flex; gap:8px; margin-bottom:14px; flex-wrap:wrap; }
.qs-quickcash button { flex:1; min-width:60px; border:1px solid #e2e4ee; background:#fff; border-radius:9px; padding:8px; font-weight:700; color:#4b5563; cursor:pointer; }
.qs-quickcash button:hover { border-color:#7c4dff; color:#7c4dff; }

.fade-enter-active,.fade-leave-active { transition:opacity .15s; }
.fade-enter,.fade-leave-to { opacity:0; }

/* Responsive: tighten spacing on small screens; cart scrolls instead of overlapping */
@media (max-width: 575.98px) {
  .qs-card { padding:12px; }
  .qs-cart-table { min-width:560px; }
  .qs-cart-table td { padding:8px; }
  .qs-cart-table thead th { padding:0 8px 4px; }
  .qs-amount { width:80px; }
  .qs-disc { width:48px; }
  .qs-adjust { flex-wrap:wrap; }
  .qs-grand { font-size:20px; }
}

/* ============================ Quick Sale v2 (POS redesign) ============================ */
/* Tighten the big gap between the "Sale" breadcrumb and the QUICK SALE bar (this screen only). */
::v-deep .breadcrumb { margin-bottom: 4px !important; }
::v-deep .breadcrumb h1 { margin-bottom: 2px !important; }
::v-deep .separator-breadcrumb { margin-bottom: 10px !important; }
.qs2-topbar {
  display:flex; align-items:center; justify-content:space-between;
  background:linear-gradient(90deg,#5b3df6,#7c4dff); color:#fff;
  padding:12px 18px; border-radius:12px 12px 0 0;
}
.qs2-brand { font-size:16px; font-weight:700; letter-spacing:.5px; display:flex; align-items:center; gap:8px; }
.qs2-topmeta { display:flex; align-items:center; gap:16px; font-size:13px; }
.qs2-inv strong { font-weight:700; }
.qs2-status { display:inline-flex; align-items:center; gap:6px; padding:3px 10px; border-radius:999px; background:rgba(255,255,255,.18); font-weight:600; }
.qs2-status.is-off { background:rgba(255,255,255,.28); }
.qs2-hints { display:flex; flex-wrap:wrap; gap:6px 14px; padding:8px 18px; background:#f4f2fb; border-bottom:1px solid #e7e3f5; font-size:12px; color:#6b6b80; margin:0; border-radius:0; }
.qs2-card { border:1px solid #e7e3f5; border-top:none; border-radius:0 0 12px 12px; padding:16px 18px; background:#fff; }

.qs2-details-toggle { border:1px dashed #d5d0ee; background:#faf9ff; color:#6b5ce0; border-radius:8px; padding:7px 12px; font-size:13px; font-weight:600; cursor:pointer; margin-bottom:12px; }
.qs2-exp { color:#9a93c9; font-weight:500; margin-left:6px; }
.qs2-details-head { font-size:11px; letter-spacing:.5px; color:#6b5ce0; font-weight:700; margin:0 0 4px; }


.qs2-search { margin-bottom:0; }

/* ---- Dense spreadsheet grid ---- */
.qs2-gridwrap { border:1px solid #e6e6ef; border-radius:8px; overflow:auto; max-height:46vh; }
.qs2-grid { width:100%; border-collapse:collapse; font-size:13px; table-layout:fixed; }
.qs2-grid thead th {
  position:sticky; top:0; z-index:1;
  background:#eef0f6; color:#5a5f72; font-size:11px; letter-spacing:.4px; font-weight:700;
  text-align:center; padding:8px 6px; border-bottom:2px solid #dfe1ea; white-space:nowrap;
}
.qs2-grid tbody td { padding:6px; border-bottom:1px solid #eef0f4; text-align:center; vertical-align:middle; }
.qs2-grid tbody tr:hover { background:#faf9ff; }
.qs2-grid tbody tr.qs-row-sel { background:#f0ecff; box-shadow:inset 3px 0 0 #7c4dff; }
.qs2-c-no { width:3%; color:#9aa; font-variant-numeric:tabular-nums; }
.qs2-c-prod { text-align:left !important; width:15%; }
.qs2-c-price { text-align:left !important; width:9%; font-variant-numeric:tabular-nums; }
.qs2-wbadge { font-size:9px; padding:1px 4px; margin-left:4px; vertical-align:middle; }
.qs2-wholesale {
  display:flex; align-items:center; gap:8px; margin-top:8px; width:100%;
  padding:7px 10px; border:1px solid #d7d7e0; border-radius:8px; background:#fafafd;
  font-size:13px; color:#55556a; cursor:pointer; user-select:none; transition:all .15s;
}
.qs2-wholesale input { margin:0; cursor:pointer; width:16px; height:16px; }
.qs2-wholesale-txt { font-weight:600; }
.qs2-wholesale-state { margin-left:auto; font-size:11px; font-weight:700; letter-spacing:.5px; color:#9a9aad; }
.qs2-wholesale-on { border-color:#17a2b8; background:#e8f8fb; color:#0f7d8c; }
.qs2-wholesale-on .qs2-wholesale-state { color:#17a2b8; }
.qs2-ws-row { display:flex; align-items:center; gap:12px; margin-top:14px; margin-bottom:4px; flex-wrap:wrap; }
.qs2-wholesale-pay { margin-top:0; width:auto; flex:0 1 50%; }   /* narrower — ~half width */

/* Set-wholesale-rate modal */
.qs-ws-hint { color:#6b6b80; font-size:13px; margin-bottom:12px; }
.qs-ws-table { width:100%; border-collapse:collapse; font-size:13px; }
.qs-ws-table th { text-align:left; color:#6b6b80; font-weight:600; padding:6px 8px; border-bottom:2px solid #eef0f4; }
.qs-ws-table th small { font-weight:400; color:#9aa0b4; }
.qs-ws-table td { padding:8px; border-bottom:1px solid #f2f2f7; vertical-align:middle; }
.qs-ws-name { font-weight:600; color:#333; }
.qs-ws-code { font-size:11px; color:#9aa0b4; }
.qs-ws-cur { color:#555; white-space:nowrap; }
.qs-ws-inp { display:flex; align-items:center; gap:6px; border:1px solid #d9d9e6; border-radius:8px; padding:4px 10px; max-width:160px; }
.qs-ws-inp span { color:#9aa0b4; font-size:12px; }
.qs-ws-inp input { border:none; outline:none; width:100%; font-size:14px; }
.qs-ws-qty { border:1px solid #d9d9e6; border-radius:8px; padding:5px 10px; width:90px; font-size:14px; outline:none; }
.qs-ws-actions { display:flex; justify-content:flex-end; gap:10px; margin-top:16px; }
.qs-ws-cancel { border:1px solid #d9d9e6; background:#fff; color:#555; border-radius:8px; padding:8px 18px; font-weight:600; cursor:pointer; }
.qs-ws-done { border:none; background:linear-gradient(135deg,#17a2b8,#0f7d8c); color:#fff; border-radius:8px; padding:8px 22px; font-weight:700; cursor:pointer; }
.qs-ws-done:disabled { opacity:.6; cursor:default; }
.qs2-c-stock { width:7%; }
.qs2-c-qty { width:10%; }
.qs2-c-amount { width:12%; }
.qs2-c-disc { width:11%; }
.qs2-c-flat { width:11%; }
.qs2-c-tax { width:10%; }
.qs2-c-total { text-align:left !important; width:8%; font-weight:600; font-variant-numeric:tabular-nums; }
.qs2-c-rm { width:4%; text-align:center !important; }
/* Product cell: code on top, green name badge below (like the Estimate table) */
.qs2-pcode2 { font-size:12px; color:#2b2b3a; font-weight:600; }
.qs2-pbadge { display:inline-block; margin-top:3px; white-space:normal; text-align:left; font-size:10px; line-height:1.2; }
/* Editable Amount + suffix inputs + small captions */
.qs2-amt-line, .qs2-inp-suffix { display:flex; align-items:center; gap:4px; justify-content:center; }
.qs2-amt-line .qs2-cell-input, .qs2-inp-suffix .qs2-cell-input { width:auto; flex:1 1 auto; min-width:0; }
.qs2-cell-input:disabled { background:#f0f0f4; color:#b8b8c4; cursor:not-allowed; }
.qs2-cur { font-size:11px; color:#8a8fa3; }
.qs2-suffix { font-size:11px; color:#8a8fa3; }
.qs2-cap { display:block; font-size:10px; color:#9a9aad; margin-top:3px; text-align:center; line-height:1.15; }
.qs2-tax-line { display:flex; align-items:center; gap:5px; justify-content:center; }
.qs2-tax-pct { font-size:12px; color:#2b2b3a; }
.qs2-tax-method { font-size:10px; color:#7a7f92; border:1px solid #e2e4ee; border-radius:4px; padding:1px 5px; }
.qs2-rm-btn2 { color:#e04b4b; border:1px solid #f3d0d0; background:#fff; border-radius:50%; width:22px; height:22px; font-size:11px; padding:0; cursor:pointer; }
.qs2-pname { font-weight:600; color:#2b2b3a; }
.qs2-pcode { font-size:11px; color:#9a9aad; }
.qs2-unit { font-size:10px; color:#9a9aad; margin-top:2px; }
.qs2-cell-input { width:100%; border:1px solid #e2e4ee; border-radius:6px; padding:4px 6px; text-align:center; font-size:13px; }
.qs2-cell-input:focus { outline:none; border-color:#7c4dff; box-shadow:0 0 0 2px rgba(124,77,255,.15); }
.qs2-total-input { text-align:right; font-weight:600; }
.qs2-rm-btn { opacity:0; transition:opacity .12s; }
.qs2-grid tbody tr:hover .qs2-rm-btn { opacity:1; }
.qs2-empty { text-align:center !important; color:#9a9aad; padding:26px !important; }

/* ---- Totals bar ---- */
.qs2-totalsbar { display:flex; align-items:flex-end; justify-content:space-between; gap:20px; flex-wrap:wrap; margin-top:14px; padding-top:12px; border-top:1px solid #eef0f4; }
.qs2-adjust { display:flex; gap:12px; flex-wrap:wrap; }
.qs2-adjust label { display:flex; flex-direction:column; font-size:11px; color:#8a8fa3; font-weight:700; letter-spacing:.4px; gap:3px; }
.qs2-adjust input { width:90px; border:1px solid #e2e4ee; border-radius:6px; padding:5px 8px; font-size:13px; }
.qs2-disc-row { display:inline-flex; align-items:center; gap:5px; }
.qs2-pct-suffix { color:#8a8fa3; font-size:13px; }
.qs2-unit-btn { border:1px solid #d7d9e2; background:#f3f4f8; color:#5a5f73; border-radius:5px; min-width:30px; height:28px; padding:0 7px; font-size:13px; font-weight:600; cursor:pointer; line-height:1; }
.qs2-unit-btn:hover { background:#e9ebf2; }
/* Static "%" indicator for Tax/Discount (percentage-only — no PKR toggle). */
.qs2-unit-btn.qs2-unit-static { cursor:default; display:inline-flex; align-items:center; justify-content:center; }
.qs2-unit-btn.qs2-unit-static:hover { background:#f3f4f8; }
.qs2-disc-cap { display:block; font-size:10px; color:#9a9aad; margin-top:3px; }
.qs2-breakdown { display:flex; flex-direction:column; gap:2px; font-size:12px; color:#6b6b80; min-width:170px; }
.qs2-breakdown > div { display:flex; justify-content:space-between; gap:20px; font-variant-numeric:tabular-nums; }
/* ---- Edit-mode badge + action bar ---- */
.qs2-edit-badge { display:inline-flex; align-items:center; height:34px; padding:0 14px; border-radius:17px;
  background:#efe9ff; color:#6b3df5; font-weight:700; font-size:13px; }
.qs2-editbar { display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap;
  margin-top:12px; padding:14px 16px; border:1px solid #e2def5; border-radius:14px; background:#faf8ff; }
.qs2-edit-note { color:#6a6f82; font-size:13px; }
.qs2-edit-actions { display:flex; gap:10px; }
.qs2-edit-cancel { border:1px solid #d7d9e2; background:#fff; color:#5a5f73; border-radius:10px; height:44px; padding:0 20px; font-weight:700; cursor:pointer; }
.qs2-edit-cancel:hover { background:#f3f4f8; }
.qs2-edit-save { border:none; background:#6b3df5; color:#fff; border-radius:10px; height:44px; padding:0 26px; font-weight:800; font-size:15px; cursor:pointer; }
.qs2-edit-save:hover { background:#5a2fe0; }
.qs2-edit-save:disabled { opacity:.5; cursor:not-allowed; }
.qs2-grand { display:flex; flex-direction:column; align-items:flex-end; }
.qs2-grand span { font-size:12px; color:#8a8fa3; font-weight:700; letter-spacing:.5px; }
.qs2-grand strong { font-size:28px; font-weight:800; color:#2b2b3a; font-variant-numeric:tabular-nums; }

/* ---- Inline payment ---- */
.qs2-payment { margin-top:16px; padding:16px; border:1px solid #e6e6ef; border-radius:10px; background:#fbfaff; }
.qs2-payment.is-active { border-color:#7c4dff; box-shadow:0 0 0 3px rgba(124,77,255,.12); }
.qs2-pay-head { font-size:12px; letter-spacing:.6px; font-weight:800; color:#6b5ce0; margin-bottom:10px; }
.qs2-pay-row { display:flex; align-items:flex-end; gap:16px; flex-wrap:wrap; }
.qs2-pay-field { display:flex; flex-direction:column; gap:4px; }
.qs2-pay-field label { font-size:11px; color:#8a8fa3; font-weight:700; letter-spacing:.4px; }
.qs2-pay-input { width:200px; border:1px solid #d5d0ee; border-radius:8px; padding:10px 12px; font-size:18px; font-weight:600; }
.qs2-pay-input:focus { outline:none; border-color:#7c4dff; box-shadow:0 0 0 3px rgba(124,77,255,.15); }
.qs2-pay-input.is-short { border-color:#e53935; box-shadow:0 0 0 3px rgba(229,57,53,.12); }
.qs2-pay-input.is-credit { border-color:#f39c12; box-shadow:0 0 0 3px rgba(243,156,18,.15); }
.qs2-pay-warn { display:block; margin-top:4px; color:#e53935; font-size:11px; font-weight:600; }
.qs2-pay-warn.qs2-pay-credit { color:#d98200; }
.qs2-pay-proof-field { max-width:260px; }
.qs2-pay-proof-strip { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.qs2-pay-proof-thumb { position:relative; display:inline-block; }
.qs2-pay-proof-thumb img { height:54px; width:auto; max-width:90px; object-fit:cover; border:1px solid #d5d0ee; border-radius:8px; cursor:zoom-in; display:block; }
.qs2-pay-proof-x { position:absolute; top:-7px; right:-7px; width:18px; height:18px; line-height:16px; text-align:center; border:0; border-radius:50%; background:#e53935; color:#fff; font-size:13px; font-weight:700; cursor:pointer; padding:0; }
.qs2-proof { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:8px; }
.qs2-proof-pick { display:inline-flex; align-items:center; gap:6px; cursor:pointer; font-size:12px; font-weight:600; color:#7c4dff; background:rgba(124,77,255,.08); border:1px dashed #b9a6ff; border-radius:8px; padding:5px 10px; }
.qs2-proof-count { font-size:11px; color:#1f9d55; font-weight:600; }
.qs2-proof-clear { border:none; background:none; color:#e5484d; font-size:11px; cursor:pointer; text-decoration:underline; }
.qs2-wa-send { border:none; background:#25d366; color:#fff; font-weight:600; font-size:13px; border-radius:10px; padding:9px 16px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; }
.qs2-wa-send:hover { background:#1fbd5a; }
.qs2-wa-dl { border:1px solid #c9ccd6; background:#fff; color:#3b3f51; font-weight:600; font-size:13px; border-radius:10px; padding:9px 16px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; }
.qs2-wa-dl:hover { background:#f3f4f8; }
.qs2-change { font-size:22px; font-weight:800; color:#1e9e5a; font-variant-numeric:tabular-nums; }
.qs2-change.qs2-due { color:#d98200; }
.qs2-pay-btn.qs2-pay-credit-btn { background:linear-gradient(90deg,#f0a132,#e08e12); }
.qs2-dues-btn { background:rgba(243,156,18,.12); color:#d98200; border:1px solid rgba(243,156,18,.4); border-radius:8px; padding:4px 12px; font-size:12px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:6px; }
.qs2-dues-btn:disabled { opacity:.45; cursor:not-allowed; }
.qs2-msale-btn { background:#fff; color:#5a33e6; border:1px solid rgba(255,255,255,.75); border-radius:8px; padding:5px 12px; font-size:12px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:7px; box-shadow:0 1px 5px rgba(0,0,0,.14); animation: qsMsalePulse 1.8s ease-in-out infinite; }
.qs2-msale-btn:hover { background:#f4f1ff; }
.qs2-msale-badge { background:#ff4d4f; color:#fff; border-radius:11px; min-width:19px; height:19px; line-height:19px; text-align:center; padding:0 6px; font-size:11px; font-weight:800; }
@keyframes qsMsalePulse { 0%,100% { box-shadow:0 0 0 0 rgba(255,77,79,.0), 0 1px 5px rgba(0,0,0,.14); } 50% { box-shadow:0 0 0 5px rgba(255,77,79,.22), 0 1px 5px rgba(0,0,0,.14); } }
/* Sales popup (Alt+R) */
.qs2-sl-filters { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; }
.qs2-sl-search { flex:1 1 240px; min-width:180px; }
.qs2-sl-date { flex:0 0 160px; }
.qs2-sl-pay { flex:0 0 150px; }
.qs2-sl-table th { font-size:11px; text-transform:uppercase; color:#8a94a6; white-space:nowrap; }
.qs2-sl-table td { vertical-align:middle; }
.qs2-sl-foot { display:flex; align-items:center; justify-content:space-between; margin-top:10px; }
.qs2-sl-pager { display:flex; align-items:center; }
/* Invoice print popup */
.qs2-print-bar { display:flex; align-items:center; justify-content:center; flex-wrap:wrap; gap:6px; margin-bottom:10px; padding-bottom:10px; border-bottom:1px solid #e6e6ef; }
.qs2-print-paper { width:auto; display:inline-block; }
/* Return popup */
.qs2-ret-table th { font-size:11px; text-transform:uppercase; color:#8a94a6; }
.qs2-ret-table td { vertical-align:middle; }
.qs2-ret-qty { display:inline-flex; align-items:center; gap:6px; }
.qs2-ret-qty input { width:70px; }
.qs2-ret-foot { display:flex; align-items:flex-end; justify-content:space-between; gap:12px; margin-top:12px; padding-top:12px; border-top:1px solid #e6e6ef; flex-wrap:wrap; }
.qs2-ret-total { font-size:16px; margin-top:4px; }
.qs2-ret-total strong { color:#dc3545; font-size:19px; }
.qs2-ret-confirm-q { display:block; color:#8a4b00; font-size:12.5px; margin-bottom:8px; max-width:420px; }
/* ---- Exchange section inside the Return popup ---- */
.qs2-ex-section { margin-top:14px; padding-top:12px; border-top:1px dashed #d7d9e3; }
.qs2-ex-head { font-weight:700; font-size:13px; margin-bottom:8px; color:#3b4252; }
.qs2-ex-search { position:relative; }
.qs2-ex-results { position:absolute; z-index:20; left:0; right:0; margin:2px 0 0; padding:4px 0; list-style:none; background:#fff; border:1px solid #e0e2ec; border-radius:8px; box-shadow:0 8px 24px rgba(0,0,0,.1); max-height:240px; overflow:auto; }
.qs2-ex-results li { padding:7px 12px; cursor:pointer; font-size:13px; }
.qs2-ex-results li:hover, .qs2-ex-results li.qs2-ex-active { background:#eef1fb; }
.qs2-ex-results li.qs2-ex-oos { opacity:.6; }
.qs2-ex-stk { font-size:11px; color:#1e7e34; margin-left:8px; }
.qs2-ex-stk.out { color:#dc3545; }
.qs2-ex-stkin { color:#1e7e34; }
.qs2-ex-stkin.out { color:#dc3545; }
.qs2-ex-settle { margin-top:10px; background:#f7f8fc; border-radius:8px; padding:10px 14px; }
.qs2-ex-row { display:flex; justify-content:space-between; font-size:13px; padding:2px 0; }
.qs2-ex-net { font-weight:800; font-size:16px; margin-top:4px; padding-top:6px; border-top:1px solid #e6e6ef; }
.qs2-ex-net.collect span:last-child { color:#1e7e34; }
.qs2-ex-net.refund span:last-child { color:#dc3545; }
.qs2-ex-pay { display:flex; gap:8px; margin-top:8px; align-items:center; }
.qs2-ex-paynow { display:flex; align-items:center; gap:6px; }
.qs2-ex-paynow label { margin:0; font-size:12px; color:#3b4252; white-space:nowrap; }
.qs2-ex-paynow input { width:120px; }
.qs2-ex-remain { margin-left:auto; font-size:13px; text-align:right; }
.qs2-ex-remain.due strong { color:#d98200; }
/* ---- Exchange receipt ---- */
.qs2-rcpt { font-family:"DejaVu Sans Mono", monospace; font-size:12.5px; color:#1f2430; }
.qs2-rcpt h4 { text-align:center; font-size:14px; letter-spacing:1px; margin:0 0 6px; }
.qs2-rcpt-meta { text-align:center; font-size:11.5px; }
.qs2-rcpt hr { border:none; border-top:1px dashed #adb3c2; margin:7px 0; }
.qs2-rcpt-tbl { width:100%; border-collapse:collapse; }
.qs2-rcpt-tbl td { padding:2px 0; vertical-align:top; }
.qs2-rcpt-tbl td.r { text-align:right; white-space:nowrap; padding-left:8px; }
.qs2-rcpt-tbl td.minus { color:#c0392b; }
.qs2-rcpt-sec { font-weight:700; text-transform:uppercase; font-size:11px; color:#6b7280; padding-top:6px; }
.qs2-rcpt-tbl tr.net td { font-weight:800; font-size:14px; border-top:1px solid #e6e6ef; padding-top:5px; }
.qs2-dues-summary { display:flex; justify-content:space-between; align-items:center; background:rgba(243,156,18,.1); border-radius:8px; padding:10px 14px; margin-bottom:12px; font-weight:600; }
.qs2-dues-summary strong { font-size:20px; color:#d98200; }
.qs2-dues-table th { font-size:11px; text-transform:uppercase; color:#8a94a6; }
.qs2-dues-table .qs2-due-amt { font-weight:800; color:#d98200; }
.qs2-pay-method { border:1px solid #d5d0ee; border-radius:8px; padding:10px 12px; font-size:14px; background:#fff; text-transform:capitalize; }
.qs2-pay-btn { margin-left:auto; background:linear-gradient(90deg,#17b06b,#12a05f); color:#fff; border:none; border-radius:10px; padding:14px 28px; font-size:16px; font-weight:800; letter-spacing:.4px; cursor:pointer; display:flex; align-items:center; gap:10px; }
.qs2-pay-btn:disabled { opacity:.5; cursor:not-allowed; }
.qs2-quickcash { display:flex; gap:8px; flex-wrap:wrap; margin-top:12px; }
.qs2-quickcash button { border:1px solid #e2e4ee; background:#fff; border-radius:8px; padding:6px 14px; font-size:13px; cursor:pointer; }
.qs2-quickcash button:hover { border-color:#7c4dff; color:#7c4dff; }
.qs2-clear { margin-left:auto; color:#e04b4b !important; border-color:#f3d0d0 !important; }

/* Pay by QR */
.qs2-payqr-btn { width:100%; margin-top:10px; background:#fff; color:#4f46e5; border:1.5px solid #c7d2fe;
  border-radius:10px; padding:11px 16px; font-size:14px; font-weight:700; cursor:pointer; display:flex;
  align-items:center; justify-content:center; gap:8px; }
.qs2-payqr-btn:hover:not(:disabled) { background:#eef2ff; border-color:#818cf8; }
.qs2-payqr-btn:disabled { opacity:.5; cursor:not-allowed; }
.qs-payqr { text-align:center; }
.qs-payqr-methods { display:flex; gap:8px; justify-content:center; flex-wrap:wrap; margin-bottom:12px; }
.qs-payqr-tab { border:1px solid #e2e4ee; background:#fff; border-radius:999px; padding:5px 14px; font-size:13px; cursor:pointer; }
.qs-payqr-tab.active { background:linear-gradient(135deg,#7c4dff,#9c6bff); color:#fff; border-color:transparent; }
.qs-payqr-amount { font-size:26px; font-weight:800; color:#111827; margin-bottom:10px; }
.qs-payqr-box { display:inline-block; padding:12px; background:#fff; border:1px solid #eceef5; border-radius:12px; }
.qs-payqr-img { width:220px; height:220px; max-width:60vw; object-fit:contain; display:block; }
.qs-payqr-num { margin:12px 0 4px; font-size:17px; color:#111827; }
.qs-payqr-num .qs-payqr-label { display:block; font-size:12px; color:#6b7280; text-transform:uppercase; letter-spacing:.4px; }
.qs-payqr-msg { padding:22px 16px; border:1px dashed #d8dbe6; border-radius:12px; background:#fafafe; color:#4b5563; }
.qs-payqr-msg i { font-size:34px; color:#b4b9c9; display:block; margin-bottom:8px; }
.qs-payqr-msg p { margin:0; font-size:14px; }
.qs-payqr-msg .qs-payqr-msg-sub { margin-top:6px; font-size:12px; color:#9095a3; }
.qs-payqr-hint { font-size:13px; color:#6b7280; margin:10px 2px 16px; }
.qs-payqr-actions { display:flex; gap:10px; }
.qs-payqr-cancel { flex:0 0 auto; background:#fff; border:1px solid #e2e4ee; color:#6b7280; border-radius:10px; padding:11px 18px; font-weight:600; cursor:pointer; }
.qs-payqr-confirm { flex:1; background:linear-gradient(90deg,#17b06b,#12a05f); color:#fff; border:none; border-radius:10px; padding:11px 18px; font-weight:800; cursor:pointer; }
.qs-payqr-confirm:disabled { opacity:.5; cursor:not-allowed; }

@media (max-width: 900px) {
  .qs2-cw { grid-template-columns:1fr; }
  .qs2-totalsbar { flex-direction:column; align-items:stretch; }
  .qs2-grand { align-items:flex-start; }
  .qs2-pay-btn { margin-left:0; width:100%; justify-content:center; }
}

/* ============================ Mobile / tablet (phone-first) ============================ */
@media (max-width: 768px) {
  .qs2-card { padding:12px; }

  /* ---- Header bar + meta ---- */
  .qs2-topbar { flex-wrap:wrap; gap:8px; padding:10px 14px; }
  .qs2-topmeta { flex-wrap:wrap; gap:8px 12px; width:100%; }
  .qs2-hints { padding:8px 12px; gap:6px 10px; }

  /* ---- Customer / warehouse / bills bar: each field takes its own row ---- */
  .qs2-tb-field { flex:1 1 220px; min-width:0; }
  .qs2-cust-select, .qs2-wh-select { width:100%; }
  .qs2-tb-sep { display:none; }
  .qs2-hold-tb { margin-left:0; }

  /* ---- Floating search results: full width so they don't overflow the viewport ---- */
  .qs-results { width:100%; min-width:0; left:0; right:0; }

  /* ---- Cart grid → stacked cards (the fixed 11-col table is unusable on a phone) ---- */
  .qs2-gridwrap { max-height:none; overflow:visible; border:none; border-radius:0; }
  .qs2-grid { display:block; width:100%; table-layout:auto; }
  .qs2-grid thead { display:none; }
  .qs2-grid tbody { display:block; }
  .qs2-grid tbody tr {
    display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); gap:10px 14px;
    position:relative; border:1px solid #e6e6ef; border-radius:12px;
    padding:12px 12px 10px; margin-bottom:12px; background:#fff;
    box-shadow:0 2px 8px rgba(20,20,43,.05);
  }
  .qs2-grid tbody tr:hover { background:#fff; }
  .qs2-grid tbody tr.qs-row-sel { background:#faf9ff; box-shadow:0 0 0 2px #7c4dff; }
  .qs2-grid tbody td {
    display:block; width:auto !important; min-width:0; text-align:left !important;
    padding:0; border-bottom:none; vertical-align:top; overflow-wrap:anywhere;
  }
  /* keep inputs + their flex wrappers from forcing the grid track wider than the card */
  .qs2-grid tbody td .qs2-amt-line,
  .qs2-grid tbody td .qs2-inp-suffix,
  .qs2-grid tbody td .qs2-tax-line { min-width:0; max-width:100%; }
  .qs2-grid tbody td .qs2-cell-input { max-width:100%; }
  .qs2-grid tbody td::before {
    content:attr(data-label); display:block; font-size:10px; font-weight:700;
    color:#8a8fa3; text-transform:uppercase; letter-spacing:.3px; margin-bottom:4px;
  }
  /* Row number: not useful on a phone card */
  .qs2-grid tbody td.qs2-c-no { display:none; }
  /* Product name spans the full card width at the top (leave room for the × button) */
  .qs2-grid tbody td.qs2-c-prod { grid-column:1 / -1; padding-right:34px; }
  .qs2-grid tbody td.qs2-c-prod::before { display:none; }
  /* Remove button pinned to the card's top-right corner */
  .qs2-grid tbody td.qs2-c-rm { position:absolute; top:10px; right:10px; padding:0; }
  .qs2-grid tbody td.qs2-c-rm::before { display:none; }
  .qs2-rm-btn2 { opacity:1 !important; }
  /* Line total: full-width footer of the card */
  .qs2-grid tbody td.qs2-c-total {
    grid-column:1 / -1; margin-top:2px; padding-top:8px;
    border-top:1px dashed #eef0f4; font-size:15px;
  }
  /* Controls align to the start of their cell instead of centering */
  .qs2-amt-line, .qs2-inp-suffix, .qs2-tax-line { justify-content:flex-start; }
  .qs2-cap { text-align:left; }
  /* Empty-cart row stays a single full-width line */
  .qs2-grid tbody td.qs2-empty { grid-column:1 / -1; text-align:center !important; }
  .qs2-grid tbody td.qs2-empty::before { display:none; }

  /* ---- Totals ---- */
  .qs2-adjust { width:100%; }
  .qs2-adjust label { flex:1 1 30%; }
  .qs2-adjust input { width:100%; }
  .qs2-breakdown { width:100%; min-width:0; }
  .qs2-grand strong { font-size:24px; }

  /* ---- Inline payment: each field stacks full width ---- */
  .qs2-pay-row { gap:12px; }
  .qs2-pay-field { flex:1 1 100%; }
  .qs2-pay-input, .qs2-pay-method { width:100%; }
  .qs2-pay-btn { margin-left:0; width:100%; justify-content:center; }
  .qs2-wholesale-pay { flex:1 1 100%; }
  .qs2-wa-dl, .qs2-wa-send { flex:1 1 100%; justify-content:center; }
  .qs2-clear { margin-left:0; }

  /* ---- Invoice details: one field per row ---- */
  .qs-invoice-details .qs-field { flex:1 1 100%; }
}
</style>

<!-- Non-scoped: targets the BootstrapVue-generated .modal-dialog (dialog-class), which a scoped
     rule can't reach. Widens the Sales Print/Return popup so its action buttons never clip. -->
<style>
.qs2-sl-dialog { max-width: 1180px; width: 95vw; }
@media (max-width: 1240px) { .qs2-sl-dialog { width: 96vw; } }
</style>
