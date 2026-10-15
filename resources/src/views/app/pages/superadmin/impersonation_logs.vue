<template>
  <div class="main-content">
    <breadcumb :page="'Impersonation History'" :folder="'Super Admin'"/>

    <b-card class="wrapper">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="mb-0"><i class="i-Clock-3 text-primary mr-1"></i> Impersonation audit log</h5>
        <div>
          <b-button size="sm" variant="outline-secondary" class="mr-2" @click="load" :disabled="isLoading">
            <i class="i-Reload"></i> Refresh
          </b-button>
          <b-button size="sm" variant="outline-primary" @click="$router.push('/app/super-admin/companies')">
            ← Back to Sites
          </b-button>
        </div>
      </div>

      <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

      <div v-else>
        <p v-if="!logs.length" class="text-muted">No impersonation events recorded yet.</p>
        <vue-good-table v-else
          :columns="columns"
          :rows="logs"
          :pagination-options="{ enabled: true, perPage: 15 }"
          :search-options="{ enabled: true, placeholder: 'Search…' }"
          styleClass="table-hover tableOne vgt-table">
          <template slot="table-row" slot-scope="props">
            <span v-if="props.column.field == 'action'">
              <b-badge :variant="props.row.action === 'start' ? 'success' : 'secondary'">
                {{ props.row.action === 'start' ? 'Started' : 'Stopped' }}
              </b-badge>
            </span>
            <span v-else-if="props.column.field == 'impersonated_name'">
              <strong>{{ props.row.impersonated_name || ('user #' + props.row.impersonated_user_id) }}</strong><br>
              <small class="text-muted">{{ props.row.impersonated_email }}</small>
            </span>
            <span v-else-if="props.column.field == 'user_agent'">
              <small class="text-muted">{{ props.row.user_agent }}</small>
            </span>
            <span v-else>{{ props.formattedRow[props.column.field] }}</span>
          </template>
        </vue-good-table>
      </div>
    </b-card>
  </div>
</template>

<script>
import axios from "axios";

export default {
  data() {
    return {
      isLoading: true,
      logs: [],
      columns: [
        { label: "When", field: "created_at" },
        { label: "Action", field: "action" },
        { label: "Admin", field: "impersonator_name" },
        { label: "Impersonated user", field: "impersonated_name" },
        { label: "Company", field: "company_name" },
        { label: "IP address", field: "ip_address" },
        { label: "Device / Browser", field: "user_agent" },
      ],
    };
  },
  methods: {
    load() {
      this.isLoading = true;
      axios.get("super-admin/impersonation-logs").then(({ data }) => {
        this.logs = data.logs || [];
        this.isLoading = false;
      }).catch(() => { this.isLoading = false; });
    },
  },
  mounted() {
    this.load();
  },
};
</script>
