import Vue from "vue";
import store from "./store";
import { i18n } from "./plugins/i18n";
import authenticate from "./auth/authenticate";
import IsConnected from "./auth/IsConnected";
import NProgress from "nprogress";
import Router from "vue-router";
Vue.use(Router);






// create new router

const baseRoutes = [
    {
        path: "/",
        component: () => import("./views/app"),
        redirect: "/app/sales/sale",   // default landing = Quick Sale (was /app/dashboard)
        name: 'app',

        children: [
            {
                path: "/app/dashboard",
                name: "dashboard",
                component: () =>
                    import(
                        /* webpackChunkName: "dashboard" */ "./views/app/dashboard/dashboard"
                    )

                },

            // Daily Alerts (plane1)
            {
                path: "/app/daily_alerts",
                name: "daily_alerts",
                component: () =>
                    import(
                        /* webpackChunkName: "daily_alerts" */ "./views/app/pages/alerts/daily_alerts"
                    )
            },

            // Cash Register (plane1)
            {
                path: "/app/cash_register",
                name: "cash_register",
                component: () =>
                    import(
                        /* webpackChunkName: "cash_register" */ "./views/app/pages/alerts/cash_register"
                    )
            },

            // Connect a phone scanner (mobile companion — plan Phase 3.2)
            {
                path: "/app/connect_phone",
                name: "connect_phone",
                component: () =>
                    import(
                        /* webpackChunkName: "connect_phone" */ "./views/app/pages/connect_phone"
                    )
            },

            // Mobile Activity monitor (Settings → Mobile Activity; gated by mobile_monitor)
            {
                path: "/app/settings/mobile_activity",
                name: "mobile_activity",
                component: () =>
                    import(
                        /* webpackChunkName: "mobile_activity" */ "./views/app/pages/settings/mobile_activity"
                    )
            },

            // Customer QR price-check panel (Settings → Customer QR; gated by customer_pricecheck)
            {
                path: "/app/settings/customer_qr",
                name: "customer_qr",
                component: () =>
                    import(
                        /* webpackChunkName: "customer_qr" */ "./views/app/pages/settings/customer_qr"
                    )
            },

            // Customer Scans monitor (Settings → Customer Scans; gated by customer_pricecheck)
            {
                path: "/app/settings/customer_scans",
                name: "customer_scans",
                component: () =>
                    import(
                        /* webpackChunkName: "customer_scans" */ "./views/app/pages/settings/customer_scans"
                    )
            },

            // Activity Log (plane1)
            {
                path: "/app/activity_log",
                name: "activity_log",
                component: () =>
                    import(
                        /* webpackChunkName: "activity_log" */ "./views/app/pages/alerts/activity_log"
                    )
            },

            // Shop Audit — saved periodic shop health check
            {
                path: "/app/shop_audit",
                name: "shop_audit",
                component: () =>
                    import(
                        /* webpackChunkName: "shop_audit" */ "./views/app/pages/reports/shop_audit"
                    )
            },

            // Mobile Sale — phone "Sell here" sales awaiting cashier approval
            {
                path: "/app/mobile_sales",
                name: "mobile_sales",
                component: () =>
                    import(
                        /* webpackChunkName: "mobile_sales" */ "./views/app/pages/sales/mobile_sales"
                    )
            },

            // Stock Card — per-product in/out ledger with running balance
            {
                path: "/app/stock_card",
                name: "stock_card",
                component: () =>
                    import(
                        /* webpackChunkName: "stock_card" */ "./views/app/pages/reports/stock_card"
                    )
            },

            // Reorder Suggestions (plane1)
            {
                path: "/app/reorder_suggestions",
                name: "reorder_suggestions",
                component: () =>
                    import(
                        /* webpackChunkName: "reorder_suggestions" */ "./views/app/pages/alerts/reorder_suggestions"
                    )
            },

            // Physical Count / Stock mismatch (plane1)
            {
                path: "/app/stock_count",
                name: "stock_count_entry",
                component: () =>
                    import(
                        /* webpackChunkName: "stock_count_entry" */ "./views/app/pages/alerts/stock_count"
                    )
            },

            // Owner Feature Access (module on/off for the shop)
            {
                path: "/app/settings/feature_access",
                name: "feature_access",
                component: () =>
                    import(
                        /* webpackChunkName: "feature_access" */ "./views/app/pages/settings/feature_access"
                    )
            },

            // My Plan (shop sees current + other plans, requests a change)
            {
                path: "/app/settings/my_plan",
                name: "my_plan",
                component: () =>
                    import(
                        /* webpackChunkName: "my_plan" */ "./views/app/pages/settings/my_plan"
                    )
            },
               
            //Products
            {
                path: "/app/products",
                component: () =>
                    import(
                        /* webpackChunkName: "products" */ "./views/app/pages/products"
                    ),
                redirect: "app/products/list",
                children: [
                    {
                        name: "index_products",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_products" */ "./views/app/pages/products/index_products"
                            )
                    },
                    {
                        // Recycle bin — deleted products (last 30 days) + restore
                        name: "deleted_products",
                        path: "deleted",
                        component: () =>
                            import(
                                /* webpackChunkName: "deleted_products" */ "./views/app/pages/products/deleted_products"
                            )
                    },
                    {
                        path: "store",
                        name: "store_product",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_product" */ "./views/app/pages/products/Add_product"
                            )
                    },
                    {
                        // Excel-like grid: add many products at once (type or paste from Excel).
                        path: "grid",
                        name: "products_grid",
                        component: () =>
                            import(
                                /* webpackChunkName: "products_grid" */ "./views/app/pages/products/products_grid"
                            )
                    },
                    {
                        // Bulk price update from an uploaded Code→Price file.
                        path: "update-prices",
                        name: "update_prices",
                        component: () =>
                            import(
                                /* webpackChunkName: "update_prices" */ "./views/app/pages/products/update_prices"
                            )
                    },
                    {
                        path: "edit/:id",
                        name: "edit_product",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_product" */ "./views/app/pages/products/Edit_product"
                            )
                    },
                    {
                        path: "detail/:id",
                        name: "detail_product",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_product" */ "./views/app/pages/products/Detail_Product"
                            )
                    },
                    {
                        path: "barcode",
                        name: "barcode",
                        component: () =>
                            import(
                                /* webpackChunkName: "barcode" */ "./views/app/pages/products/barcode"
                            )
                    },

                    {
                        path: "count_stock",
                        name: "count_stock",
                        component: () =>
                            import(
                                /* webpackChunkName: "count_stock" */ "./views/app/pages/products/count_stock"
                            )
                    },
                     // categories
                     {
                        name: "categories",
                        path: "Categories",
                        component: () =>
                            import(
                                /* webpackChunkName: "Categories" */ "./views/app/pages/products/categorie"
                            )
                    },

                    // brands
                    {
                        name: "brands",
                        path: "Brands",
                        component: () =>
                            import(
                                /* webpackChunkName: "Brands" */ "./views/app/pages/products/brands"
                            )
                    },

                    // units
                    {
                        name: "units",
                        path: "Units",
                        component: () =>
                            import(
                                /* webpackChunkName: "units" */ "./views/app/pages/products/units"
                            )
                    },
                ]
            },

            //Adjustement
            {
                path: "/app/adjustments",
                component: () =>
                    import(
                        /* webpackChunkName: "adjustments" */ "./views/app/pages/adjustment"
                    ),
                redirect: "/app/adjustments/list",
                children: [
                    {
                        name: "index_adjustment",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_adjustment" */
                                "./views/app/pages/adjustment/index_Adjustment"
                            )
                    },
                    {
                        name: "store_adjustment",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_adjustment" */
                                "./views/app/pages/adjustment/Create_Adjustment"
                            )
                    },
                    {
                        name: "edit_adjustment",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_adjustment" */
                                "./views/app/pages/adjustment/Edit_Adjustment"
                            )
                    }
                ]
            },

            //Transfer
            {
                path: "/app/transfers",
                component: () =>
                    import(
                        /* webpackChunkName: "transfers" */ "./views/app/pages/transfers"
                    ),
                redirect: "/app/transfers/list",
                children: [
                    {
                        name: "index_transfer",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_transfer" */ "./views/app/pages/transfers/index_transfer"
                            )
                    },
                    {
                        name: "store_transfer",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_transfer" */
                                "./views/app/pages/transfers/create_transfer"
                            )
                    },
                    {
                        name: "edit_transfer",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_transfer" */ "./views/app/pages/transfers/edit_transfer"
                            )
                    }
                ]
            },

             // accounts
             {
                name: "accounts",
                path: "/app/accounts",
                component: () =>
                    import(
                        /* webpackChunkName: "accounts" */ "./views/app/pages/accounts/account_list"
                    )
            },

             //Projects
             {
                path: "/app/projects",
                component: () =>
                    import(
                        /* webpackChunkName: "projects" */ "./views/app/pages/projects"
                    ),
                redirect: "/app/projects/list",
                children: [
                    {
                        name: "index_project",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_project" */
                                "./views/app/pages/projects/index_project"
                            )
                    },
                    {
                        name: "store_project",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_project" */
                                "./views/app/pages/projects/store_project"
                            )
                    },
                    {
                        name: "edit_project",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_project" */
                                "./views/app/pages/projects/Edit_project"
                            )
                    },

                ]
            },

             //Tasks
             {
                path: "/app/tasks",
                component: () =>
                    import(
                        /* webpackChunkName: "tasks" */ "./views/app/pages/tasks"
                    ),
                redirect: "/app/tasks/list",
                children: [
                    {
                        name: "index_task",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_task" */
                                "./views/app/pages/tasks/index_task"
                            )
                    },
                    {
                        name: "store_task",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_task" */
                                "./views/app/pages/tasks/store_task"
                            )
                    },
                    {
                        name: "edit_task",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_task" */
                                "./views/app/pages/tasks/Edit_task"
                            )
                    },

                ]
            },


             // transfer_money
             {
                name: "transfer_money",
                path: "/app/transfer_money",
                component: () =>
                    import(
                        /* webpackChunkName: "transfer_money" */ "./views/app/pages/accounts/transfer_money"
                    )
            },

          

            //expenses
            {
                path: "/app/expenses",
                component: () =>
                    import(
                        /* webpackChunkName: "expenses" */ "./views/app/pages/expense"
                    ),
                redirect: "/app/expenses/list",
                children: [
                    {
                        name: "index_expense",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_expense" */ "./views/app/pages/expense/index_expense"
                            )
                    },
                    {
                        name: "store_expense",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_expense" */ "./views/app/pages/expense/create_expense"
                            )
                    },
                    {
                        name: "edit_expense",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_expense" */ "./views/app/pages/expense/edit_expense"
                            )
                    },
                    {
                        name: "expense_category",
                        path: "category",
                        component: () =>
                            import(
                                /* webpackChunkName: "expense_category" */ "./views/app/pages/expense/category_expense"
                            )
                    },

                ]
            },

            //deposits
            {
                path: "/app/deposits",
                component: () =>
                    import(
                        /* webpackChunkName: "deposits" */ "./views/app/pages/deposits"
                    ),
                redirect: "/app/deposits/list",
                children: [

                    {
                        name: "index_deposit",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_deposit" */ "./views/app/pages/deposits/index_deposit"
                            )
                    },
                    {
                        name: "store_deposit",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_deposit" */ "./views/app/pages/deposits/create_deposit"
                            )
                    },
                    {
                        name: "edit_deposit",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_deposit" */ "./views/app/pages/deposits/edit_deposit"
                            )
                    },
                    {
                        name: "deposit_category",
                        path: "category",
                        component: () =>
                            import(
                                /* webpackChunkName: "deposit_category" */ "./views/app/pages/deposits/deposit_category"
                            )
                    }
                ]
            },

            //Quotation
            {
                path: "/app/quotations",
                component: () =>
                    import(
                        /* webpackChunkName: "quotations" */ "./views/app/pages/quotations"
                    ),
                redirect: "/app/quotations/list",
                children: [
                    {
                        name: "index_quotation",
                        path: "list",
                        component: () =>
                            import(
                                "./views/app/pages/quotations/index_quotation"
                            )
                    },
                    {
                        name: "store_quotation",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_quotation" */
                                "./views/app/pages/quotations/create_quotation"
                            )
                    },
                    {
                        name: "edit_quotation",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_quotation" */
                                "./views/app/pages/quotations/edit_quotation"
                            )
                    },
                    {
                        name: "detail_quotation",
                        path: "detail/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_quotation" */
                                "./views/app/pages/quotations/detail_quotation"
                            )
                    },
                    {
                        name: "change_to_sale",
                        path: "create_sale/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "change_to_sale" */ "./views/app/pages/sales/change_to_sale.vue"
                            )
                    }
                ]
            },

            //Purchase
            {
                path: "/app/purchases",
                component: () =>
                    import(
                        /* webpackChunkName: "purchases" */ "./views/app/pages/purchases"
                    ),
                redirect: "/app/purchases/list",
                children: [
                    {
                        name: "index_purchases",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_purchases" */ "./views/app/pages/purchases/index_purchase"
                            )
                    },
                    {
                        // Suppliers we still owe on credit purchases (payables)
                        name: "supplier_payables",
                        path: "supplier_payables",
                        component: () =>
                            import(
                                /* webpackChunkName: "supplier_payables" */ "./views/app/pages/purchases/supplier_payables"
                            )
                    },
                    {
                        // Recycle bin — deleted purchases (last 30 days) + restore
                        name: "deleted_purchases",
                        path: "deleted",
                        component: () =>
                            import(
                                /* webpackChunkName: "deleted_purchases" */ "./views/app/pages/purchases/deleted_purchases"
                            )
                    },
                    {
                        // Credit purchases history (what we owe suppliers) + proof images
                        name: "credit_purchases_history",
                        path: "credit_history",
                        props: { kind: "purchase" },
                        component: () =>
                            import(
                                /* webpackChunkName: "credit_history" */ "./views/app/pages/credit/credit_history"
                            )
                    },
                    {
                        name: "store_purchase",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_purchase" */
                                "./views/app/pages/purchases/create_purchase"
                            )
                    },

                    {
                        name: "import_purchases",
                        path: "import_purchases",
                        component: () =>
                            import(
                                /* webpackChunkName: "import_purchases" */
                                "./views/app/pages/purchases/import_purchases"
                            )
                    },
                    {
                        name: "edit_purchase",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_purchase" */ "./views/app/pages/purchases/edit_purchase"
                            )
                    },
                    {
                        name: "purchase_return",
                        path: "purchase_return/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "create_purchase_return" */ "./views/app/pages/purchase_return/create_purchase_return"
                            )
                    },
                    {
                        name: "detail_purchase",
                        path: "detail/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_purchase" */
                                "./views/app/pages/purchases/detail_purchase"
                            )
                    }
                ]
            },

            //Sale
            {
                path: "/app/sales",
                component: () =>
                    import(
                        /* webpackChunkName: "sales" */ "./views/app/pages/sales"
                    ),
                redirect: "/app/sales/list",
                children: [
                    {
                        // Fast cashier "Sale" screen (reuses the POS backend) — separate from Create Sale
                        name: "quick_sale",
                        path: "sale",
                        component: () =>
                            import(
                                /* webpackChunkName: "quick_sale" */ "./views/app/pages/sales/quick_sale"
                            )
                    },
                    {
                        name: "index_sales",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_sales" */ "./views/app/pages/sales/index_sale"
                            )
                    },
                    {
                        // Customers who still owe on credit (udhaar)
                        name: "pending_credit",
                        path: "pending_credit",
                        component: () =>
                            import(
                                /* webpackChunkName: "pending_credit" */ "./views/app/pages/sales/pending_credit"
                            )
                    },
                    {
                        // Recycle bin — deleted sales (last 30 days) + restore
                        name: "deleted_sales",
                        path: "deleted",
                        component: () =>
                            import(
                                /* webpackChunkName: "deleted_sales" */ "./views/app/pages/sales/deleted_sales"
                            )
                    },
                    {
                        // Credit (udhaar) sales history + proof images
                        name: "credit_sales_history",
                        path: "credit_history",
                        props: { kind: "sale" },
                        component: () =>
                            import(
                                /* webpackChunkName: "credit_history" */ "./views/app/pages/credit/credit_history"
                            )
                    },
                    {
                        name: "store_sale",
                        path: "store",
                        component: () =>
                            import(
                                /* webpackChunkName: "store_sale" */ "./views/app/pages/sales/create_sale"
                            )
                    },
                    {
                        name: "edit_sale",
                        path: "edit/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_sale" */ "./views/app/pages/sales/edit_sale"
                            )
                    },
                    {
                        name: "sale_return",
                        path: "sale_return/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "create_sale_return" */ "./views/app/pages/sale_return/create_sale_return"
                            )
                    },
                    {
                        name: "detail_sale",
                        path: "detail/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_sale" */ "./views/app/pages/sales/detail_sale"
                            )
                    },
                    {
                        name: "shipment",
                        path: "shipment",
                        component: () =>
                            import(
                                /* webpackChunkName: "shipment" */ "./views/app/pages/sales/shipments"
                            )
                    }
                ]
            },

            // Sales Return
            {
                path: "/app/sale_return",
                component: () =>
                    import(
                        /* webpackChunkName: "sale_return" */ "./views/app/pages/sale_return"
                    ),
                redirect: "/app/sale_return/list",
                children: [
                    {
                        name: "index_sale_return",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_sale_return" */
                                "./views/app/pages/sale_return/index_sale_return"
                            )
                    },
                    // {
                    //     name: "store_sale_return",
                    //     path: "store",
                    //     component: () =>
                    //         import(
                    //             /* webpackChunkName: "store_sale_return" */
                    //             "./views/app/pages/sale_return/create_sale_return"
                    //         )
                    // },
                    {
                        name: "edit_sale_return",
                        path: "edit/:id/:sale_id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_sale_return" */
                                "./views/app/pages/sale_return/edit_sale_return"
                            )
                    },
                    {
                        name: "detail_sale_return",
                        path: "detail/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_sale_return" */
                                "./views/app/pages/sale_return/detail_sale_return"
                            )
                    }
                ]
            },

            // purchase Return
            {
                path: "/app/purchase_return",
                component: () =>
                    import(
                        /* webpackChunkName: "purchase_return" */ "./views/app/pages/purchase_return"
                    ),
                redirect: "/app/purchase_return/list",
                children: [
                    {
                        name: "index_purchase_return",
                        path: "list",
                        component: () =>
                            import(
                                /* webpackChunkName: "index_purchase_return" */
                                "./views/app/pages/purchase_return/index_purchase_return"
                            )
                    },
                    // {
                    //     name: "store_purchase_return",
                    //     path: "store",
                    //     component: () =>
                    //         import(
                    //             /* webpackChunkName: "store_purchase_return" */
                    //             "./views/app/pages/purchase_return/create_purchase_return"
                    //         )
                    // },
                    {
                        name: "edit_purchase_return",
                        path: "edit/:id/:purchase_id",
                        component: () =>
                            import(
                                /* webpackChunkName: "edit_purchase_return" */
                                "./views/app/pages/purchase_return/edit_purchase_return"
                            )
                    },
                    {
                        name: "detail_purchase_return",
                        path: "detail/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_purchase_return" */
                                "./views/app/pages/purchase_return/detail_purchase_return"
                            )
                    }
                ]
            },

            // Hrm
            {
                path: "/app/hrm",
                component: () =>
                    import(
                        /* webpackChunkName: "hrm" */ "./views/app/pages/hrm"
                    ),
                redirect: "/app/hrm/employees",
                children: [
                    // employees
                    {
                        path: "employees",
                        component: () =>
                            import(
                                /* webpackChunkName: "employees" */ "./views/app/pages/hrm/employees"
                            ),
                        redirect: "/app/hrm/employees/list",
                        children: [
                            {
                                name: "employees_list",
                                path: "list",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "index_employee" */
                                        "./views/app/pages/hrm/employees/index_employee"
                                    )
                            },
                            {
                                name: "store_employee",
                                path: "store",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "store_employee" */
                                        "./views/app/pages/hrm/employees/employee_create"
                                    )
                            },
                            {
                                name: "edit_employee",
                                path: "edit/:id",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "edit_employee" */
                                        "./views/app/pages/hrm/employees/employee_edit"
                                    )
                            },
                            {
                                name: "detail_employee",
                                path: "detail/:id",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "detail_employee" */
                                        "./views/app/pages/hrm/employees/employee_details"
                                    )
                            },
                        ]
                    },
                    // company
                    {
                        name: "company",
                        path: "company",
                        component: () =>
                            import(/* webpackChunkName: "company" */"./views/app/pages/hrm/company")
                    },

                    // departments
                    {
                        name: "departments",
                        path: "departments",
                        component: () =>
                            import(/* webpackChunkName: "departments" */"./views/app/pages/hrm/department")
                    },

                      // designations
                      {
                        name: "designations",
                        path: "designations",
                        component: () =>
                            import(/* webpackChunkName: "designations" */"./views/app/pages/hrm/designation")
                    },

                    // office_shift
                    {
                        name: "office_shift",
                        path: "office_shift",
                        component: () =>
                            import(/* webpackChunkName: "office_shift" */"./views/app/pages/hrm/office_shift")
                    },

                     // attendance
                     {
                        name: "attendance",
                        path: "attendance",
                        component: () =>
                            import(/* webpackChunkName: "attendance" */"./views/app/pages/hrm/attendance")
                    },

                      // holidays
                      {
                        name: "holidays",
                        path: "holidays",
                        component: () =>
                            import(/* webpackChunkName: "holidays" */"./views/app/pages/hrm/holidays")
                    },

                     // payrolls
                     {
                        name: "payrolls",
                        path: "payrolls",
                        component: () =>
                            import(/* webpackChunkName: "payrolls" */"./views/app/pages/hrm/payrolls")
                    },


                    {
                        path: "leaves",
                        component: () =>
                            import(
                                /* webpackChunkName: "leaves" */ "./views/app/pages/hrm/leaves"
                            ),
                        redirect: "/app/hrm/leaves/list",
                        children: [
                            {
                                name: "leave_list",
                                path: "list",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "leave_list" */
                                        "./views/app/pages/hrm/leaves/leave_list"
                                    )
                            },
                            {
                                name: "leave_type",
                                path: "type",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "leave_type" */
                                        "./views/app/pages/hrm/leaves/leave_type"
                                    )
                            },
                           
                        ]
                    },

                    
                ]
            },

            // People
            {
                path: "/app/People",
                component: () =>
                    import(
                        /* webpackChunkName: "People" */ "./views/app/pages/people"
                    ),
                redirect: "/app/People/Customers",
                children: [
                    // Customers
                    {
                        name: "Customers",
                        path: "Customers",
                        component: () =>
                            import(
                                /* webpackChunkName: "Customers" */ "./views/app/pages/people/customers"
                            )
                    },

                     // Customers
                     {
                        name: "Customers_without_ecommerce",
                        path: "Customers_without_ecommerce",
                        component: () =>
                            import(
                                /* webpackChunkName: "Customers_without_ecommerce" */ "./views/app/pages/people/Customers_without_ecommerce"
                            )
                    },

                    // Suppliers
                    {
                        name: "Suppliers",
                        path: "Suppliers",
                        component: () =>
                            import(
                                /* webpackChunkName: "Suppliers" */ "./views/app/pages/people/providers"
                            )
                    },

                    // Users
                    {
                        name: "user",
                        path: "Users",
                        component: () =>
                            import(
                                /* webpackChunkName: "Users" */ "./views/app/pages/people/users"
                            )
                    }
                ]
            },

            // Multi-tenancy — Super-admin: manage tenants (guarded by meta.superAdmin)
            {
                path: "/app/super-admin/companies",
                name: "superadmin-companies",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/companies"
                    )
            },
            // Super-admin: full single-site command center (click a site name on the list)
            {
                path: "/app/super-admin/companies/:id",
                name: "superadmin-company-detail",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/company_detail"
                    )
            },
            // Super-admin: SaaS command-center overview (KPIs + growth)
            {
                path: "/app/super-admin/overview",
                name: "superadmin-overview",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/overview"
                    )
            },
            // Super-admin: Plans manager (create / edit DB-backed subscription plans)
            {
                path: "/app/super-admin/plans",
                name: "superadmin-plans",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/plans"
                    )
            },
            // Super-admin: subscriptions / subscribers (plan, renewal, status)
            {
                path: "/app/super-admin/subscriptions",
                name: "superadmin-subscriptions",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/subscriptions"
                    )
            },
            // Super-admin: Admin Management (dedicated platform super-admin accounts)
            {
                path: "/app/super-admin/admins",
                name: "superadmin-admins",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/admins"
                    )
            },
            // Multi-tenancy — Super-admin: central Feature Control (per-site feature access)
            {
                path: "/app/super-admin/feature-control",
                name: "superadmin-feature-control",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/feature_control"
                    )
            },
            // Multi-tenancy — Super-admin: platform branding (avatar / logo / favicon)
            {
                path: "/app/super-admin/branding",
                name: "superadmin-branding",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/branding"
                    )
            },
            // Multi-tenancy — Super-admin: publish desktop code updates (self-updater)
            {
                path: "/app/super-admin/software-updates",
                name: "superadmin-software-updates",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/software_updates"
                    )
            },
            // Multi-tenancy — Super-admin: impersonation audit log (read-only)
            {
                path: "/app/super-admin/impersonation-logs",
                name: "superadmin-impersonation-logs",
                meta: { superAdmin: true },
                component: () =>
                    import(
                        /* webpackChunkName: "superadmin" */ "./views/app/pages/superadmin/impersonation_logs"
                    )
            },
            // Multi-tenancy — a company's own custom domains
            {
                path: "/app/settings/domains",
                name: "company-domains",
                component: () =>
                    import(
                        /* webpackChunkName: "domains" */ "./views/app/pages/domains"
                    )
            },

            // Settings
            {
                path: "/app/settings",
                component: () =>
                    import(
                        /* webpackChunkName: "settings" */ "./views/app/pages/settings"
                    ),
                redirect: "/app/settings/System_settings",
                children: [
                    // Permissions
                    {
                        path: "permissions",
                        component: () =>
                            import(
                                /* webpackChunkName: "permissions" */ "./views/app/pages/settings/permissions"
                            ),
                        redirect: "/app/settings/permissions/list",
                        children: [
                            {
                                name: "groupPermission",
                                path: "list",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "groupPermission" */
                                        "./views/app/pages/settings/permissions/Permissions"
                                    )
                            },
                            {
                                name: "store_permission",
                                path: "store",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "store_permission" */
                                        "./views/app/pages/settings/permissions/Create_permission"
                                    )
                            },
                            {
                                name: "edit_permission",
                                path: "edit/:id",
                                component: () =>
                                    import(
                                        /* webpackChunkName: "edit_permission" */
                                        "./views/app/pages/settings/permissions/Edit_permission"
                                    )
                            }
                        ]
                    },

                     // sms_settings
                     {
                        name: "sms_settings",
                        path: "sms_settings",
                        component: () =>
                            import(
                                /* webpackChunkName: "sms_settings" */ "./views/app/pages/settings/sms_settings"
                            )
                    },

                     // sms_templates
                     {
                        name: "sms_templates",
                        path: "sms_templates",
                        component: () =>
                            import(
                                /* webpackChunkName: "sms_templates" */ "./views/app/pages/settings/sms_templates"
                            )
                    },

                     // email_templates
                     {
                        name: "email_templates",
                        path: "email_templates",
                        component: () =>
                            import(
                                /* webpackChunkName: "email_templates" */ "./views/app/pages/settings/email_templates"
                            )
                    },

                    

                    // pos_settings
                    {
                    name: "pos_settings",
                    path: "pos_settings",
                    component: () =>
                        import(
                            /* webpackChunkName: "pos_settings" */ "./views/app/pages/settings/pos_settings"
                        )
                    },

                    // quick_sale_shortcuts
                    {
                    name: "quick_sale_shortcuts",
                    path: "quick_sale_shortcuts",
                    component: () =>
                        import(
                            /* webpackChunkName: "quick_sale_shortcuts" */ "./views/app/pages/settings/quick_sale_shortcuts"
                        )
                    },

                    // security_pin (offline unlock PIN)
                    {
                    name: "security_pin",
                    path: "security_pin",
                    component: () =>
                        import(
                            /* webpackChunkName: "security_pin" */ "./views/app/pages/settings/security_pin"
                        )
                    },

                    // offline / pending sync (Phase 6) — absolute path so it renders in the app layout
                    {
                    name: "offline_pending",
                    path: "/app/offline/pending",
                    component: () =>
                        import(
                            /* webpackChunkName: "offline_pending" */ "./views/app/pages/offline/pending_sync"
                        )
                    },

                    // offline / not-available notice — shown when an online-only page (Dashboard,
                    // Reports, Sites, Settings, etc.) is opened while offline, instead of a
                    // confusing silent redirect to Quick Sale.
                    {
                    name: "offline_unavailable",
                    path: "/app/offline/unavailable",
                    component: () =>
                        import(
                            /* webpackChunkName: "offline_pending" */ "./views/app/pages/offline/offline_unavailable"
                        )
                    },

                    // Lightweight offline dashboard (pending-sync summary + today's offline
                    // totals) shown when the Dashboard is opened while offline.
                    {
                    name: "offline_dashboard",
                    path: "/app/offline/dashboard",
                    component: () =>
                        import(
                            /* webpackChunkName: "offline_pending" */ "./views/app/pages/offline/offline_dashboard"
                        )
                    },

                     // payment_gateway
                     {
                        name: "payment_gateway",
                        path: "payment_gateway",
                        component: () =>
                            import(
                                /* webpackChunkName: "payment_gateway" */ "./views/app/pages/settings/payment_gateway"
                            )
                        },

                        // mail_settings
                     {
                        name: "mail_settings",
                        path: "mail_settings",
                        component: () =>
                            import(
                                /* webpackChunkName: "mail_settings" */ "./views/app/pages/settings/mail_settings"
                            )
                        },

                        // module_settings
                     {
                        name: "module_settings",
                        path: "module_settings",
                        component: () =>
                            import(
                                /* webpackChunkName: "module_settings" */ "./views/app/pages/settings/module_settings"
                            )
                        },

                         // update_settings
                     {
                        name: "update_settings",
                        path: "update_settings",
                        component: () =>
                            import(
                                /* webpackChunkName: "update_settings" */ "./views/app/pages/settings/update_settings"
                            )
                        },

                    // currencies
                    {
                        name: "currencies",
                        path: "Currencies",
                        component: () =>
                            import(
                                /* webpackChunkName: "Currencies" */ "./views/app/pages/settings/currencies"
                            )
                    },

                    // Backup
                    {
                        name: "Backup",
                        path: "Backup",
                        component: () =>
                            import(
                                /* webpackChunkName: "Backup" */ "./views/app/pages/settings/backup"
                            )
                    },

                    // Warehouses
                    {
                        name: "Warehouses",
                        path: "Warehouses",
                        component: () =>
                            import(
                                /* webpackChunkName: "Warehouses" */ "./views/app/pages/settings/warehouses"
                            )
                    },

                    // System Settings
                    {
                        name: "system_settings",
                        path: "System_settings",
                        component: () =>
                            import(
                                /* webpackChunkName: "System_settings" */ "./views/app/pages/settings/system_settings"
                            )
                    }
                  
                ]
            },

            // Reports
            {
                path: "/app/reports",
                component: () => import("./views/app/pages/reports"),
                redirect: "/app/reports/profit_and_loss",
                children: [
                    {
                        name: "payments_purchases",
                        path: "payments_purchase",
                        component: () =>
                            import(
                                /* webpackChunkName: "payments_purchases" */
                                "./views/app/pages/reports/payments/payments_purchases"
                            )
                    },
                    {
                        name: "payments_sales",
                        path: "payments_sale",
                        component: () =>
                            import(
                                /* webpackChunkName: "payments_sales" */
                                "./views/app/pages/reports/payments/payments_sales"
                            )
                    },
                    {
                        name: "payments_purchases_returns",
                        path: "payments_purchases_returns",
                        component: () =>
                            import(
                                /* webpackChunkName: "payments_purchases_returns" */
                                "./views/app/pages/reports/payments/payments_purchases_returns"
                            )
                    },
                    {
                        name: "payments_sales_returns",
                        path: "payments_sales_returns",
                        component: () =>
                            import(
                                /* webpackChunkName: "payments_sales_returns" */
                                "./views/app/pages/reports/payments/payments_sales_returns"
                            )
                    },

                    {
                        name: "profit_and_loss",
                        path: "profit_and_loss",
                        component: () =>
                            import(
                                /* webpackChunkName: "profit_and_loss" */
                                "./views/app/pages/reports/profit_and_loss"
                            )
                    },

                    {
                        name: "inventory_valuation_summary",
                        path: "inventory_valuation_summary",
                        component: () =>
                            import(
                                /* webpackChunkName: "inventory_valuation_summary" */
                                "./views/app/pages/reports/inventory_valuation_summary"
                            )
                    },

                    {
                        name: "expenses_report",
                        path: "expenses_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "expenses_report" */
                                "./views/app/pages/reports/expenses_report"
                            )
                    },

                    {
                        name: "deposits_report",
                        path: "deposits_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "deposits_report" */
                                "./views/app/pages/reports/deposits_report"
                            )
                    },


                    {
                        name: "quantity_alerts",
                        path: "quantity_alerts",
                        component: () =>
                            import(
                                /* webpackChunkName: "quantity_alerts" */
                                "./views/app/pages/reports/quantity_alerts"
                            )
                    },
                    {
                        name: "warehouse_report",
                        path: "warehouse_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "warehouse_report" */
                                "./views/app/pages/reports/warehouse_report"
                            )
                    },

                    {
                        name: "sales_report",
                        path: "sales_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "sales_report" */
                                "./views/app/pages/reports/sales_report"
                            )
                    },

                    {
                        name: "product_sales_report",
                        path: "product_sales_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "product_sales_report" */
                                "./views/app/pages/reports/product_sales_report"
                            )
                    },
                    {
                        name: "purchase_report",
                        path: "purchase_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "purchase_report" */
                                "./views/app/pages/reports/purchase_report"
                            )
                    },

                    {
                        name: "product_purchases_report",
                        path: "product_purchases_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "product_purchases_report" */
                                "./views/app/pages/reports/product_purchases_report"
                            )
                    },

                    {
                        name: "customers_report",
                        path: "customers_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "customers_report" */
                                "./views/app/pages/reports/customers_report"
                            )
                    },
                    {
                        name: "detail_customer_report",
                        path: "detail_customer/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_customer_report" */
                                "./views/app/pages/reports/detail_Customer_Report"
                            )
                    },

                    {
                        name: "providers_report",
                        path: "providers_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "providers_report" */
                                "./views/app/pages/reports/providers_report"
                            )
                    },
                    {
                        name: "detail_supplier_report",
                        path: "detail_supplier/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_supplier_report" */
                                "./views/app/pages/reports/detail_Supplier_Report"
                            )
                    },

                    {
                        name: "top_selling_products",
                        path: "top_selling_products",
                        component: () =>
                            import(
                                /* webpackChunkName: "top_selling_products" */
                                "./views/app/pages/reports/top_selling_products"
                            )
                    },

                    {
                        name: "product_report",
                        path: "product_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "product_report" */
                                "./views/app/pages/reports/product_report"
                            )
                    },
                    {
                        name: "detail_product_report",
                        path: "detail_product/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_product_report" */
                                "./views/app/pages/reports/detail_product_report"
                            )
                    },

                    {
                        name: "top_customers",
                        path: "top_customers",
                        component: () =>
                            import(
                                /* webpackChunkName: "top_customers" */
                                "./views/app/pages/reports/top_customers"
                            )
                    },

                    {
                        name: "stock_report",
                        path: "stock_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "stock_report" */
                                "./views/app/pages/reports/stock_report"
                            )
                    },
                    {
                        name: "detail_stock_report",
                        path: "detail_stock/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_stock_report" */
                                "./views/app/pages/reports/detail_stock_report"
                            )
                    },

                    {
                        name: "users_report",
                        path: "users_report",
                        component: () =>
                            import(
                                /* webpackChunkName: "users_report" */
                                "./views/app/pages/reports/users_report"
                            )
                    },
                    {
                        name: "detail_user_report",
                        path: "detail_user/:id",
                        component: () =>
                            import(
                                /* webpackChunkName: "detail_user_report" */
                                "./views/app/pages/reports/detail_user_report"
                            )
                    },
                ]
            },

            {
                name: "profile",
                path: "/app/profile",
                component: () =>
                    import(
                        /* webpackChunkName: "profile" */ "./views/app/pages/profile"
                    )
            }
        ]
    },

    {
        name: "pos",
        path: "/app/pos",
        // beforeEnter: authenticate,
        component: () =>
            import(/* webpackChunkName: "pos" */ "./views/app/pages/pos")
    },

    // Slim phone scanner (mobile companion). Top-level + chromeless (no sidebar), like /app/pos.
    // Short path so it's easy to text as an install link. Phase 1 = standalone shell; Phase 2
    // adds QR pairing/login; Phase 3 pushes scans into the laptop's open bill.
    {
        name: "scan_mobile",
        path: "/m",
        component: () =>
            import(/* webpackChunkName: "scan_mobile" */ "./views/app/pages/scan/scan_mobile")
    },

    // Customer self-scan price-check ("see your bill"). PUBLIC + chromeless: a shopper scans the
    // shop QR → this opens on their phone → scan products to see prices + a running bill they build
    // locally. No login, no checkout — talks only to the public /api/shop/* read-only endpoints.
    {
        name: "price_check",
        path: "/cp",
        component: () =>
            import(/* webpackChunkName: "price_check" */ "./views/app/pages/shop/price_check")
    },

    {
        name: "pos_draft",
        path: "/app/pos/create/:id",
        component: () =>
            import(
                /* webpackChunkName: "pos_draft" */ "./views/app/pages/pos_draft"
            )
    },

    {
        path: "*",
        name: "NotFound",
        component: () =>
            import(
                /* webpackChunkName: "NotFound" */ "./views/app/pages/notFound"
            )
    },

    {
        path: "not_authorize",
        name: "not_authorize",
        component: () =>
            import(
                /* webpackChunkName: "not_authorize" */ "./views/app/pages/NotAuthorize"
            )
    }
];

const router = new Router({
    mode: "history",
    linkActiveClass: "open",
    routes: baseRoutes,
    scrollBehavior(to, from, savedPosition) {
        return { x: 0, y: 0 };
    }
});

const originalPush = Router.prototype.push;
Router.prototype.push = function push(location, onResolve, onReject) {
    if (onResolve || onReject)
        return originalPush.call(this, location, onResolve, onReject);
    return originalPush.call(this, location).catch(err => err);
};

// Maps an /app route path to the feature that gates it (per-company access).
// Ordered longest-prefix-first so e.g. /app/purchase_return beats /app/purchase.
const FEATURE_ROUTE_MAP = [
    ["/app/products", "products"],
    ["/app/adjustments", "adjustments"],
    ["/app/quotations", "quotations"],
    ["/app/purchase_return", "purchase_return"],
    ["/app/purchases", "purchases"],
    ["/app/sale_return", "sale_return"],
    ["/app/pos", "pos"],
    ["/app/sales", "sales"],
    ["/app/accounts", "accounting"],
    ["/app/transfer_money", "accounting"],
    ["/app/expenses", "accounting"],
    ["/app/deposits", "accounting"],
    ["/app/People", "people"],
    ["/app/transfers", "transfers"],
    ["/app/hrm", "hrm"],
    ["/app/projects", "projects"],
    ["/app/tasks", "tasks"],
    // More-specific settings sub-pages first (first-match wins over "/app/settings").
    ["/app/settings/customer_qr", "customer_pricecheck"],
    ["/app/settings/customer_scans", "customer_pricecheck"],
    ["/app/settings", "settings"],
    ["/app/reports", "reports"],
    // Newer capabilities (super-admin toggleable per shop)
    ["/app/connect_phone", "phone_scanner"],
    ["/app/shop_audit", "shop_audit"],
    ["/app/daily_alerts", "daily_alerts"],
    ["/app/cash_register", "cash_register"],
    ["/app/settings/mobile_activity", "mobile_monitor"],
    ["/app/mobile_sales", "mobile_sale_approval"],
];

function featureForRoute(path) {
    if (!path) return null;
    for (const [prefix, feature] of FEATURE_ROUTE_MAP) {
        if (path === prefix || path.startsWith(prefix + "/")) return feature;
    }
    return null;
}

router.beforeEach((to, from, next) => {
    // BOOT-TIME 404 SELF-HEAL (desktop): on the FIRST navigation after the app window opens, a
    // transient boot race (service-worker handing over, or a URL served a moment before routes
    // settle) can resolve to the SPA catch-all `*` → NotFound — the "404" the user saw on the
    // first one-or-two opens before it works. `from.name == null` means this is that initial
    // load (not an in-app click), so bounce to the homepage instead of dead-ending on 404. A 404
    // reached by navigating WITHIN the app (from.name set) still shows the real NotFound page.
    if (to.name === "NotFound" && (from == null || from.name == null)) {
        NProgress.done();
        return next("/app/dashboard");
    }

    // OFFLINE + a server-only or unknown route: `/login` is a server-rendered page with no SPA
    // route, so offline it falls through to the SPA's catch-all `*` → NotFound (the 404 the user
    // saw). Login is impossible offline anyway. If a session was cached on this device, bounce
    // into the app so the PIN lock (if enrolled) or the offline POS takes over — never a 404.
    try {
        var offNow = (typeof navigator !== "undefined" && navigator.onLine === false)
            || (store.getters["offline/isOnline"] === false);
        if (offNow && (to.name === "NotFound" || to.path === "/login" || to.path === "/")) {
            var hasSession = false;
            try { hasSession = !!localStorage.getItem("elite_cache_identity"); } catch (e) {}
            if (hasSession && to.path !== "/app/dashboard") {
                NProgress.done();
                return next("/app/dashboard");
            }
        }
    } catch (e) { /* never let this guard break navigation */ }

    // If this isn't an initial page load.
    if (to.path) {
        // Start the route progress bar.
        NProgress.start();
        NProgress.set(0.1);
    }

    // OFFLINE: the dashboard, reports, settings, HRM, etc. need the server and would hang on
    // their loading spinner, so redirect those to the offline-capable POS. Everything with an
    // offline queue/cache is allowed through: Quick Sale/POS, Pending Sync, Purchases, Sales
    // (payments), Sale/Purchase Returns, Quotations, Expenses, Deposits, Adjustments,
    // Transfers, Products (categories/units) and People (customers/suppliers).
    var OFFLINE_OK = /^\/app\/(dashboard|reports|sales|pos|offline|purchases|purchase_return|sale_return|quotations|expenses|deposits|adjustments|transfers|products|people)\b/i;
    var isOffline = (typeof navigator !== "undefined" && navigator.onLine === false)
        || (store.getters["offline/isOnline"] === false);
    if (isOffline && to.path && to.path.indexOf("/app") === 0 && !OFFLINE_OK.test(to.path)) {
        NProgress.done();
        // Online-only pages → a clear "not available offline" notice (with the page name)
        // instead of a confusing silent bounce to Quick Sale. (The Dashboard now renders its
        // cached mirror offline, so it's in OFFLINE_OK above and never reaches here.)
        var OFFLINE_LABELS = {
            "/app/dashboard": "Dashboard",
            "/app/reports": "Reports",
            "/app/super-admin/companies": "Sites",
            "/app/settings": "Settings",
        };
        var label = OFFLINE_LABELS[to.path];
        if (!label) {
            for (var k in OFFLINE_LABELS) { if (to.path.indexOf(k) === 0) { label = OFFLINE_LABELS[k]; break; } }
        }
        if (!label) label = (to.name ? String(to.name) : "This page");
        return next({ path: "/app/offline/unavailable", query: { page: label } });
    }

    // Multi-tenancy: keep non-super-admins out of the super-admin UI (backend also
    // enforces this with 403; this is just UX). Only redirect when the user is
    // KNOWN to be loaded (has a username) AND is not a super-admin — otherwise the
    // guard would fire before get_user_auth finishes and wrongly bounce the real
    // super-admin to the dashboard.
    if (to.meta && to.meta.superAdmin) {
        const u = store.getters.currentUser;
        if (u && u.username && !u.is_super_admin) {
            return next("/app/dashboard");
        }
    }

    // Per-company feature access: block direct-URL navigation to a section whose
    // feature is disabled for the user's company. Backend also enforces this (403);
    // this is the UX layer. Super-admins get the full catalog so they never trip it.
    const feature = featureForRoute(to.path);
    if (feature) {
        const enabled = store.getters.enabledFeatures; // null => not loaded yet / no gating
        if (enabled && !enabled.includes(feature)) {
            // Professional UX: tell the user WHY they were bounced instead of silently
            // landing them on the dashboard (or, worse, the full-page 403 the API used to
            // trigger). Toast is best-effort — a missing Fire instance must never block nav.
            try {
                if (window.Fire && window.Fire.$bvToast) {
                    window.Fire.$bvToast.toast("You don't have access to this feature.", {
                        variant: "warning", solid: true, title: "Access denied", autoHideDelay: 4000,
                    });
                }
            } catch (e) { /* ignore */ }
            NProgress.done();
            return next("/app/dashboard");
        }
    }

    next();

    if (
        store.state.language.language &&
        store.state.language.language !== i18n.locale
    ) {
        i18n.locale = store.state.language.language;
        next();
    } else if (!store.state.language.language) {
        store.dispatch("language/setLanguage", navigator.languages).then(() => {
            i18n.locale = store.state.language.language;
            next();
        });
    } else {
        next();
    }
});

router.afterEach((to) => {
    // Navigation succeeded → clear any chunk-reload guard for this route so a future stale
    // build can recover again (see router.onError above).
    try { sessionStorage.removeItem("elite_chunk_reload:" + (to && to.fullPath)); } catch (e) {}
    // Remove initial loading
    const gullPreLoading = document.getElementById("loading_wrap");
    if (gullPreLoading) {
        gullPreLoading.style.display = "none";
    }
    // Complete the animation of the route progress bar.
    setTimeout(() => NProgress.done(), 500);
    // NProgress.done();

    if (window.innerWidth <= 1200) {
        store.dispatch("changeSidebarProperties");
        if (store.getters.getSideBarToggleProperties.isSecondarySideNavOpen) {
            store.dispatch("changeSecondarySidebarProperties");
        }

        if (store.getters.getCompactSideBarToggleProperties.isSideNavOpen) {
            store.dispatch("changeCompactSidebarProperties");
        }
    } else {
        if (store.getters.getSideBarToggleProperties.isSecondarySideNavOpen) {
            store.dispatch("changeSecondarySidebarProperties");
        }
    }
});

// Hide the initial boot overlay — the failsafe so a boot problem can never leave the user
// frozen on the spinning logo (normally router.afterEach does this on a successful nav).
function hideLoadingOverlay() {
    try {
        const lw = document.getElementById("loading_wrap");
        if (lw) lw.style.display = "none";
    } catch (e) { /* ignore */ }
}

// Per-route chunk-retry counters for THIS page load (reset by a real reload).
const chunkRetries = {};

// A lazy route chunk failed to load. Two very different causes need OPPOSITE handling:
//
//  (a) OFFLINE boot RACE (the Chrome-vs-Firefox bug): on a cold offline load the service
//      worker's precache is still filling Cache Storage when the app imports a route chunk,
//      so the SW returns 504 for a chunk that lands in cache a second or two later. A full
//      page reload would just RESTART the same race (and Chrome keeps losing it → frozen
//      logo). Fix: RETRY the navigation a few times with backoff — the import succeeds once
//      precache catches up. Never reload.
//
//  (b) ONLINE stale build: a new build was deployed while this tab held the OLD shell, so the
//      old chunk filenames now 404. Here a one-time full reload correctly pulls the current
//      build. A sessionStorage guard prevents an infinite reload loop.
router.onError((error, to) => {
    const msg = (error && error.message) || "";
    const isChunkError = /Loading( CSS)? chunk \S+ failed|ChunkLoadError/i.test(msg);
    if (!isChunkError) return;

    const target = (to && to.fullPath) || (window.location.pathname + window.location.search);

    // On localhost Chrome, navigator.onLine can stay true even with the server down, so trust
    // the app's own connectivity flag first, then fall back to the OS flag.
    const appOffline =
        (store.getters["offline/isOnline"] === false) ||
        (typeof navigator !== "undefined" && navigator.onLine === false);

    if (appOffline) {
        // (a) OFFLINE race → retry the import, don't reload.
        const n = (chunkRetries[target] = (chunkRetries[target] || 0) + 1);
        if (n <= 6) {
            const delay = Math.min(300 * n, 1500); // 300,600,900,1200,1500,1500 ≈ up to ~6s
            setTimeout(() => { router.replace(target).catch(() => {}); }, delay);
            return;
        }
        // Retries exhausted → never leave the user frozen. Drop the overlay and land on the
        // offline-complete POS so they can keep selling.
        hideLoadingOverlay();
        if (target.indexOf("/app/sales/sale") !== 0) {
            router.replace("/app/sales/sale").catch(() => {});
        }
        return;
    }

    // (b) ONLINE stale build → one-time full reload (guarded against loops).
    const key = "elite_chunk_reload:" + target;
    try {
        if (sessionStorage.getItem(key)) return; // already retried this route → don't loop
        sessionStorage.setItem(key, "1");
    } catch (e) { /* private mode / storage full — fall through to a single reload */ }
    window.location.assign(target);
});

async function Check_Token(to, from, next) {
    let token = to.params.token;
    const res = await axios
        .get("password/find/" + token)
        .then(response => response.data);

    if (!res.success) {
        // "/app/sessions/signIn" is not a real SPA route (would 404). Send the
        // user to the server-rendered login page instead.
        window.location.href = "/login";
    } else {
        return next();
    }
}

export default router;
