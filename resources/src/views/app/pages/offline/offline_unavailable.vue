<template>
  <div class="main-content">
    <div class="breadcrumb">
      <h1>Offline</h1>
    </div>

    <b-card class="qs-offline-card">
      <div class="qs-offline-icon"><i class="i-Wifi-Warning"></i>📴</div>
      <h3 class="mt-2">{{ pageName }} isn’t available offline</h3>
      <p class="text-muted qs-offline-text">
        This section needs a live connection to your server (it reads or reports on your whole
        database), so it can’t run while you’re offline. It will work again automatically as soon
        as you’re back online. In the meantime you can keep selling and recording transactions
        from the offline-ready pages.
      </p>
      <div class="mt-3">
        <router-link to="/app/sales/sale" class="btn btn-primary btn-rounded">
          <i class="i-Shopping-Cart"></i> Go to Quick Sale
        </router-link>
        <router-link to="/app/offline/pending" class="btn btn-outline-secondary btn-rounded ml-2">
          View Pending Sync
        </router-link>
      </div>
    </b-card>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Offline" },
  computed: {
    pageName() {
      return this.$route.query.page || "This page";
    },
  },
};
</script>

<style scoped>
.qs-offline-card { max-width: 640px; margin: 40px auto; text-align: center; }
.qs-offline-icon { font-size: 52px; line-height: 1; }
.qs-offline-text { max-width: 520px; margin: 8px auto 0; }
</style>
