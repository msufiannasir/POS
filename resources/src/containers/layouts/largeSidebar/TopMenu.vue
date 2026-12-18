<template>
  <!-- Horizontal top menu with cascading submenus (desktop-style).
       Works on BOTH hover and click: hover opens for quick access, clicking a
       top item (or a ▸ parent) toggles it open/pinned. Click outside or pick an
       item to close. All visibility rules (feature flags + permissions) mirror
       the old Sidebar.vue so no user can reach anything they couldn't before. -->
  <nav class="tm-nav" ref="nav" :class="{ 'tm-mobile-open': mobileOpen }">
    <!-- Hamburger: only shown when the bar collapses (<=1199px). Tapping it
         opens/closes the menu as a dropdown panel. -->
    <button type="button" class="tm-burger" :aria-expanded="mobileOpen ? 'true' : 'false'"
      aria-label="Toggle menu" @click.stop="mobileOpen = !mobileOpen">
      <span></span><span></span><span></span>
    </button>
    <ul class="tm-menu">
      <!-- 1. Dashboard -->
      <li class="tm-top">
        <router-link class="tm-label" to="/app/dashboard" @click.native="closeAll"><i class="i-Bar-Chart"></i><span v-html="ul($t('dashboard'),'D')"></span></router-link>
      </li>

      <!-- 2. Sale -->
      <li v-if="showSale" class="tm-top" :class="{ 'is-open': openTop==='sale', 'is-active': activeTop==='sale' }">
        <a class="tm-label" href="#" @click.prevent="toggleTop('sale')"><i class="i-Full-Cart"></i><span v-html="ul($t('Sales'),'S')"></span><b class="tm-caret"></b></a>
        <ul class="tm-drop">
          <li v-if="(featureOn('sales') || featureOn('pos')) && has('Pos_view')" class="tm-item"><router-link to="/app/sales/sale" @click.native="closeAll"><i class="i-Shopping-Cart"></i>Quick Sale</router-link></li>
          <!-- Create Sale hidden per request (Quick Sale covers this flow). To restore, un-comment.
          <li v-if="featureOn('sales') && has('Sales_add')" class="tm-item"><router-link to="/app/sales/store" @click.native="closeAll"><i class="i-Add-File"></i>{{ $t('AddSale') }}</router-link></li>
          -->
          <li v-if="featureOn('sales') && has('Sales_view')" class="tm-item"><router-link to="/app/sales/list" @click.native="closeAll"><i class="i-Files"></i>{{ $t('ListSales') }}</router-link></li>
          <li v-if="featureOn('sales') && has('Customers_view')" class="tm-item"><router-link to="/app/sales/pending_credit" @click.native="closeAll"><i class="i-Wallet"></i>Pending Credit</router-link></li>
          <li v-if="featureOn('sales') && has('Sales_view')" class="tm-item"><router-link to="/app/sales/credit_history" @click.native="closeAll"><i class="i-Money-2"></i>Credit History</router-link></li>
          <li v-if="featureOn('sales') && has('Sales_delete')" class="tm-item"><router-link to="/app/sales/deleted" @click.native="closeAll"><i class="i-Trash"></i>Deleted Sales</router-link></li>
          <li v-if="featureOn('pos') && has('Pos_view')" class="tm-item"><router-link to="/app/pos" @click.native="closeAll"><i class="i-Cash-Register"></i>POS</router-link></li>
          <li v-if="has('Pos_view')" class="tm-item"><router-link to="/app/cash_register" @click.native="closeAll"><i class="i-Cash-register-2"></i>Cash Register</router-link></li>
          <li v-if="featureOn('sales') && has('shipment')" class="tm-item"><router-link to="/app/sales/shipment" @click.native="closeAll"><i class="i-Delivery-Time"></i>{{ $t('Shipments') }}</router-link></li>
          <li v-if="featureOn('sale_return') && has('Sale_Returns_view')" class="tm-item tm-sep"><router-link to="/app/sale_return/list" @click.native="closeAll"><i class="i-Right"></i>{{ $t('SalesReturn') }}</router-link></li>
        </ul>
      </li>

      <!-- 3. Purchase -->
      <li v-if="showPurchase" class="tm-top" :class="{ 'is-open': openTop==='purchase', 'is-active': activeTop==='purchase' }">
        <a class="tm-label" href="#" @click.prevent="toggleTop('purchase')"><i class="i-Receipt"></i><span v-html="ul($t('Purchases'),'P')"></span><b class="tm-caret"></b></a>
        <ul class="tm-drop">
          <li v-if="has('Purchases_add')" class="tm-item"><router-link to="/app/purchases/store" @click.native="closeAll"><i class="i-Add-File"></i>{{ $t('AddPurchase') }}</router-link></li>
          <li v-if="has('Purchases_view')" class="tm-item"><router-link to="/app/purchases/list" @click.native="closeAll"><i class="i-Files"></i>{{ $t('ListPurchases') }}</router-link></li>
          <li v-if="has('Suppliers_view')" class="tm-item"><router-link to="/app/purchases/supplier_payables" @click.native="closeAll"><i class="i-Wallet"></i>Supplier Payables</router-link></li>
          <li v-if="has('Purchases_view')" class="tm-item"><router-link to="/app/purchases/credit_history" @click.native="closeAll"><i class="i-Money-2"></i>Credit History</router-link></li>
          <li v-if="has('Purchases_add')" class="tm-item"><router-link to="/app/purchases/import_purchases" @click.native="closeAll"><i class="i-Add-File"></i>{{ $t('Import_Purchases') }}</router-link></li>
          <li v-if="has('Purchases_delete')" class="tm-item"><router-link to="/app/purchases/deleted" @click.native="closeAll"><i class="i-Trash"></i>Deleted Purchases</router-link></li>
          <li v-if="featureOn('purchase_return') && has('Purchase_Returns_view')" class="tm-item tm-sep"><router-link to="/app/purchase_return/list" @click.native="closeAll"><i class="i-Left"></i>{{ $t('PurchasesReturn') }}</router-link></li>
        </ul>
      </li>

      <!-- 4. Product -->
      <li v-if="showProducts" class="tm-top" :class="{ 'is-open': openTop==='product', 'is-active': activeTop==='product' }">
        <a class="tm-label" href="#" @click.prevent="toggleTop('product')"><i class="i-Library-2"></i><span v-html="ul($t('Products'),'U')"></span><b class="tm-caret"></b></a>
        <ul class="tm-drop">
          <!-- Priority order (per request): Products, Categories, Brands first. -->
          <li v-if="has('products_view')" class="tm-item"><router-link to="/app/products/list" @click.native="closeAll"><i class="i-Files"></i>{{ $t('productsList') }}</router-link></li>
          <li v-if="has('category')" class="tm-item"><router-link to="/app/products/Categories" @click.native="closeAll"><i class="i-Duplicate-Layer"></i>{{ $t('Categories') }}</router-link></li>
          <li v-if="has('brand')" class="tm-item"><router-link to="/app/products/Brands" @click.native="closeAll"><i class="i-Bookmark"></i>{{ $t('Brand') }}</router-link></li>
          <li v-if="has('products_add')" class="tm-item"><router-link to="/app/products/store" @click.native="closeAll"><i class="i-Add-File"></i>{{ $t('AddProduct') }}</router-link></li>
          <li v-if="has('products_add')" class="tm-item"><router-link to="/app/connect_phone" @click.native="closeAll"><i class="i-QR-Code"></i>Add by phone</router-link></li>
          <li v-if="has('products_add')" class="tm-item"><router-link to="/app/products/grid" @click.native="closeAll"><i class="i-File-Horizontal-Text"></i>Quick Products Entry</router-link></li>
          <li v-if="has('products_edit')" class="tm-item"><router-link to="/app/products/update-prices" @click.native="closeAll"><i class="i-Money-2"></i>Update prices</router-link></li>
          <li v-if="has('barcode_view')" class="tm-item"><router-link to="/app/products/barcode" @click.native="closeAll"><i class="i-Bar-Code"></i>{{ $t('Printbarcode') }}</router-link></li>
          <li v-if="has('count_stock')" class="tm-item"><router-link to="/app/products/count_stock" @click.native="closeAll"><i class="i-Check-2"></i>{{ $t('CountStock') }}</router-link></li>
          <li v-if="has('count_stock') || has('products_view')" class="tm-item"><router-link to="/app/stock_count" @click.native="closeAll"><i class="i-Check-2"></i>Physical Count</router-link></li>
          <li v-if="has('Purchases_add') || has('products_view')" class="tm-item"><router-link to="/app/reorder_suggestions" @click.native="closeAll"><i class="i-Shopping-Cart"></i>Reorder Suggestions</router-link></li>
          <li v-if="has('unit')" class="tm-item"><router-link to="/app/products/Units" @click.native="closeAll"><i class="i-Quotes"></i>{{ $t('Units') }}</router-link></li>
          <li v-if="has('products_delete')" class="tm-item"><router-link to="/app/products/deleted" @click.native="closeAll"><i class="i-Trash"></i>Deleted Products</router-link></li>
        </ul>
      </li>

      <!-- 5. Report (long list -> scrolls; Payments shown inline so the scroll
           container doesn't clip a flyout) -->
      <li v-if="showReports" class="tm-top" :class="{ 'is-open': openTop==='report', 'is-active': activeTop==='report' }">
        <a class="tm-label" href="#" @click.prevent="toggleTop('report')"><i class="i-Line-Chart"></i><span v-html="ul($t('Reports'),'R')"></span><b class="tm-caret"></b></a>
        <ul class="tm-drop tm-scroll">
          <li v-if="hasAnyPayments" class="tm-head">{{ $t('Payments') }}</li>
          <li v-if="has('Reports_payments_Purchases')" class="tm-item"><router-link to="/app/reports/payments_purchase" @click.native="closeAll">{{ $t('Purchases') }}</router-link></li>
          <li v-if="has('Reports_payments_Sales')" class="tm-item"><router-link to="/app/reports/payments_sale" @click.native="closeAll">{{ $t('Sales') }}</router-link></li>
          <li v-if="has('Reports_payments_Sale_Returns')" class="tm-item"><router-link to="/app/reports/payments_sales_returns" @click.native="closeAll">{{ $t('SalesReturn') }}</router-link></li>
          <li v-if="has('Reports_payments_purchase_Return')" class="tm-item"><router-link to="/app/reports/payments_purchases_returns" @click.native="closeAll">{{ $t('PurchasesReturn') }}</router-link></li>
          <li v-if="has('Reports_profit')" class="tm-item" :class="{ 'tm-sep': hasAnyPayments }"><router-link to="/app/reports/profit_and_loss" @click.native="closeAll">{{ $t('ProfitandLoss') }}</router-link></li>
          <li v-if="has('inventory_valuation')" class="tm-item"><router-link to="/app/reports/inventory_valuation_summary" @click.native="closeAll">{{ $t('Inventory_Valuation') }}</router-link></li>
          <li v-if="has('expenses_report')" class="tm-item"><router-link to="/app/reports/expenses_report" @click.native="closeAll">{{ $t('Expense_Report') }}</router-link></li>
          <li v-if="has('deposits_report')" class="tm-item"><router-link to="/app/reports/deposits_report" @click.native="closeAll">{{ $t('Deposits_Report') }}</router-link></li>
          <li v-if="has('Reports_quantity_alerts')" class="tm-item"><router-link to="/app/reports/quantity_alerts" @click.native="closeAll">{{ $t('ProductQuantityAlerts') }}</router-link></li>
          <li v-if="has('Warehouse_report')" class="tm-item"><router-link to="/app/reports/warehouse_report" @click.native="closeAll">{{ $t('Warehouse_report') }}</router-link></li>
          <li v-if="has('stock_report')" class="tm-item"><router-link to="/app/reports/stock_report" @click.native="closeAll">{{ $t('stock_report') }}</router-link></li>
          <li v-if="has('product_report')" class="tm-item"><router-link to="/app/reports/product_report" @click.native="closeAll">{{ $t('product_report') }}</router-link></li>
          <li v-if="has('Reports_sales')" class="tm-item"><router-link to="/app/reports/sales_report" @click.native="closeAll">{{ $t('SalesReport') }}</router-link></li>
          <li v-if="has('product_sales_report')" class="tm-item"><router-link to="/app/reports/product_sales_report" @click.native="closeAll">{{ $t('product_sales_report') }}</router-link></li>
          <li v-if="has('Reports_purchase')" class="tm-item"><router-link to="/app/reports/purchase_report" @click.native="closeAll">{{ $t('PurchasesReport') }}</router-link></li>
          <li v-if="has('product_purchases_report')" class="tm-item"><router-link to="/app/reports/product_purchases_report" @click.native="closeAll">{{ $t('Product_purchases_report') }}</router-link></li>
          <li v-if="has('Reports_customers')" class="tm-item"><router-link to="/app/reports/customers_report" @click.native="closeAll">{{ $t('CustomersReport') }}</router-link></li>
          <li v-if="has('Reports_suppliers')" class="tm-item"><router-link to="/app/reports/providers_report" @click.native="closeAll">{{ $t('SuppliersReport') }}</router-link></li>
          <li v-if="has('Top_products')" class="tm-item"><router-link to="/app/reports/top_selling_products" @click.native="closeAll">{{ $t('Top_Selling_Products') }}</router-link></li>
          <li v-if="has('Top_customers')" class="tm-item"><router-link to="/app/reports/top_customers" @click.native="closeAll">{{ $t('Top_customers') }}</router-link></li>
          <li v-if="has('users_report')" class="tm-item"><router-link to="/app/reports/users_report" @click.native="closeAll">{{ $t('Users_Report') }}</router-link></li>
          <li v-if="has('users_report')" class="tm-item"><router-link to="/app/activity_log" @click.native="closeAll">Activity Log</router-link></li>
          <li v-if="has('users_report')" class="tm-item"><router-link to="/app/shop_audit" @click.native="closeAll">Shop Audit</router-link></li>
          <li v-if="has('stock_report')" class="tm-item"><router-link to="/app/stock_card" @click.native="closeAll">Stock Card</router-link></li>
        </ul>
      </li>

      <!-- 6. Setting  (Accounting / People / Adjustment as flyouts) -->
      <li v-if="showSetting" class="tm-top" :class="{ 'is-open': openTop==='setting', 'is-active': activeTop==='setting' }">
        <a class="tm-label" href="#" @click.prevent="toggleTop('setting')"><i class="i-Data-Settings"></i><span v-html="ul($t('Settings'),'G')"></span><b class="tm-caret"></b></a>
        <ul class="tm-drop">
          <template v-if="showSettingsCore">
            <li v-if="has('setting_system')" class="tm-item"><router-link to="/app/settings/System_settings" @click.native="closeAll"><i class="i-Gear"></i>{{ $t('SystemSettings') }}</router-link></li>
            <li v-if="has('setting_system')" class="tm-item"><router-link to="/app/settings/feature_access" @click.native="closeAll"><i class="i-Gears"></i>Feature Access</router-link></li>
            <li class="tm-item"><router-link to="/app/settings/my_plan" @click.native="closeAll"><i class="i-Credit-Card"></i>My Plan</router-link></li>
            <li v-if="has('pos_settings')" class="tm-item"><router-link to="/app/settings/pos_settings" @click.native="closeAll"><i class="i-Cash-Register"></i>{{ $t('pos_settings') }}</router-link></li>
            <li v-if="has('pos_settings')" class="tm-item"><router-link to="/app/connect_phone" @click.native="closeAll"><i class="i-QR-Code"></i>Connect a phone</router-link></li>
            <li v-if="has('pos_settings') && $featureOn('mobile_monitor')" class="tm-item"><router-link to="/app/settings/mobile_activity" @click.native="closeAll"><i class="i-Smartphone"></i>Mobile Activity</router-link></li>
            <li v-if="has('pos_settings') && $featureOn('customer_pricecheck')" class="tm-item"><router-link to="/app/settings/customer_qr" @click.native="closeAll"><i class="i-QR-Code"></i>Customer QR</router-link></li>
            <li v-if="has('pos_settings') && $featureOn('customer_pricecheck')" class="tm-item"><router-link to="/app/settings/customer_scans" @click.native="closeAll"><i class="i-Receipt-4"></i>Customer Scans</router-link></li>
            <li class="tm-item"><router-link to="/app/settings/quick_sale_shortcuts" @click.native="closeAll"><i class="i-Keyboard"></i>Quick Sale Shortcuts</router-link></li>
            <li class="tm-item"><router-link to="/app/settings/security_pin" @click.native="closeAll"><i class="i-Lock-2"></i>Offline Unlock PIN</router-link></li>
            <li v-if="has('payment_gateway')" class="tm-item"><router-link to="/app/settings/payment_gateway" @click.native="closeAll"><i class="i-Money-2"></i>{{ $t('payment_gateway') }}</router-link></li>
            <li v-if="has('permissions_view')" class="tm-item"><router-link to="/app/settings/permissions" @click.native="closeAll"><i class="i-Key"></i>{{ $t('GroupPermissions') }}</router-link></li>
            <li v-if="has('warehouse')" class="tm-item"><router-link to="/app/settings/Warehouses" @click.native="closeAll"><i class="i-Clothing-Store"></i>{{ $t('Warehouses') }}</router-link></li>
            <li v-if="has('currency')" class="tm-item"><router-link to="/app/settings/Currencies" @click.native="closeAll"><i class="i-Dollar-Sign"></i>{{ $t('Currencies') }}</router-link></li>
          </template>

          <!-- Accounting flyout -->
          <li v-if="showAccounting" class="tm-parent tm-sep" :class="{ 'is-open': openFly==='set-acc' }">
            <a href="#" @click.prevent.stop="toggleFly('set-acc')"><i class="i-Wallet"></i>{{ $t('Accounting') }}<b class="tm-arrow"></b></a>
            <ul class="tm-fly">
              <li v-if="has('account')" class="tm-item"><router-link to="/app/accounts" @click.native="closeAll"><i class="i-Files"></i>{{ $t('List_accounts') }}</router-link></li>
              <li v-if="has('transfer_money')" class="tm-item"><router-link to="/app/transfer_money" @click.native="closeAll"><i class="i-Money-2"></i>{{ $t('Transfers_Money') }}</router-link></li>
              <li v-if="has('expense_add')" class="tm-item"><router-link to="/app/expenses/store" @click.native="closeAll"><i class="i-Add-File"></i>{{ $t('Create_Expense') }}</router-link></li>
              <li v-if="has('expense_view')" class="tm-item"><router-link to="/app/expenses/list" @click.native="closeAll"><i class="i-Files"></i>{{ $t('ListExpenses') }}</router-link></li>
              <li v-if="has('deposit_add')" class="tm-item"><router-link to="/app/deposits/store" @click.native="closeAll"><i class="i-Add-File"></i>{{ $t('Create_deposit') }}</router-link></li>
              <li v-if="has('deposit_view')" class="tm-item"><router-link to="/app/deposits/list" @click.native="closeAll"><i class="i-Files"></i>{{ $t('List_Deposit') }}</router-link></li>
              <li v-if="has('expense_view')" class="tm-item"><router-link to="/app/expenses/category" @click.native="closeAll"><i class="i-Files"></i>{{ $t('Expense_Category') }}</router-link></li>
              <li v-if="has('deposit_view')" class="tm-item"><router-link to="/app/deposits/category" @click.native="closeAll"><i class="i-Files"></i>{{ $t('deposit_Category') }}</router-link></li>
            </ul>
          </li>

          <!-- People flyout -->
          <li v-if="showPeople" class="tm-parent" :class="[{ 'tm-sep': !showAccounting }, { 'is-open': openFly==='set-ppl' }]">
            <a href="#" @click.prevent.stop="toggleFly('set-ppl')"><i class="i-Business-Mens"></i>{{ $t('People') }}<b class="tm-arrow"></b></a>
            <ul class="tm-fly">
              <li v-if="has('Customers_view')" class="tm-item"><router-link to="/app/People/Customers" @click.native="closeAll"><i class="i-Administrator"></i>{{ $t('Customers') }}</router-link></li>
              <li v-if="has('Suppliers_view')" class="tm-item"><router-link to="/app/People/Suppliers" @click.native="closeAll"><i class="i-Administrator"></i>{{ $t('Suppliers') }}</router-link></li>
              <li v-if="has('users_view')" class="tm-item"><router-link to="/app/People/Users" @click.native="closeAll"><i class="i-Administrator"></i>{{ $t('Users') }}</router-link></li>
            </ul>
          </li>

          <!-- Adjustment flyout -->
          <li v-if="showAdjustments" class="tm-parent" :class="[{ 'tm-sep': !showAccounting && !showPeople }, { 'is-open': openFly==='set-adj' }]">
            <a href="#" @click.prevent.stop="toggleFly('set-adj')"><i class="i-Edit-Map"></i>{{ $t('StockAdjustement') }}<b class="tm-arrow"></b></a>
            <ul class="tm-fly">
              <li v-if="has('adjustment_add')" class="tm-item"><router-link to="/app/adjustments/store" @click.native="closeAll"><i class="i-Add-File"></i>{{ $t('CreateAdjustment') }}</router-link></li>
              <li v-if="has('adjustment_view')" class="tm-item"><router-link to="/app/adjustments/list" @click.native="closeAll"><i class="i-Files"></i>{{ $t('ListAdjustments') }}</router-link></li>
            </ul>
          </li>

          <!-- Scan Bill flyout (AI) — scan an old bill into a new Sale / Estimate / Purchase -->
          <li v-if="featureOn('bill_scanner')" class="tm-parent tm-sep" :class="{ 'is-open': openFly==='set-scan' }">
            <a href="#" @click.prevent.stop="toggleFly('set-scan')"><i class="i-Receipt-4"></i>Scan Bill<b class="tm-arrow"></b></a>
            <ul class="tm-fly">
              <li v-if="(featureOn('sales') || featureOn('pos')) && has('Pos_view')" class="tm-item"><router-link :to="{ path: '/app/sales/sale', query: { scan: 1 } }" @click.native="closeAll"><i class="i-Shopping-Cart"></i>Scan → New Sale</router-link></li>
              <li v-if="featureOn('quotations') && has('Quotations_add')" class="tm-item"><router-link :to="{ path: '/app/quotations/store', query: { scan: 1 } }" @click.native="closeAll"><i class="i-Checkout-Basket"></i>Scan → New Estimate</router-link></li>
              <li v-if="featureOn('purchases') && has('Purchases_add')" class="tm-item"><router-link :to="{ path: '/app/purchases/store', query: { scan: 1 } }" @click.native="closeAll"><i class="i-Receipt"></i>Scan → New Purchase</router-link></li>
              <li v-if="featureOn('sale_return') && hasAny(['Sale_Returns_add','Sale_Returns_view'])" class="tm-item"><router-link to="/app/sale_return/scan" @click.native="closeAll"><i class="i-Left"></i>Scan → New Sale Return</router-link></li>
            </ul>
          </li>
        </ul>
      </li>

      <!-- 7. Quotation -->
      <li v-if="showQuotations" class="tm-top" :class="{ 'is-open': openTop==='quotation', 'is-active': activeTop==='quotation' }">
        <a class="tm-label" href="#" @click.prevent="toggleTop('quotation')"><i class="i-Checkout-Basket"></i><span v-html="ul('Quotation','Q')"></span><b class="tm-caret"></b></a>
        <ul class="tm-drop">
          <li v-if="has('Quotations_add')" class="tm-item"><router-link to="/app/quotations/store" @click.native="closeAll"><i class="i-Add-File"></i>Create Quotation</router-link></li>
          <li v-if="has('Quotations_view')" class="tm-item"><router-link to="/app/quotations/list" @click.native="closeAll"><i class="i-Files"></i>All Quotations</router-link></li>
        </ul>
      </li>

      <!-- Daily Alerts (plane1 prototype) — placed last, after Quotation -->
      <li v-if="has('Sales_view')" class="tm-top">
        <router-link class="tm-label" to="/app/daily_alerts" @click.native="closeAll"><i class="i-Bell"></i><span v-html="ul('Alerts','A')"></span></router-link>
      </li>

      <!-- Add-ons -->
      <li v-if="getallmodules && getallmodules.length" class="tm-top" :class="{ 'is-open': openTop==='addons' }">
        <a class="tm-label" href="#" @click.prevent="toggleTop('addons')"><i class="i-Add"></i>Add-ons<b class="tm-caret"></b></a>
        <ul class="tm-drop">
          <li v-for="m in getallmodules" :key="m.url" v-show="has(m.permission)" class="tm-item">
            <a :href="m.url" target="_blank" @click="closeAll"><i :class="m.icon"></i>{{ m.name }}</a>
          </li>
        </ul>
      </li>
    </ul>
  </nav>
</template>

<script>
import { mapGetters } from "vuex";
import navShortcutsConfig from "../../../config/nav_shortcuts";

export default {
  name: "TopMenu",
  data() {
    return {
      openTop: null,   // which top-level menu is pinned open (by click)
      openFly: null,   // which side flyout is pinned open (by click)
      mobileOpen: false, // hamburger dropdown open (collapsed <=1199px layout)
      _scMap: null,    // path -> chord string cache (built once)
    };
  },
  computed: {
    ...mapGetters(["currentUserPermissions", "getallmodules", "currentUser", "enabledFeatures"]),

    // Which TOP menu the current route belongs to — used to highlight that menu
    // (Sales/Purchases/… are click-toggles, not router-links, so they need this).
    // Dashboard & Alerts are router-links and highlight themselves via router-link-active.
    activeTop() {
      const p = (this.$route && this.$route.path) || "";
      const inAny = (arr) => arr.some((x) => p === x || p.indexOf(x + "/") === 0);
      if (inAny(["/app/sales", "/app/pos", "/app/cash_register", "/app/sale_return"])) return "sale";
      if (inAny(["/app/purchases", "/app/purchase_return"])) return "purchase";
      if (inAny(["/app/products", "/app/stock_count", "/app/reorder_suggestions"])) return "product";
      if (inAny(["/app/reports", "/app/activity_log", "/app/shop_audit", "/app/stock_card"])) return "report";
      if (inAny(["/app/quotations"])) return "quotation";
      if (inAny(["/app/settings", "/app/accounts", "/app/transfer_money", "/app/expenses", "/app/deposits", "/app/People", "/app/adjustments"])) return "setting";
      return "";
    },

    // ---- group-level visibility (mirrors the sidebar parent v-show rules) ----
    showProducts() {
      return this.featureOn("products") && this.hasAny([
        "products_add", "products_view", "barcode_view", "brand", "unit", "count_stock", "category",
      ]);
    },
    showAdjustments() {
      return this.featureOn("adjustments") && this.hasAny(["adjustment_view", "adjustment_add"]);
    },
    showQuotations() {
      return this.featureOn("quotations") && this.hasAny(["Quotations_view", "Quotations_add"]);
    },
    showPurchase() {
      return (this.featureOn("purchases") && this.hasAny(["Purchases_view", "Purchases_add"]))
        || (this.featureOn("purchase_return") && this.has("Purchase_Returns_view"));
    },
    showSale() {
      return ((this.featureOn("sales") || this.featureOn("pos"))
          && this.hasAny(["Sales_view", "Sales_add", "Pos_view", "shipment"]))
        || (this.featureOn("sale_return") && this.has("Sale_Returns_view"));
    },
    showAccounting() {
      return this.featureOn("accounting") && this.hasAny([
        "expense_view", "expense_add", "deposit_view", "deposit_add", "account", "transfer_money",
      ]);
    },
    showPeople() {
      return this.featureOn("people") && this.hasAny(["Customers_view", "Suppliers_view", "users_view"]);
    },
    showSettingsCore() {
      return this.featureOn("settings") && this.hasAny([
        "setting_system", "sms_settings", "notification_template", "pos_settings", "module_settings",
        "payment_gateway", "mail_settings", "warehouse", "backup", "currency", "permissions_view",
      ]);
    },
    // The combined Setting menu shows if ANY of its sections is visible
    // (incl. the Scan Bill flyout when the AI bill-scanner feature is enabled).
    showSetting() {
      return this.showSettingsCore || this.showAccounting || this.showPeople || this.showAdjustments
        || this.featureOn("bill_scanner");
    },
    hasAnyPayments() {
      return this.hasAny([
        "Reports_payments_Purchases", "Reports_payments_Sales",
        "Reports_payments_Sale_Returns", "Reports_payments_purchase_Return",
      ]);
    },
    showReports() {
      return this.featureOn("reports") && this.hasAny([
        "Reports_payments_Sales", "Reports_payments_Purchases", "Reports_payments_Sale_Returns",
        "Reports_payments_purchase_Return", "Warehouse_report", "Reports_profit", "inventory_valuation",
        "expenses_report", "deposits_report", "Reports_purchase", "Reports_quantity_alerts",
        "Reports_sales", "product_sales_report", "product_purchases_report", "Reports_suppliers",
        "Reports_customers", "Top_products", "Top_customers", "users_report", "product_report", "stock_report",
      ]);
    },
  },
  mounted() {
    document.addEventListener("click", this.onDocClick);
    // CAPTURE phase so the menu's Alt+<key> shortcut wins over any in-page shortcut
    // (e.g. Quick Sale's Alt+P focus-phone): the menu gets first and final say.
    window.addEventListener("keydown", this.onNavKey, true);   // Alt+key opens menu; ↑/↓/Enter/Esc drive it
    this.$nextTick(this.applyItemHints);   // tag each item with its shortcut chord
  },
  updated() {
    this.applyItemHints();                 // re-tag after the menu re-renders
  },
  beforeDestroy() {
    document.removeEventListener("click", this.onDocClick);
    window.removeEventListener("keydown", this.onNavKey, true);
  },
  methods: {
    // Per-company feature access: null (not loaded / super-admin) => show all. Same as Sidebar.vue.
    featureOn(key) {
      const f = this.enabledFeatures;
      return !f || f.includes(key);
    },
    has(perm) {
      return !!(this.currentUserPermissions && this.currentUserPermissions.includes(perm));
    },
    // Underline the accelerator-key letter in a label (Windows-menu style):
    // ul("Dashboard","D") -> "<u>D</u>ashboard". Underlines the first match,
    // case-insensitive. Safe v-html: inputs are our own static labels.
    ul(text, ch) {
      if (!text || !ch) return text;
      const i = text.toLowerCase().indexOf(ch.toLowerCase());
      if (i < 0) return text;
      return text.slice(0, i) + '<u class="tm-acc">' + text.charAt(i) + "</u>" + text.slice(i + 1);
    },
    hasAny(perms) {
      return !!(this.currentUserPermissions && perms.some(p => this.currentUserPermissions.includes(p)));
    },
    // Click a top item: toggle it open; opening one resets any pinned flyout.
    toggleTop(key) {
      this.openTop = this.openTop === key ? null : key;
      this.openFly = null;
    },
    // Click a ▸ parent: toggle its side flyout.
    toggleFly(key) {
      this.openFly = this.openFly === key ? null : key;
    },
    closeAll() {
      this.clearKbFocus();
      this.openTop = null;
      this.openFly = null;
      this.mobileOpen = false;   // picking a link / clicking outside also closes the mobile panel
    },

    // ----- Keyboard menu navigation (Alt+<key> opens; ↑/↓ move; Enter opens; Esc closes) -----
    menuKeyMap() {
      return { s: "sale", p: "purchase", u: "product", r: "report", g: "setting", q: "quotation" };
    },
    openMenu(menuKey) {
      this.openTop = menuKey;
      this.openFly = null;
      this.$nextTick(() => this.focusCurrentItem());
    },
    // When a menu opens, land the keyboard cursor on the item for the CURRENT page (the one with
    // router-link-active) so the highlight matches where you are — not always the first item.
    focusCurrentItem() {
      const items = this.kbItems();
      if (!items.length) { this._kbIndex = 0; return; }
      const idx = items.findIndex(a => a.classList.contains("open")); // active class (linkActiveClass)
      this.focusItem(idx >= 0 ? idx : 0);
    },
    // All currently-VISIBLE links inside the open menu (dropdown + any open flyout).
    kbItems() {
      if (!this.$el) return [];
      const root = this.$el.querySelector(".tm-top.is-open");
      if (!root) return [];
      return Array.prototype.slice.call(root.querySelectorAll(".tm-drop a, .tm-fly a"))
        .filter(a => a.offsetParent !== null);
    },
    clearKbFocus() {
      if (this.$el) this.$el.querySelectorAll("a.tm-kbd").forEach(a => a.classList.remove("tm-kbd"));
    },
    focusItem(idx) {
      const items = this.kbItems();
      this.clearKbFocus();
      if (!items.length) { this._kbIndex = 0; return; }
      const i = ((idx % items.length) + items.length) % items.length;
      this._kbIndex = i;
      items[i].classList.add("tm-kbd");
      if (items[i].scrollIntoView) items[i].scrollIntoView({ block: "nearest" });
    },
    moveFocus(dir) {
      this.focusItem((this._kbIndex || 0) + dir);
    },
    activateFocus() {
      const items = this.kbItems();
      const a = items[this._kbIndex || 0];
      if (!a) return;
      a.click();                       // leaf = navigate (+closeAll); ▸ parent = open its flyout
      this.$nextTick(() => this.focusItem(this._kbIndex || 0));  // re-sync after a flyout opens
    },
    onNavKey(e) {
      const t = e.target;
      const inField = !!(t && (t.tagName === "INPUT" || t.tagName === "TEXTAREA" || t.tagName === "SELECT" || t.isContentEditable));
      const key = (e.key || "").toLowerCase();
      // A menu is OPEN -> it owns the keyboard: arrows move, Enter opens, Esc closes — even if
      // the cursor is still in the field the menu was opened from. stopImmediatePropagation keeps
      // the page (e.g. Quick Sale's Enter = add product) from also acting on the same key.
      if (this.openTop) {
        if (key === "arrowdown") { e.preventDefault(); e.stopImmediatePropagation(); this.moveFocus(1); return; }
        if (key === "arrowup")   { e.preventDefault(); e.stopImmediatePropagation(); this.moveFocus(-1); return; }
        if (key === "enter")     { e.preventDefault(); e.stopImmediatePropagation(); this.activateFocus(); return; }
        if (key === "escape")    { e.preventDefault(); e.stopImmediatePropagation(); this.closeAll(); return; }
      }
      // Alt+<menu key> OPENS that dropdown (Ctrl+Alt handled elsewhere). Highest priority:
      // it works even while typing in a field and WINS over any in-page Alt shortcut
      // (e.g. Quick Sale Alt+P = focus phone) — the menu is given priority, as requested.
      if (e.altKey && !e.ctrlKey && !e.metaKey) {
        const mk = this.menuKeyMap()[key];
        if (mk) {
          e.preventDefault();
          e.stopImmediatePropagation();
          // Leave the field so the menu's ↑/↓/Enter keys drive the dropdown, not the input.
          if (inField && e.target && e.target.blur) e.target.blur();
          this.openMenu(mk);
        }
      }
    },
    // Build a path -> chord map from the shortcut config. Section chord for
    // top-level paths (e.g. POS -> "Ctrl+O"); child chord for sub-items
    // (e.g. Quick Sale -> "Ctrl+S Q"). Child entries override the section one.
    buildScMap() {
      const map = {};
      const ctrl = navShortcutsConfig.ctrlLabel || "Ctrl+";
      const prefix = (m) => {
        m = (m || navShortcutsConfig.defaultMod || "ctrl").toLowerCase();
        if (m === "alt") return "Alt+";
        if (m === "ctrlalt") return "Ctrl+Alt+";
        return ctrl;
      };
      // Tier-1 (top, plain Ctrl) is listed first; Tier-2 (sub-items, Ctrl+Alt) after.
      // On a shared path (e.g. All Products = Products list) the later Ctrl+Alt entry wins.
      (navShortcutsConfig.shortcuts || []).forEach(s => {
        if (s.path) map[s.path] = prefix(s.mod) + (s.key || "").toUpperCase();
      });
      // "Quick Sale" (/app/sales/sale) shares its path with the Sales top menu (Alt+S), which
      // would mislabel the dropdown item. Show its REAL open shortcut (open_quick_sale = Ctrl+Q).
      map["/app/sales/sale"] = "Ctrl+Q";
      return map;
    },
    // Tag each dropdown/flyout link with a `data-sc` attribute holding its chord,
    // so CSS prints it right-aligned. Config-driven — no per-row template edits.
    applyItemHints() {
      if (!navShortcutsConfig.enabled || !this.$el || !this.$el.querySelectorAll) return;
      const map = this._scMap || (this._scMap = this.buildScMap());
      this.$el.querySelectorAll(".tm-drop a[href], .tm-fly a[href]").forEach(a => {
        let path = (a.getAttribute("href") || "").replace(/[#?].*$/, "");
        try { if (/^https?:\/\//.test(path)) path = new URL(path).pathname; } catch (e) {}
        const chord = map[path];
        if (chord) { if (a.getAttribute("data-sc") !== chord) a.setAttribute("data-sc", chord); }
        else if (a.hasAttribute("data-sc")) a.removeAttribute("data-sc");
      });
    },
    // Clicking anywhere outside the menu closes any pinned menu.
    onDocClick(e) {
      if (this.$refs.nav && !this.$refs.nav.contains(e.target)) this.closeAll();
    },
  },
};
</script>

<style>
/* ===== Cascading horizontal menu ===== */
/* Size the menu to its content (don't grow) so the right-side cluster sits beside it
   with minimal gap; nowrap keeps every item (incl. Quotation) on ONE row. */
.tm-nav { flex: 0 1 auto; min-width: 0; }
.tm-menu, .tm-menu ul { list-style: none; margin: 0; padding: 0; }
.tm-menu { display: flex; flex-wrap: nowrap; align-items: center; gap: 8px; }
.tm-menu li { position: relative; }

/* Top-level label */
.tm-menu > .tm-top > .tm-label {
  display: inline-flex; align-items: center; gap: 6px; white-space: nowrap;
  padding: 8px 14px; border-radius: 8px; font-size: 13px; font-weight: 600;
  color: #44444f; text-decoration: none; cursor: pointer;
}
.tm-menu > .tm-top > .tm-label i { font-size: 16px; }
/* Accelerator-key underline (Windows-menu style) on the shortcut letter */
.tm-acc { text-decoration: underline; text-underline-offset: 2px; text-decoration-thickness: 1.5px; }
/* Keyboard-focused item (↑/↓ navigation) */
.tm-drop a.tm-kbd, .tm-fly a.tm-kbd { background: rgba(124,77,255,.18) !important; color: #7c4dff !important; }
.tm-menu > .tm-top > .tm-label:hover,
.tm-menu > .tm-top:hover > .tm-label,
.tm-menu > .tm-top.is-open > .tm-label { background: rgba(124,77,255,.10); color: #7c4dff; }
/* NOTE: this router uses linkActiveClass: "open" (see router.js), so the active class is "open",
   NOT the Vue default "router-link-active". Highlight Dashboard / Alerts (router-link labels). */
.tm-menu > .tm-top > .tm-label.open { background: rgba(124,77,255,.12); color: #7c4dff; font-weight: 600; }
.tm-menu > .tm-top > .tm-label.open i { color: #7c4dff; }
/* Current SECTION highlight — the top menu whose page you're on (Sales/Purchases/…). The inset
   bottom bar makes the active tab obvious even when its dropdown is closed. */
.tm-menu > .tm-top.is-active > .tm-label { background: rgba(124,77,255,.12); color: #7c4dff; font-weight: 600; box-shadow: inset 0 -3px 0 #7c4dff; }
.tm-menu > .tm-top.is-active > .tm-label i { color: #7c4dff; }
.tm-caret { width: 0; height: 0; border-left: 4px solid transparent; border-right: 4px solid transparent;
  border-top: 5px solid currentColor; opacity: .55; margin-left: 2px; }

/* First-level dropdown (drops below the bar) — shown on hover OR when pinned open */
.tm-drop {
  position: absolute; top: 100%; left: 0; min-width: 232px;
  background: #fff; border: 1px solid rgba(0,0,0,.06); border-radius: 10px;
  box-shadow: 0 8px 26px rgba(0,0,0,.14); padding: 6px 0; z-index: 1200;
  display: none;
}
.tm-menu > .tm-top:hover > .tm-drop,
.tm-menu > .tm-top.is-open > .tm-drop { display: block; }

/* Long dropdowns (e.g. Reports) scroll so the whole list stays on screen.
   Only used on dropdowns WITHOUT side flyouts — overflow would clip a flyout. */
.tm-drop.tm-scroll { max-height: calc(100vh - 92px); overflow-y: auto; }
.tm-drop.tm-scroll::-webkit-scrollbar { width: 7px; }
.tm-drop.tm-scroll::-webkit-scrollbar-thumb { background: rgba(0,0,0,.18); border-radius: 6px; }

/* Section header inside a dropdown */
.tm-head { padding: 8px 16px 4px; font-size: 11px; font-weight: 700; text-transform: uppercase;
  letter-spacing: .4px; color: #a0a4b8; }

/* Side flyout (second level) — shown on hover OR when pinned open */
.tm-fly {
  position: absolute; top: -7px; left: 100%; min-width: 220px;
  background: #fff; border: 1px solid rgba(0,0,0,.06); border-radius: 10px;
  box-shadow: 0 8px 26px rgba(0,0,0,.14); padding: 6px 0; z-index: 1300;
  display: none;
}
.tm-parent:hover > .tm-fly,
.tm-parent.is-open > .tm-fly { display: block; }

/* The LAST flyout in a dropdown (e.g. Settings → Scan Bill) sits near the viewport
   bottom, so its side submenu would overflow off-screen. Bottom-anchor it so it opens
   UPWARD from the row instead of extending down past the bottom edge. */
.tm-drop > .tm-parent:last-child > .tm-fly { top: auto; bottom: -7px; }

/* Rows inside any dropdown / flyout */
.tm-item > a, .tm-parent > a {
  display: flex; align-items: center; gap: 10px; white-space: nowrap;
  padding: 9px 16px; font-size: 13px; color: #44444f; text-decoration: none; cursor: pointer;
}
.tm-item > a i, .tm-parent > a i { font-size: 16px; color: #8a8fa3; width: 18px; text-align: center; }
/* Shortcut chord chip, right-aligned on the row (e.g. "Ctrl+S Q") */
.tm-item > a[data-sc]::after {
  content: attr(data-sc);
  margin-left: auto; padding-left: 20px;
  color: #a0a4b8; font-size: 11px; font-weight: 700; letter-spacing: .3px; white-space: nowrap;
}
.tm-item > a:hover[data-sc]::after { color: #7c4dff; }
.tm-item > a:hover, .tm-parent:hover > a, .tm-parent.is-open > a { background: rgba(124,77,255,.08); color: #7c4dff; }
.tm-item > a.open { color: #7c4dff; background: rgba(124,77,255,.12); font-weight: 600; box-shadow: inset 3px 0 0 #7c4dff; }
.tm-item > a.open i { color: #7c4dff; }
.tm-parent > a { font-weight: 600; }
.tm-arrow { margin-left: auto; width: 0; height: 0; border-top: 4px solid transparent;
  border-bottom: 4px solid transparent; border-left: 5px solid currentColor; opacity: .5; }

/* Divider above a row (separates return / accounting sections) */
.tm-sep { border-top: 1px solid #eef0f4; margin-top: 4px; padding-top: 4px; }

/* RTL: flyouts open to the left */
[dir="rtl"] .tm-fly { left: auto; right: 100%; }
[dir="rtl"] .tm-arrow { margin-left: 0; margin-right: auto; transform: scaleX(-1); }

/* ===== Responsive: keep the single-row menu from overlapping the right-side
   header cluster on smaller laptop / tablet widths. As the viewport narrows we
   progressively reclaim horizontal space — first by tightening spacing, then by
   dropping the decorative item icons (labels + carets always remain). ===== */
@media (max-width: 1600px){
  .tm-menu { gap: 5px; }
  .tm-menu > .tm-top > .tm-label { padding: 8px 10px; }
}
@media (max-width: 1500px){
  .tm-menu > .tm-top > .tm-label { gap: 4px; font-size: 12.5px; padding: 7px 8px; }
  .tm-menu > .tm-top > .tm-label i { display: none; }
}
@media (max-width: 1150px){
  .tm-menu { gap: 2px; }
  .tm-menu > .tm-top > .tm-label { padding: 7px 6px; font-size: 12px; }
}

/* ===== Collapsed (hamburger) layout for narrow screens =====
   Below 1400px the horizontal row (8 top items) + the top-bar status cluster
   (Online/Sync/Backup) can't share one line, so we hide the bar and show a ☰
   button that opens the whole menu as a vertical dropdown panel. This matters
   for the DESKTOP .exe, which runs at ~1280px effective width under Windows
   display scaling — at the old 1200px threshold the menu overlapped the
   connectivity badge. Submenus expand inline (accordion) on click. ===== */
.tm-burger { display: none; }

@media (max-width: 1400px){
  /* Hide the theme's old (non-functional) sidebar toggle; use our burger instead. */
  .main-header .menu-toggle { display: none !important; }

  .tm-burger {
    display: inline-flex; flex-direction: column; justify-content: center; gap: 4px;
    width: 44px; height: 40px; padding: 9px 10px; margin: 0 4px;
    border: 1px solid #e2e4ee; border-radius: 9px; background: #fff; cursor: pointer;
  }
  .tm-burger span { display: block; height: 2px; border-radius: 2px; background: #44444f; transition: .2s; }
  .tm-nav.tm-mobile-open .tm-burger { border-color: #7c4dff; }
  .tm-nav.tm-mobile-open .tm-burger span { background: #7c4dff; }

  /* Menu becomes a dropdown panel anchored under the header; hidden until opened. */
  .tm-menu {
    display: none; position: absolute; top: 100%; left: 8px;
    flex-direction: column; align-items: stretch; gap: 0;
    width: 290px; max-width: calc(100vw - 16px);
    max-height: calc(100vh - 78px); overflow-y: auto;
    background: #fff; border: 1px solid rgba(0,0,0,.08);
    border-radius: 0 0 12px 12px; box-shadow: 0 12px 34px rgba(0,0,0,.18);
    padding: 6px; z-index: 1400;
  }
  .tm-nav.tm-mobile-open .tm-menu { display: flex; }

  /* Top-level rows: full width, icons restored inside the panel. */
  .tm-menu > .tm-top { width: 100%; }
  .tm-menu > .tm-top > .tm-label { width: 100%; padding: 11px 12px; font-size: 14px; gap: 10px; }
  .tm-menu > .tm-top > .tm-label i { display: inline-block; font-size: 17px; }
  .tm-caret { margin-left: auto; }

  /* Submenus render INLINE (push the list down) — never as floating overlays —
     and open on click only (disable hover-open on touch). */
  .tm-drop, .tm-fly {
    position: static; display: none; min-width: 0; padding: 0 0 4px;
    border: 0; border-radius: 0; box-shadow: none;
  }
  .tm-menu > .tm-top:hover > .tm-drop,
  .tm-parent:hover > .tm-fly { display: none; }
  .tm-menu > .tm-top.is-open > .tm-drop,
  .tm-parent.is-open > .tm-fly { display: block; }
  .tm-drop.tm-scroll { max-height: none; overflow: visible; }

  /* Indent nested rows so the hierarchy reads clearly. */
  .tm-item > a, .tm-parent > a { padding: 10px 12px 10px 38px; }
  .tm-fly .tm-item > a { padding-left: 52px; }
  .tm-item > a[data-sc]::after { display: none; }   /* hide keyboard-chord chips on mobile */
}
</style>
