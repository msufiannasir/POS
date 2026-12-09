<template>
  <div class="main-content ad-wrap">
    <breadcumb :page="'Admin Management'" :folder="'Super Admin'"/>

    <div class="ad-header">
      <div>
        <h1 class="ad-title">Admin Management</h1>
        <p class="ad-subtitle">Dedicated platform super-admin logins — separate from any shop login.</p>
      </div>
      <button class="ad-add" @click="openCreate()"><i class="i-Add-User"></i> Add super-admin</button>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>
      <div class="ad-stats">
        <div class="ad-stat"><div class="ad-stat-label">Total admins</div><div class="ad-stat-value">{{ admins.length }}</div></div>
        <div class="ad-stat"><div class="ad-stat-label">Active</div><div class="ad-stat-value">{{ activeCount }}</div></div>
        <div class="ad-stat"><div class="ad-stat-label">Disabled</div><div class="ad-stat-value">{{ admins.length - activeCount }}</div></div>
      </div>

      <div class="ad-panel">
        <table class="ad-table">
          <thead>
            <tr><th>Admin</th><th>Email</th><th>Username</th><th>Status</th><th class="text-right">Actions</th></tr>
          </thead>
          <tbody>
            <tr v-for="a in admins" :key="a.id">
              <td>
                <div class="ad-person">
                  <span class="ad-avatar" :style="{ background: avatarColor(a.email) }">{{ initials(a.firstname, a.lastname) }}</span>
                  <span class="ad-name">{{ a.firstname }} {{ a.lastname }}</span>
                </div>
              </td>
              <td>{{ a.email }}</td>
              <td class="ad-dim">{{ a.username || '—' }}</td>
              <td><span class="ad-badge" :class="a.statut ? 'is-active' : 'is-off'"><span class="ad-dot"></span>{{ a.statut ? 'Active' : 'Disabled' }}</span></td>
              <td class="text-right">
                <button class="ad-ico" title="Reset password" @click="openReset(a)"><i class="i-Key"></i></button>
                <button class="ad-ico" :title="a.statut ? 'Disable' : 'Enable'" @click="toggleActive(a)"><i :class="a.statut ? 'i-Lock' : 'i-Unlock'"></i></button>
                <button class="ad-ico ad-ico--danger" title="Delete" @click="remove(a)"><i class="i-Close-Window"></i></button>
              </td>
            </tr>
            <tr v-if="!admins.length"><td colspan="5" class="ad-empty">No super-admins yet.</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Create modal -->
    <b-modal v-model="showCreate" title="Add super-admin" @ok="create" :ok-disabled="saving" ok-title="Create admin" centered>
      <b-form-group label="First name *"><b-form-input v-model="form.firstname" placeholder="Jane"/></b-form-group>
      <b-form-group label="Last name"><b-form-input v-model="form.lastname" placeholder="Doe"/></b-form-group>
      <b-form-group label="Email *"><b-form-input type="email" v-model="form.email" placeholder="admin@company.com"/></b-form-group>
      <b-form-group label="Phone"><b-form-input v-model="form.phone"/></b-form-group>
      <b-form-group label="Password * (min 8 characters)"><b-form-input type="password" v-model="form.password"/></b-form-group>
    </b-modal>

    <!-- Reset password modal -->
    <b-modal v-model="showReset" title="Reset password" @ok="doReset" :ok-disabled="saving" ok-title="Reset" centered>
      <p>Reset password for <strong>{{ resetTarget && resetTarget.email }}</strong></p>
      <b-form-group label="New password (min 8 characters)"><b-form-input type="password" v-model="resetPw"/></b-form-group>
    </b-modal>
  </div>
</template>

<script>
import axios from "axios";

export default {
  data() {
    return {
      isLoading: true,
      admins: [],
      showCreate: false,
      saving: false,
      form: { firstname: "", lastname: "", email: "", phone: "", password: "" },
      showReset: false,
      resetTarget: null,
      resetPw: "",
    };
  },
  computed: {
    activeCount() { return this.admins.filter(a => a.statut).length; },
  },
  mounted() { this.load(); },
  methods: {
    load() {
      this.isLoading = true;
      axios.get("super-admin/admins").then(({ data }) => { this.admins = data.admins || []; this.isLoading = false; })
        .catch(() => { this.isLoading = false; });
    },
    err(e) { return (e.response && e.response.data && e.response.data.message) || 'Request failed'; },
    toast(variant, msg) { this.$bvToast.toast(msg, { variant, title: variant === 'danger' ? 'Error' : 'Done', solid: true }); },
    initials(f, l) { return ((f || '?')[0] + (l ? l[0] : '')).toUpperCase(); },
    avatarColor(n) {
      const colors = ['#2f6bff', '#7c5cff', '#0ea5a5', '#17a673', '#f59e0b', '#ef4444', '#db2777'];
      let h = 0; for (const c of (n || '')) h = (h + c.charCodeAt(0)) % colors.length;
      return colors[h];
    },
    openCreate() { this.form = { firstname: "", lastname: "", email: "", phone: "", password: "" }; this.showCreate = true; },
    create(e) {
      e.preventDefault();
      this.saving = true;
      axios.post("super-admin/admins", this.form).then(() => {
        this.toast('success', 'Super-admin created'); this.showCreate = false; this.load();
      }).catch(e => this.toast('danger', this.err(e))).finally(() => { this.saving = false; });
    },
    openReset(item) { this.resetTarget = item; this.resetPw = ""; this.showReset = true; },
    doReset(e) {
      e.preventDefault();
      this.saving = true;
      axios.post(`super-admin/admins/${this.resetTarget.id}/password`, { password: this.resetPw }).then(() => {
        this.toast('success', 'Password reset'); this.showReset = false;
      }).catch(e => this.toast('danger', this.err(e))).finally(() => { this.saving = false; });
    },
    toggleActive(item) {
      axios.post(`super-admin/admins/${item.id}/active`, { statut: item.statut ? 0 : 1 }).then(() => this.load())
        .catch(e => this.toast('danger', this.err(e)));
    },
    remove(item) {
      if (!window.confirm(`Delete super-admin ${item.email}?`)) return;
      axios.delete(`super-admin/admins/${item.id}`).then(() => { this.toast('success', 'Deleted'); this.load(); })
        .catch(e => this.toast('danger', this.err(e)));
    },
  },
};
</script>

<style scoped>
.ad-wrap { color:#1f2733; }
.ad-header { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:20px; }
.ad-title { font-size:30px; font-weight:700; margin:0; letter-spacing:-.02em; }
.ad-subtitle { color:#8a94a6; margin:4px 0 0; font-size:14px; }
.ad-add { border:0; background:#2f6bff; color:#fff; font-weight:600; font-size:14px; padding:9px 16px; border-radius:10px; cursor:pointer; transition:.15s; box-shadow:0 2px 8px rgba(47,107,255,.25); }
.ad-add:hover { background:#1f52e0; }
.ad-add i { margin-right:5px; }

.ad-stats { display:grid; grid-template-columns:repeat(3,220px); gap:16px; margin-bottom:18px; }
.ad-stat { background:#fff; border:1px solid #eceef2; border-radius:12px; padding:14px 16px; box-shadow:0 1px 2px rgba(16,24,40,.04); }
.ad-stat-label { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#8a94a6; font-weight:600; }
.ad-stat-value { font-size:22px; font-weight:700; margin-top:4px; }

.ad-panel { background:#fff; border:1px solid #eceef2; border-radius:14px; box-shadow:0 1px 2px rgba(16,24,40,.04); overflow:hidden; }
.ad-table { width:100%; border-collapse:collapse; }
.ad-table th { text-align:left; font-size:11px; text-transform:uppercase; letter-spacing:.04em; color:#8a94a6; font-weight:600; padding:14px 18px; background:#fafbfc; border-bottom:1px solid #eef1f5; }
.ad-table td { padding:13px 18px; border-bottom:1px solid #f2f4f7; font-size:13px; vertical-align:middle; }
.ad-table tbody tr:hover { background:#fafbff; }
.ad-table tbody tr:last-child td { border-bottom:0; }
.ad-dim { color:#9aa3b2; }

.ad-person { display:flex; align-items:center; gap:10px; }
.ad-avatar { width:34px; height:34px; border-radius:50%; color:#fff; font-size:12px; font-weight:700; display:flex; align-items:center; justify-content:center; flex:none; }
.ad-name { font-weight:600; }

.ad-badge { display:inline-flex; align-items:center; gap:5px; font-size:11px; font-weight:700; padding:3px 10px; border-radius:20px; }
.ad-badge .ad-dot { width:6px; height:6px; border-radius:50%; background:currentColor; }
.ad-badge.is-active { background:#e7f7f0; color:#17a673; }
.ad-badge.is-off { background:#eef1f5; color:#94a3b8; }

.ad-ico { border:1px solid #e9ecf2; background:#fff; color:#64748b; width:32px; height:32px; border-radius:8px; margin-left:6px; cursor:pointer; transition:.15s; }
.ad-ico:hover { background:#f1f5ff; color:#2f6bff; border-color:#c7d2fe; }
.ad-ico--danger:hover { background:#fdeaea; color:#ef4444; border-color:#f5c2c2; }
.ad-empty { text-align:center; color:#9aa3b2; padding:30px; }

@media (max-width:760px){ .ad-stats { grid-template-columns:1fr; } }
</style>
