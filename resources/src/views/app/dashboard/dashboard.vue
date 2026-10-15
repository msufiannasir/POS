<template>
  <!-- ============ Body content start ============= -->
  <div class="main-content">
    <div v-if="loading" class="loading_page spinner spinner-primary mr-3"></div>
    <div v-else-if="!loading && currentUserPermissions && currentUserPermissions.includes('dashboard')">
      <div v-if="offlineSnapshot" class="alert alert-warning py-2 mb-3" style="border-radius:10px;">
        <i class="i-Wifi-Warning"></i> Offline — showing the dashboard as of your last online sync. Figures update when you reconnect.
      </div>
      <div v-if="dashboardError" class="alert alert-danger py-2 mb-3" style="border-radius:10px;">
        <i class="i-Danger"></i> Couldn't load the latest dashboard data (server error). Showing the last available figures. Please retry shortly.
      </div>
      <!-- Page header + filters (single line) -->
      <div class="dash-header">
        <h1 class="dash-title">{{$t('Dashboard')}}</h1>
        <div class="dash-filters">
          <div class="dash-filter-item">
            <v-select
              @input="Selected_Warehouse"
              v-model="warehouse_id"
              :reduce="label => label.value"
              :placeholder="$t('Filter_by_warehouse')"
              :options="warehouses.map(warehouses => ({label: warehouses.name, value: warehouses.id}))"
            />
          </div>
          <div class="dash-filter-item">
            <date-range-picker
          v-model="dateRange" 
          :startDate="startDate" 
          :endDate="endDate" 
           @update="Submit_filter_dateRange"
          :locale-data="locale" > 

          <template v-slot:input="picker" style="min-width: 350px;">
              {{ picker.startDate.toJSON().slice(0, 10)}} - {{ picker.endDate.toJSON().slice(0, 10)}}
          </template>        
        </date-range-picker>
          </div>
        </div>
      </div>

      <!-- Summary cards -->
      <b-row class="dash-stats">
        <b-col xl="3" lg="6" md="6" sm="6" cols="12">
          <router-link to="/app/sales/list" class="stat-card stat-sales">
            <span class="stat-icon"><i class="i-Full-Cart"></i></span>
            <span class="stat-body">
              <span class="stat-label">{{$t('Sales')}}</span>
              <span class="stat-value">{{currentUser.currency}} {{report_today.today_sales?report_today.today_sales:0}}</span>
            </span>
          </router-link>
        </b-col>

        <b-col xl="3" lg="6" md="6" sm="6" cols="12">
          <router-link to="/app/purchases/list" class="stat-card stat-purchases">
            <span class="stat-icon"><i class="i-Add-Cart"></i></span>
            <span class="stat-body">
              <span class="stat-label">{{$t('Purchases')}}</span>
              <span class="stat-value">{{currentUser.currency}} {{report_today.today_purchases?report_today.today_purchases:0}}</span>
            </span>
          </router-link>
        </b-col>

        <b-col xl="3" lg="6" md="6" sm="6" cols="12">
          <router-link to="/app/sale_return/list" class="stat-card stat-sreturn">
            <span class="stat-icon"><i class="i-Right-4"></i></span>
            <span class="stat-body">
              <span class="stat-label">{{$t('SalesReturn')}}</span>
              <span class="stat-value">{{currentUser.currency}} {{report_today.return_sales?report_today.return_sales:0}}</span>
            </span>
          </router-link>
        </b-col>

        <b-col xl="3" lg="6" md="6" sm="6" cols="12">
          <router-link to="/app/purchase_return/list" class="stat-card stat-preturn">
            <span class="stat-icon"><i class="i-Left-4"></i></span>
            <span class="stat-body">
              <span class="stat-label">{{$t('PurchasesReturn')}}</span>
              <span class="stat-value">{{currentUser.currency}} {{report_today.return_purchases?report_today.return_purchases:0}}</span>
            </span>
          </router-link>
        </b-col>
      </b-row>

      <b-row>
        <b-col lg="8" md="12" sm="12">
          <b-card class="mb-30">
            <h4 class="card-title m-0">{{$t('This_Week_Sales_Purchases')}}</h4>
            <div class="chart-wrapper">
              <div v-once class="typo__p text-right" v-if="loading">
                <div class="spinner sm spinner-primary mt-3"></div>
              </div>
              <v-chart v-if="!loading" :options="echartSales" :autoresize="true"></v-chart>
            </div>
          </b-card>
        </b-col>
        <b-col col lg="4" md="12" sm="12">
          <b-card class="mb-30">
            <h4 class="card-title m-0">{{$t('Top_Selling_Products')}} ({{new Date().getFullYear()}})</h4>
            <div class="chart-wrapper">
              <div v-once class="typo__p text-right" v-if="loading">
                <div class="spinner sm spinner-primary mt-3"></div>
              </div>
              <v-chart v-if="!loading" :options="echartProduct" :autoresize="true"></v-chart>
            </div>
          </b-card>
        </b-col>
      </b-row>

      <b-row>
        <!-- Stock Alert -->
        <div class="col-md-8">
          <div class="card mb-30">
            <div class="card-body p-2">
              <h5 class="card-title border-bottom p-3 mb-2">{{$t('StockAlert')}}</h5>

              <vue-good-table
                :columns="columns_stock"
                styleClass="order-table vgt-table mb-3"
                row-style-class="text-left"
                :rows="stock_alerts"
              >
                <template slot="table-row" slot-scope="props">
                  <div v-if="props.column.field == 'stock_alert'">
                    <span class="badge badge-outline-danger">{{props.row.stock_alert}}</span>
                  </div>
                </template>
              </vue-good-table>
            </div>
          </div>
        </div>

        <div class="col-md-4">
          <div class="card mb-30">
            <div class="card-body p-3">
              <h5
                class="card-title border-bottom p-3 mb-2"
              >{{$t('Top_Selling_Products')}} ({{CurrentMonth}})</h5>

              <vue-good-table
                :columns="columns_products"
                styleClass="order-table vgt-table"
                row-style-class="text-left"
                :rows="products"
              >
                <template slot="table-row" slot-scope="props">
                  <div v-if="props.column.field == 'total'">
                    <span>{{currentUser.currency}} {{formatNumber(props.row.total ,2)}}</span>
                  </div>
                </template>
              </vue-good-table>
            </div>
          </div>
        </div>
      </b-row>

      <b-row>
        <b-col lg="8" md="12" sm="12">
          <b-card class="mb-30">
            <h4 class="card-title m-0">{{$t('Payment_Sent_Received')}}</h4>
            <div class="chart-wrapper">
              <v-chart :options="echartPayment" :autoresize="true"></v-chart>
            </div>
          </b-card>
        </b-col>
        <b-col col lg="4" md="12" sm="12">
          <b-card class="mb-30">
            <h4 class="card-title m-0">{{$t('TopCustomers')}} ({{CurrentMonth}})</h4>
            <div class="chart-wrapper">
              <v-chart :options="echartCustomer" :autoresize="true"></v-chart>
            </div>
          </b-card>
        </b-col>
      </b-row>

      <!-- Last Sales -->
      <b-row>
        <div class="col-md-12">
          <div class="card mb-30">
            <div class="card-body p-0">
              <h5 class="card-title border-bottom p-3 mb-2">{{$t('Recent_Sales')}}</h5>

              <vue-good-table
                v-if="!loading"
                :columns="columns_sales"
                styleClass="order-table vgt-table"
                row-style-class="text-left"
                :rows="sales"
              >
                <template slot="table-row" slot-scope="props">
                  <div v-if="props.column.field == 'statut'">
                    <span
                      v-if="props.row.statut == 'completed'"
                      class="badge badge-outline-success"
                    >{{$t('complete')}}</span>
                    <span
                      v-else-if="props.row.statut == 'pending'"
                      class="badge badge-outline-info"
                    >{{$t('Pending')}}</span>
                    <span v-else class="badge badge-outline-warning">{{$t('Ordered')}}</span>
                  </div>

                  <div v-else-if="props.column.field == 'payment_status'">
                    <span
                      v-if="props.row.payment_status == 'paid'"
                      class="badge badge-outline-success"
                    >{{$t('Paid')}}</span>
                    <span
                      v-else-if="props.row.payment_status == 'partial'"
                      class="badge badge-outline-primary"
                    >{{$t('partial')}}</span>
                    <span v-else class="badge badge-outline-warning">{{$t('Unpaid')}}</span>
                  </div>
                </template>
              </vue-good-table>
            </div>
          </div>
        </div>
      </b-row>
    </div>

    <div v-else>
      <h4>{{$t('Welcome_to_your_Dashboard')}}</h4>
    </div>

  </div>
  
  <!-- ============ Body content End ============= -->
</template>
<script>
import { mapGetters } from "vuex";
import offlineDb from "../../../offline/offlineDb";

import ECharts from "vue-echarts/components/ECharts.vue";
import DateRangePicker from 'vue2-daterange-picker'
//you need to import the CSS manually
import 'vue2-daterange-picker/dist/vue2-daterange-picker.css'
import moment from 'moment'

// import ECharts modules manually to reduce bundle size
import "echarts/lib/chart/pie";
import "echarts/lib/chart/bar";
import "echarts/lib/chart/line";
import "echarts/lib/component/tooltip";
import "echarts/lib/component/legend";

export default {
  components: {
    "v-chart": ECharts,
    "date-range-picker" :DateRangePicker,
  },
  metaInfo: {
    // if no subcomponents specify a metaInfo.title, this title will be used
    title: "Dashboard"
  },
  data() {
    return {
      startDate: "", 
     endDate: "", 
     dateRange: { 
       startDate: "", 
       endDate: "" 
     }, 
      locale:{ 
          //separator between the two ranges apply
          Label: "Apply", 
          cancelLabel: "Cancel", 
          weekLabel: "W", 
          customRangeLabel: "Custom Range", 
          daysOfWeek: moment.weekdaysMin(), 
          //array of days - see moment documenations for details 
          monthNames: moment.monthsShort(), //array of month names - see moment documenations for details 
          firstDay: 1 //ISO first day of week - see moment documenations for details
        },
        today_mode: true,
      to: "",
      from: "",
      sales: [],
      warehouses: [],
       warehouse_id: "",
      stock_alerts: [],
      report_today: {
        revenue: 0,
        today_purchases: 0,
        today_sales: 0,
        return_sales: 0,
        return_purchases: 0
      },
      products: [],
      CurrentMonth: "",
      offlineSnapshot: false,   // true when showing the cached dashboard because we are genuinely OFFLINE
      dashboardError: false,    // true when ONLINE but the dashboard request failed (e.g. server 500)
      loading: true,
      echartSales: {},
      echartProduct: {},
      echartCustomer: {},
      echartPayment: {}
    };
  },
  computed: {
    ...mapGetters(["currentUserPermissions", "currentUser"]),
    columns_sales() {
      return [
        {
          label: this.$t("Reference"),
          field: "Ref",
          tdClass: "gull-border-none text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("Customer"),
          field: "client_name",
          tdClass: "gull-border-none text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("warehouse"),
          field: "warehouse_name",
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("Status"),
          field: "statut",
          html: true,
          tdClass: "gull-border-none text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("Total"),
          field: "GrandTotal",
          type: "decimal",
          tdClass: "gull-border-none text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("Paid"),
          field: "paid_amount",
          type: "decimal",
          tdClass: "gull-border-none text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("Due"),
          field: "due",
          type: "decimal",
          tdClass: "gull-border-none text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("PaymentStatus"),
          field: "payment_status",
          html: true,
          sortable: false,
          tdClass: "text-left gull-border-none",
          thClass: "text-left"
        }
      ];
    },
    columns_stock() {
      return [
        {
          label: this.$t("ProductCode"),
          field: "code",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("ProductName"),
          field: "name",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("warehouse"),
          field: "warehouse",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("Quantity"),
          field: "quantity",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("AlertQuantity"),
          field: "stock_alert",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        }
      ];
    },
    columns_products() {
      return [
        {
          label: this.$t("ProductName"),
          field: "name",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("TotalSales"),
          field: "total_sales",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("TotalAmount"),
          field: "total",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        }
      ];
    }
  },
  methods: {

     //----------------------------- Submit Date Picker -------------------\\
     Submit_filter_dateRange() {
      var self = this;
      self.startDate =  self.dateRange.startDate.toJSON().slice(0, 10);
      self.endDate = self.dateRange.endDate.toJSON().slice(0, 10);
      self.all_dashboard_data();
    },

    get_data_loaded() {
      var self = this;
      if (self.today_mode) {
        let today = new Date();

        // Build YYYY-MM-DD strings from LOCAL date parts (not toISOString, which is UTC
        // and can shift the day near midnight in Asia/Karachi).
        let pad = (n) => String(n).padStart(2, '0');
        let todayStr = `${today.getFullYear()}-${pad(today.getMonth() + 1)}-${pad(today.getDate())}`;

        // Default the dashboard range to month-to-date (1st of the current month
        // through today) so the summary cards show recent figures instead of only
        // "today", which is empty on days with no sales.
        let firstOfMonth = `${today.getFullYear()}-${pad(today.getMonth() + 1)}-01`;

        self.startDate = firstOfMonth;
        self.endDate = todayStr;

        self.dateRange.startDate = firstOfMonth;
        self.dateRange.endDate = todayStr;
      }
    },


     //---------------------- Event Select Warehouse ------------------------------\\
    Selected_Warehouse(value) {
      if (value === null) {
        this.warehouse_id = "";
      }
      this.all_dashboard_data();
    },

    //---------------------------------- Report Dashboard With Echart
    all_dashboard_data() {
      this.get_data_loaded();
      axios
        .get(
          "/dashboard_data?warehouse_id=" + this.warehouse_id+"&to=" +this.endDate +"&from=" +this.startDate)
        .then(response => {
          // Cache the whole dashboard payload so it can be MIRRORED offline (same widgets).
          offlineDb.put("refdata", { key: "dashboard_data", data: response.data }).catch(function () {});
          this.offlineSnapshot = false;
          this.dashboardError = false;
          this.renderDashboard(response.data);
        })
        .catch(() => {
          // The request failed. Distinguish TWO very different cases so we never mislabel a
          // server error as "offline":
          //   • genuinely OFFLINE  -> show the cached snapshot with the amber "offline" banner.
          //   • ONLINE but the request failed (e.g. a 500) -> show a red error banner, still
          //     rendering the last cached figures so the page isn't blank.
          var self = this;
          var reallyOffline = self.$store.getters["offline/isOnline"] === false;
          offlineDb.get("refdata", "dashboard_data").then(function (r) {
            if (reallyOffline) {
              self.dashboardError = false;
              if (r && r.data) { self.offlineSnapshot = true; self.renderDashboard(r.data); }
              else {
                self.loading = false; self.today_mode = false;
                self.$router.push("/app/offline/dashboard").catch(function () {});
              }
            } else {
              // Online → this is a real server-side failure, NOT an offline condition.
              self.offlineSnapshot = false;
              self.dashboardError = true;
              self.loading = false;
              if (r && r.data) self.renderDashboard(r.data);
            }
          }).catch(function () { self.loading = false; });
        });
    },
    // Render the dashboard from a data object — the live response OR the cached offline snapshot.
    renderDashboard(responseData) {
          this.today_mode = false;

          this.report_today = responseData.report_dashboard.original.report;
          this.warehouses = responseData.warehouses;
          this.stock_alerts =
            responseData.report_dashboard.original.stock_alert;
          this.products = responseData.report_dashboard.original.products;
          this.sales = responseData.report_dashboard.original.last_sales;
          var dark_heading = "#c2c6dc";

          this.echartCustomer = {
            color: ["#6D28D9", "#8B5CF6", "#A78BFA", "#C4B5FD", "#7C3AED"],
            tooltip: {
              show: true,
              backgroundColor: "rgba(0, 0, 0, .8)"
            },

            formatter: function(params) {
              return `${params.name}: (${params.data.value} sales) (${
                params.percent
              }%)`;
            },

            series: [
              {
                name: "Top Customers",
                type: "pie",
                radius: "50%",
                center: "50%",

                data: responseData.customers.original,
                itemStyle: {
                  emphasis: {
                    shadowBlur: 10,
                    shadowOffsetX: 0,
                    shadowColor: "rgba(0, 0, 0, 0.5)"
                  }
                }
              }
            ]
          };
          this.echartPayment = {
            tooltip: {
              trigger: "axis"
            },
            legend: {
              data: ["Payment sent", "Payment received"]
            },
            grid: {
              left: "3%",
              right: "4%",
              bottom: "3%",
              containLabel: true
            },
            toolbox: {
              feature: {
                saveAsImage: {}
              }
            },
            xAxis: {
              type: "category",
              boundaryGap: false,
              data: responseData.payments.original.days
            },
            yAxis: {
              type: "value"
            },
            series: [
              {
                name: "Payment sent",
                type: "line",
                data: responseData.payments.original.payment_sent
              },
              {
                name: "Payment received",
                type: "line",
                data: responseData.payments.original.payment_received
              }
            ]
          };
          this.echartProduct = {
            color: ["#6D28D9", "#8B5CF6", "#A78BFA", "#C4B5FD", "#7C3AED"],
            tooltip: {
              show: true,
              backgroundColor: "rgba(0, 0, 0, .8)"
            },
            formatter: function(params) {
              return `${params.name}: (${params.value}sales)`;
            },
            series: [
              {
                name: "Top Selling Products",
                type: "pie",
                radius: "50%",
                center: "50%",

                data: responseData.product_report.original,
                itemStyle: {
                  emphasis: {
                    shadowBlur: 10,
                    shadowOffsetX: 0,
                    shadowColor: "rgba(0, 0, 0, 0.5)"
                  }
                }
              }
            ]
          };
          this.echartSales = {
            legend: {
              borderRadius: 0,
              orient: "horizontal",
              x: "right",
              data: ["Sales", "Purchases"]
            },
            grid: {
              left: "8px",
              right: "8px",
              bottom: "0",
              containLabel: true
            },
            tooltip: {
              show: true,

              backgroundColor: "rgba(0, 0, 0, .8)"
            },

            xAxis: [
              {
                type: "category",
                data: responseData.sales.original.days,
                axisTick: {
                  alignWithLabel: true
                },
                splitLine: {
                  show: false
                },
                axisLabel: {
                  color: dark_heading,
                  interval: 0,
                  rotate: 30
                },
                axisLine: {
                  show: true,
                  color: dark_heading,

                  lineStyle: {
                    color: dark_heading
                  }
                }
              }
            ],
            yAxis: [
              {
                type: "value",

                axisLabel: {
                  color: dark_heading
                  // formatter: "${value}"
                },
                axisLine: {
                  show: false,
                  color: dark_heading,

                  lineStyle: {
                    color: dark_heading
                  }
                },
                min: 0,
                splitLine: {
                  show: true,
                  interval: "auto"
                }
              }
            ],

            series: [
              {
                name: "Sales",
                data: responseData.sales.original.data,
                label: { show: false, color: "#8B5CF6" },
                type: "bar",
                color: "#A78BFA",
                smooth: true,
                itemStyle: {
                  emphasis: {
                    shadowBlur: 10,
                    shadowOffsetX: 0,
                    shadowOffsetY: -2,
                    shadowColor: "rgba(0, 0, 0, 0.3)"
                  }
                }
              },
              {
                name: "Purchases",
                data: responseData.purchases.original.data,

                label: { show: false, color: "#0168c1" },
                type: "bar",
                barGap: 0,
                color: "#DDD6FE",
                smooth: true,
                itemStyle: {
                  emphasis: {
                    shadowBlur: 10,
                    shadowOffsetX: 0,
                    shadowOffsetY: -2,
                    shadowColor: "rgba(0, 0, 0, 0.3)"
                  }
                }
              }
            ]
          };
          this.loading = false;
    },

    //------------------------------Get Month -------------------------\\
    GetMonth() {
      var months = [
        "January",
        "February",
        "March",
        "April",
        "May",
        "June",
        "July",
        "August",
        "September",
        "October",
        "November",
        "December"
      ];
      var now = new Date();
      this.CurrentMonth = months[now.getMonth()];
    },

    //------------------------------Formetted Numbers -------------------------\\
    formatNumber(number, dec) {
      const value = (typeof number === "string"
        ? number
        : number.toString()
      ).split(".");
      if (dec <= 0) return value[0];
      let formated = value[1] || "";
      if (formated.length > dec)
        return `${value[0]}.${formated.substr(0, dec)}`;
      while (formated.length < dec) formated += "0";
      return `${value[0]}.${formated}`;
    }
  },
  async mounted() {
    await this.all_dashboard_data();
    this.GetMonth();
  }
};
</script>

<style scoped>
/* ---------- Page header + filters (single line, no wasted band) ---------- */
.dash-header {
  display: flex; align-items: center; justify-content: space-between;
  flex-wrap: wrap; gap: 12px 16px; margin-bottom: 16px;
}
.dash-title { font-size: 20px; font-weight: 800; color: #1f2937; margin: 0; letter-spacing: .2px; white-space: nowrap; }
.dash-filters { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.dash-filter-item { width: 220px; max-width: 48vw; }
.dash-filter-item ::v-deep .v-select,
.dash-filter-item ::v-deep .vue-daterange-picker { width: 100%; }
.dash-filter-item ::v-deep .reportrange-text {
  width: 100%; border: 1px solid #e2e4ee; border-radius: 8px; padding: 8px 12px; background: #fff; min-height: 38px;
}

/* ---------- Tighter spacing on this page only ---------- */
::v-deep .mb-30 { margin-bottom: 16px !important; }
.dash-stats { margin-bottom: 2px; }
.dash-stats > [class*="col-"] { margin-bottom: 16px; }

/* ---------- Summary cards (compact, professional) ---------- */
.stat-card {
  display: flex; align-items: center; gap: 14px; height: 100%;
  background: #fff; border: 1px solid #eef0f5; border-radius: 14px;
  padding: 15px 18px; box-shadow: 0 1px 2px rgba(16,24,40,.05);
  transition: box-shadow .15s, transform .15s; text-decoration: none;
}
.stat-card:hover { box-shadow: 0 8px 20px rgba(16,24,40,.09); transform: translateY(-2px); }
.stat-icon {
  width: 50px; height: 50px; border-radius: 13px; flex-shrink: 0;
  display: flex; align-items: center; justify-content: center; font-size: 23px;
}
.stat-body { display: flex; flex-direction: column; min-width: 0; }
.stat-label { font-size: 11.5px; font-weight: 700; letter-spacing: .5px; text-transform: uppercase; color: #8a90a2; margin-bottom: 2px; }
.stat-value { font-size: 20px; font-weight: 800; color: #111827; line-height: 1.2; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.stat-sales    .stat-icon { background: #e8f8f0; color: #12a05f; }
.stat-purchases .stat-icon { background: #eaf1ff; color: #3b6fe0; }
.stat-sreturn  .stat-icon { background: #fff4e3; color: #ef8f12; }
.stat-preturn  .stat-icon { background: #fdeaea; color: #e04b4b; }

/* ---------- Cards (charts + tables) ---------- */
::v-deep .card { border: 1px solid #eef0f5; border-radius: 14px; box-shadow: 0 1px 2px rgba(16,24,40,.05); }
::v-deep .card .card-title { font-size: 15px; font-weight: 700; color: #1f2937; }
::v-deep .card-body { padding: 16px 18px; }

/* ---------- Charts: compact, consistent height ---------- */
::v-deep .chart-wrapper { height: 300px; }
::v-deep .chart-wrapper .echarts,
::v-deep .chart-wrapper > div:not(.typo__p) { width: 100% !important; height: 100% !important; }

/* ---------- Tables inside cards: tighter rows ---------- */
::v-deep .vgt-table td, ::v-deep .vgt-table th { padding: 9px 12px; font-size: 13px; }
::v-deep .vgt-table th { background: #fafbfe; color: #6b7280; font-weight: 700; }
</style>