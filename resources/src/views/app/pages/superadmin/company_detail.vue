<template>
  <div class="main-content cd-wrap">
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <template v-else-if="company">
      <a href="#" class="cd-back" @click.prevent="$router.push('/app/super-admin/companies')">&lsaquo; Back to all sites</a>

      <!-- profile header -->
      <div class="cd-head">
        <div class="cd-avatar">{{ (company.name || '?').charAt(0).toUpperCase() }}</div>
        <div class="cd-id">
          <div class="cd-name">{{ company.name }}</div>
          <div class="cd-sub">
            <a v-if="primaryDomain" :href="'https://' + primaryDomain" target="_blank" rel="noopener" class="cd-dom">
              <i class="i-Globe"></i> {{ primaryDomain }}
            </a>
            <span v-else class="cd-dom"><i class="i-Globe"></i> {{ company.slug || 'site' }}</span>
            <span class="cd-pill cd-pill-plan">{{ company.plan || 'basic' }}</span>
            <span class="cd-pill" :class="company.is_active ? 'cd-pill-active' : 'cd-pill-susp'">
              <span class="dot"></span>{{ company.is_active ? 'Active' : 'Suspended' }}
            </span>
            <span class="cd-site-id">· Site #{{ company.id }}</span>
          </div>
        </div>
        <div class="cd-head-actions">
          <b-button variant="light" class="cd-hbtn-light" @click="impersonate"><i class="i-Administrator"></i> Impersonate</b-button>
        </div>
      </div>

      <!-- tabs -->
      <div class="cd-tabs">
        <div v-for="t in tabs" :key="t.key" class="cd-tab" :class="{ on: activeTab === t.key }" @click="activeTab = t.key">{{ t.label }}</div>
      </div>

      <!-- ============ OVERVIEW ============ -->
      <div v-show="activeTab === 'overview'">
        <div class="cd-metrics">
          <div class="cd-metric m-blue"><div class="v">#{{ company.id }}</div><div class="l">Site ID</div></div>
          <div class="cd-metric m-indigo"><div class="v">{{ company.users_count }}</div><div class="l">Users</div></div>
          <div class="cd-metric m-green"><div class="v">{{ company.products_count }}</div><div class="l">Products</div></div>
        </div>

        <div class="cd-grid3">
          <div class="cd-card">
            <h3>Subscription</h3>
            <template v-if="company.subscription">
              <div class="cd-big">
                <span class="cd-badge" :class="'cd-sub--' + company.subscription.state"><span class="dot"></span>{{ company.subscription.state }}</span>
                <span v-if="company.subscription.days_left !== null && company.subscription.days_left !== undefined" class="cd-dim">{{ subDaysLabel(company.subscription) }}</span>
              </div>
              <div class="cd-muted">{{ company.plan || 'basic' }} plan<span v-if="company.subscription.ends_at"> · expires {{ fmtDate(company.subscription.ends_at) }}</span></div>
            </template>
            <div v-else class="cd-muted">No subscription</div>
            <div class="cd-btnrow">
              <b-button size="sm" variant="primary" @click="renew"><i class="i-Repeat-2"></i> Renew / change plan</b-button>
              <b-button size="sm" variant="outline-secondary" :disabled="resyncing" @click="resyncFeatures" title="Re-apply this plan's feature set (enable plan features, disable the rest)"><i :class="resyncing ? 'i-Loading' : 'i-Gears'"></i> Re-sync plan features</b-button>
              <b-button v-if="(company.plan || 'basic') !== 'basic'" size="sm" class="cd-btn-danger" @click="cancelPlan">Cancel</b-button>
            </div>
          </div>

          <div class="cd-card">
            <h3>Storage</h3>
            <template v-if="company.storage">
              <div class="cd-big">{{ company.storage.used_human }} <span class="cd-dim">/ {{ company.storage.limit_human }}</span> <span class="cd-dim">({{ company.storage.percent }}%)</span></div>
              <div class="cd-bar"><i :class="company.storage.over_limit ? 'danger' : (company.storage.percent > 80 ? 'warn' : '')" :style="{ width: Math.min(100, Math.max(2, company.storage.percent)) + '%' }"></i></div>
            </template>
            <div class="cd-btnrow"><b-button size="sm" variant="outline-primary" @click="increaseStorage"><i class="i-Add"></i> Increase storage</b-button></div>
          </div>

          <div class="cd-card">
            <h3>Backup</h3>
            <div class="cd-big"><span class="cd-badge" :class="'cd-backup--' + company.backup_health"><span class="dot"></span>{{ backupLabel(company.backup_health) }}</span></div>
            <div class="cd-muted" v-if="company.backup_last_at">Last: {{ fmtDate(company.backup_last_at) }}</div>
            <div class="cd-muted" v-else>No backup taken yet</div>
            <div class="cd-btnrow"><b-button size="sm" variant="outline-primary" @click="openBackup"><i class="i-Data-Backup"></i> Backup now</b-button></div>
          </div>
        </div>

        <div class="cd-grid2">
          <div class="cd-card">
            <h3>Quick settings</h3>
            <div class="cd-setrow">
              <div>
                <div class="cd-qlbl">Offline selling</div>
                <div class="cd-qhint">Let this shop sell &amp; buy while offline</div>
              </div>
              <div class="cd-switch-wrap">
                <button type="button" class="cd-switch" :class="{ on: company.offline_enabled != 0 }"
                        @click="toggleOffline(company.offline_enabled == 0)" :aria-pressed="company.offline_enabled != 0">
                  <span class="cd-switch-knob"></span>
                </button>
                <span class="cd-switch-text">{{ company.offline_enabled != 0 ? 'On' : 'Off' }}</span>
              </div>
            </div>
            <div class="cd-setrow">
              <div>
                <div class="cd-qlbl">Currency</div>
                <div class="cd-qhint">The shop's selling currency</div>
              </div>
              <b-form-select size="sm" class="cd-currency" :value="currencyKey(company.currency_symbol)" :options="currencyOptions" @change="setCurrency($event)"/>
            </div>
          </div>
          <div class="cd-card">
            <h3>Customer link</h3>
            <template v-if="primaryDomain">
              <div class="cd-link-url">{{ primaryDomain }}</div>
              <div class="cd-btnrow">
                <b-button size="sm" variant="outline-primary" @click="copyLink(primaryDomain)"><i class="i-Copy"></i> Copy link</b-button>
                <b-button size="sm" variant="outline-primary" :href="'https://' + primaryDomain" target="_blank"><i class="i-Next1"></i> Open site</b-button>
              </div>
            </template>
            <div v-else class="cd-muted">No link yet — create a subdomain in the Domains tab.</div>
          </div>
        </div>
      </div>

      <!-- ============ SETTINGS ============ -->
      <div v-show="activeTab === 'settings'">
        <div class="cd-card">
          <h3>Site settings</h3>
          <b-form @submit.prevent="saveCompany">
            <b-row>
              <b-col md="6" class="mb-2"><label>Site Name *</label><b-form-input v-model="company.name" required/></b-col>
              <b-col md="6" class="mb-2"><label>Domain *</label>
                <b-form-input v-model="company.slug" required placeholder="e.g. mycompany.com or site.localhost"
                  @input="company.slug = (company.slug || '').toLowerCase().replace(/[^a-z0-9.-]/g,'')"/>
                <small class="text-muted">Full domain: <strong>{{ company.slug || 'site' }}</strong></small>
              </b-col>
              <b-col md="6" class="mb-2"><label>Email</label><b-form-input type="email" v-model="company.email"/></b-col>
              <b-col md="6" class="mb-2"><label>Phone</label><b-form-input v-model="company.phone"/></b-col>
              <b-col md="6" class="mb-2"><label>Country</label><b-form-input v-model="company.country"/></b-col>
            </b-row>
            <div class="text-right mt-2"><b-button type="submit" variant="primary" :disabled="savingDetail">Save changes</b-button></div>
          </b-form>
        </div>
      </div>

      <!-- ============ FEATURES ============ -->
      <div v-show="activeTab === 'features'">
        <div class="cd-card">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h3 class="mb-0">Feature access</h3>
            <small class="text-muted">Turn a section off to hide it from this site.</small>
          </div>
          <div v-if="loadingFeatures" class="text-muted small">Loading features…</div>
          <b-row v-else>
            <b-col md="6" v-for="f in features" :key="f.key" class="mb-1"><b-form-checkbox v-model="f.enabled" switch>{{ f.label }}</b-form-checkbox></b-col>
          </b-row>
          <div class="text-right mt-2">
            <b-button size="sm" variant="outline-primary" class="mr-2" @click="setAllFeatures(true)">Enable all</b-button>
            <b-button size="sm" variant="outline-secondary" class="mr-2" @click="setAllFeatures(false)">Disable all</b-button>
            <b-button size="sm" variant="primary" :disabled="savingFeatures || loadingFeatures" @click="saveFeatures">Save features</b-button>
          </div>
        </div>
      </div>

      <!-- ============ DOMAINS & DEVICES ============ -->
      <div v-show="activeTab === 'domains'">
        <div class="cd-card mb-3">
          <h3>Custom domains</h3>
          <div v-if="loadingDomains" class="text-muted small">Loading domains…</div>
          <table v-else-if="domains.length" class="table table-sm mb-2">
            <thead><tr><th>Domain</th><th>Type</th><th>Status</th><th class="text-right">Actions</th></tr></thead>
            <tbody>
              <tr v-for="d in domains" :key="d.id">
                <td class="align-middle text-monospace">{{ d.domain }} <b-badge v-if="d.is_primary" variant="info">primary</b-badge></td>
                <td class="align-middle">{{ d.type }}</td>
                <td class="align-middle"><b-badge :variant="d.verified_at ? 'success' : 'warning'">{{ d.verified_at ? 'verified' : 'pending' }}</b-badge></td>
                <td class="text-right align-middle">
                  <b-button v-if="!d.verified_at" size="sm" variant="outline-success" class="mr-1" @click="verifyDomain(d)">Verify (DNS)</b-button>
                  <b-button v-if="!d.verified_at" size="sm" variant="outline-secondary" class="mr-1" @click="forceVerifyDomain(d)">Mark verified (dev)</b-button>
                  <b-button size="sm" variant="outline-danger" @click="deleteDomain(d)">Delete</b-button>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-else class="text-muted small mb-2">No custom domains yet.</div>
          <b-input-group>
            <b-form-input v-model="newDomain" placeholder="e.g. company1.com"
              @input="newDomain = (newDomain || '').toLowerCase().replace(/[^a-z0-9.-]/g,'')" @keydown.enter.prevent="addDomain"/>
            <b-input-group-append><b-button variant="primary" :disabled="addingDomain || !newDomain" @click="addDomain">Add domain</b-button></b-input-group-append>
          </b-input-group>
          <div v-if="lastDns" class="mt-2 p-2 border rounded bg-light small">
            <strong>DNS records for {{ lastDns.domain }}:</strong>
            <div class="text-monospace">TXT&nbsp; @ → {{ lastDns.txt }}</div>
            <div class="text-monospace">A&nbsp;&nbsp;&nbsp; @ → {{ lastDns.a }}</div>
          </div>
        </div>

        <div class="cd-card">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h3 class="mb-0">License keys <small class="text-muted">(one key = one computer)</small></h3>
            <b-form-checkbox v-model="requireActivation" switch :disabled="savingRequireActivation" @change="toggleRequireActivation">Require activation</b-form-checkbox>
          </div>
          <div v-if="loadingKeys" class="text-muted small">Loading keys…</div>
          <template v-else>
            <div class="mb-2 small text-muted" v-if="licenseKeys.length">{{ keyCounts.total }} total · {{ keyCounts.active }} active · {{ keyCounts.unused }} unused · {{ keyCounts.blocked }} blocked</div>
            <table v-if="licenseKeys.length" class="table table-sm mb-2">
              <thead><tr><th>Key</th><th>Status</th><th>Computer</th><th>Last seen</th><th class="text-right">Actions</th></tr></thead>
              <tbody>
                <tr v-for="k in licenseKeys" :key="k.id">
                  <td class="align-middle text-monospace">{{ k.key }}</td>
                  <td class="align-middle"><b-badge :variant="k.status==='active' ? 'success' : (k.status==='blocked' ? 'danger' : 'secondary')">{{ k.status }}</b-badge></td>
                  <td class="align-middle small"><span v-if="k.device_label">{{ k.device_label }}</span><span v-else class="text-muted">—</span></td>
                  <td class="align-middle small">{{ k.last_seen_at || '—' }}</td>
                  <td class="text-right align-middle">
                    <b-button size="sm" variant="outline-secondary" class="mr-1" @click="copyKey(k)">Copy</b-button>
                    <b-button v-if="k.status!=='blocked'" size="sm" variant="outline-danger" class="mr-1" @click="blockKey(k)">Block</b-button>
                    <b-button v-else size="sm" variant="outline-success" class="mr-1" @click="unblockKey(k)">Unblock</b-button>
                    <b-button size="sm" variant="outline-danger" @click="deleteKey(k)">✕</b-button>
                  </td>
                </tr>
              </tbody>
            </table>
            <div v-else class="text-muted small mb-2">No keys generated yet.</div>
            <b-input-group style="max-width: 320px;">
              <b-form-input v-model.number="newKeyCount" type="number" min="1" max="50" style="max-width:90px;"/>
              <b-input-group-append><b-button variant="primary" :disabled="generatingKeys" @click="generateKeys">Generate key(s)</b-button></b-input-group-append>
            </b-input-group>
          </template>
        </div>

        <div class="cd-card mt-3">
          <h3>Desktop database password</h3>
          <p class="text-muted small mb-2">Locks the database inside this site's desktop app. The shop applies a change on its next sync.</p>
          <div v-if="loadingDbPw" class="text-muted small">Loading…</div>
          <template v-else>
            <div v-if="dbPw.set" class="d-flex align-items-center mb-2">
              <span class="text-monospace mr-2">{{ showDbPw ? dbPw.password : '••••••••••••••••' }}</span>
              <b-button size="sm" variant="outline-secondary" class="mr-1" @click="showDbPw = !showDbPw">{{ showDbPw ? 'Hide' : 'Show' }}</b-button>
              <b-button size="sm" variant="outline-secondary" @click="copyText(dbPw.password, 'Password copied')">Copy</b-button>
            </div>
            <b-input-group class="mb-2" style="max-width: 460px;">
              <b-form-input v-model="dbPwInput" placeholder="12-64 letters and digits" @input="dbPwInput = (dbPwInput || '').replace(/[^A-Za-z0-9]/g, '')"/>
              <b-input-group-append><b-button variant="primary" :disabled="savingDbPw || dbPwInput.length < 12" @click="saveDbPw('set')">Set</b-button></b-input-group-append>
            </b-input-group>
            <b-button size="sm" variant="outline-primary" class="mr-2" :disabled="savingDbPw" @click="saveDbPw('generate')">Generate strong password</b-button>
            <b-button v-if="dbPw.set" size="sm" variant="outline-danger" :disabled="savingDbPw" @click="saveDbPw('clear')">Remove password</b-button>
          </template>
        </div>
      </div>

      <!-- ============ USERS & SECURITY ============ -->
      <div v-show="activeTab === 'users'">
        <div class="cd-card">
          <h3>Users &amp; passwords</h3>
          <div v-if="pwLoading" class="text-center text-muted py-3">Loading users…</div>
          <div v-else-if="!pwUsers.length" class="text-center text-muted py-3">No users found for this site.</div>
          <b-list-group v-else>
            <b-list-group-item v-for="u in pwUsers" :key="u.id">
              <div class="d-flex justify-content-between align-items-center">
                <div>
                  <strong>{{ (u.firstname || '') + ' ' + (u.lastname || '') }}</strong>
                  <b-badge class="ml-1" variant="light">{{ u.role || 'no role' }}</b-badge><br>
                  <small class="text-muted">{{ u.email }}</small>
                </div>
                <b-button size="sm" variant="outline-primary" @click="pwExpanded = (pwExpanded === u.id ? null : u.id); pwValue = ''"><i class="i-Key"></i> Reset password</b-button>
              </div>
              <div v-if="pwExpanded === u.id" class="mt-2">
                <b-input-group>
                  <b-form-input type="text" v-model="pwValue" placeholder="New password (min 6 chars)" @keydown.enter.native.prevent="submitUserPassword(u)"/>
                  <b-input-group-append><b-button variant="primary" :disabled="pwSaving || (pwValue || '').length < 6" @click="submitUserPassword(u)">{{ pwSaving ? 'Saving…' : 'Save' }}</b-button></b-input-group-append>
                </b-input-group>
              </div>
            </b-list-group-item>
          </b-list-group>
        </div>
      </div>

      <!-- ============ DANGER ZONE ============ -->
      <div v-show="activeTab === 'danger'">
        <div class="cd-card cd-danger">
          <h3 class="text-danger">Danger zone</h3>
          <div class="cd-danger-row">
            <div><strong>{{ company.is_active ? 'Suspend site' : 'Activate site' }}</strong><div class="cd-muted">{{ company.is_active ? 'Blocks users from signing in until re-activated.' : 'Re-enable sign-in for this site.' }}</div></div>
            <b-button v-if="company.is_active" variant="outline-warning" @click="suspend">Suspend</b-button>
            <b-button v-else variant="outline-success" @click="activate">Activate</b-button>
          </div>
          <div class="cd-danger-row">
            <div><strong>Delete (recoverable)</strong><div class="cd-muted">Hides the site; data is retained and can be restored.</div></div>
            <b-button variant="outline-danger" @click="remove">Delete</b-button>
          </div>
          <div class="cd-danger-row" v-if="company.id !== 1">
            <div><strong>Delete permanently</strong><div class="cd-muted">Erases every record for this site. Cannot be undone.</div></div>
            <b-button variant="danger" @click="openPurge">Delete permanently</b-button>
          </div>
        </div>
      </div>
    </template>

    <!-- Shared Renew / change plan modal -->
    <renew-plan-modal ref="renewModal" @done="load" />

    <!-- Backup choice -->
    <b-modal hide-footer size="sm" id="cdBackupChoice" :title="company ? ('Backup — ' + company.name) : 'Backup'">
      <p class="small text-muted mb-3">Download this shop's database records as a <strong>.sql</strong> file, or push an <strong>encrypted</strong> copy off-site to OneDrive.</p>
      <b-button block variant="primary" class="text-left" :disabled="backupBusy" @click="doBackup('local')"><i class="i-Download mr-1"></i> Download to this computer<small class="d-block">Saves straight to your PC now.</small></b-button>

      <!-- OneDrive off-site backup -->
      <div class="mt-3 pt-3" style="border-top:1px solid #eef1f5">
        <div v-if="!onedrive.configured" class="small text-muted">
          OneDrive backups aren’t set up yet — the Microsoft credentials still need to be added on the server.
        </div>
        <template v-else>
          <div v-if="onedrive.connected" class="small text-muted mb-2">
            <span class="text-success">●</span> OneDrive connected<span v-if="onedrive.account_email"> as <strong>{{ onedrive.account_email }}</strong></span> —
            <a href="#" @click.prevent="disconnectOneDrive">Disconnect</a>
          </div>
          <b-button v-if="onedrive.connected" block variant="outline-primary" class="text-left" :disabled="onedrive.busy" @click="backupToOneDrive">
            <i class="i-Data-Backup mr-1"></i> Back up to OneDrive (encrypted)<small class="d-block">Uploads an AES-256 encrypted copy to this shop’s folder.</small>
          </b-button>
          <b-button v-else block variant="outline-primary" class="text-left" @click="connectOneDrive">
            Connect OneDrive<small class="d-block">One-time sign-in with the Techsols Microsoft account.</small>
          </b-button>
        </template>
      </div>

      <div v-if="backupBusy || onedrive.busy" class="text-center text-muted small mt-3"><i class="i-Loading"></i> Working…</div>
    </b-modal>

    <!-- Pick user to impersonate -->
    <b-modal hide-footer id="cdPickUser" :title="company ? ('Impersonate a user — ' + company.name) : 'Impersonate'">
      <p class="text-muted mb-2">Choose which user to log in as:</p>
      <b-list-group>
        <b-list-group-item v-for="u in impUsers" :key="u.id" class="d-flex justify-content-between align-items-center">
          <div><strong>{{ (u.firstname || '') + ' ' + (u.lastname || '') }}</strong> <b-badge class="ml-1" variant="light">{{ u.role || 'no role' }}</b-badge><br><small class="text-muted">{{ u.email }}</small></div>
          <b-button size="sm" variant="primary" @click="doImpersonate(u.id)">Impersonate</b-button>
        </b-list-group-item>
      </b-list-group>
    </b-modal>

    <!-- Permanent delete -->
    <b-modal hide-footer size="md" id="cdPurge" :title="company ? ('Permanently delete — ' + company.name) : 'Delete'" header-bg-variant="danger" header-text-variant="white">
      <template v-if="company">
        <b-alert show variant="danger" class="mb-3" style="font-size:13px"><strong>This cannot be undone.</strong> Every record for <strong>{{ company.name }}</strong> is permanently erased.</b-alert>
        <p class="text-muted mb-2" style="font-size:12px">Type the site's exact name to confirm:</p>
        <b-form-input v-model="purgeConfirm" :placeholder="company.name" size="sm" class="mb-3" :state="purgeConfirm ? purgeConfirm === company.name : null" @keyup.enter="purgeConfirm === company.name && confirmPurge()" autocomplete="off"/>
        <b-button variant="danger" block :disabled="purgeConfirm !== company.name || purgeBusy" @click="confirmPurge"><i :class="purgeBusy ? 'i-Loading' : 'i-Trash-withMen'" class="mr-1"></i> Permanently delete this site</b-button>
      </template>
    </b-modal>
  </div>
</template>

<script>
import axios from "axios";
import RenewPlanModal from "../../../../components/RenewPlanModal.vue";

export default {
  components: { RenewPlanModal },
  data() {
    return {
      isLoading: true,
      company: null,
      primaryDomain: null,
      platformDomain: "eliteposapp.com",
      activeTab: "overview",
      tabs: [
        { key: "overview", label: "Overview" },
        { key: "settings", label: "Settings" },
        { key: "features", label: "Features" },
        { key: "domains", label: "Domains & devices" },
        { key: "users", label: "Users & security" },
        { key: "danger", label: "Danger zone" },
      ],
      savingDetail: false,
      features: [], loadingFeatures: false, savingFeatures: false,
      domains: [], loadingDomains: false, newDomain: "", addingDomain: false, lastDns: null,
      licenseKeys: [], keyCounts: { total: 0, active: 0, unused: 0, blocked: 0 },
      requireActivation: false, savingRequireActivation: false, loadingKeys: false, generatingKeys: false, newKeyCount: 1,
      dbPw: { set: false, password: null, version: 0, applied: true }, loadingDbPw: false, savingDbPw: false, showDbPw: false, dbPwInput: "",
      pwUsers: [], pwLoading: false, pwExpanded: null, pwValue: "", pwSaving: false,
      backupBusy: false,
      onedrive: { configured: false, connected: false, account_email: null, busy: false },
      impUsers: [],
      purgeConfirm: "", purgeBusy: false,
      resyncing: false,
      currencyOptions: [{ value: "PKR", text: "PKR" }, { value: "USD", text: "$ (USD)" }],
    };
  },
  computed: {
    companyId() { return this.$route.params.id; },
  },
  mounted() {
    this.load();
    // The OneDrive connect popup postMessages back when consent finishes — refresh status then.
    this._odListener = (ev) => {
      if (ev && ev.data && ev.data.onedrive) {
        this.loadOneDrive();
        this.makeToast(ev.data.ok ? "success" : "danger", ev.data.ok ? "OneDrive connected" : "OneDrive connection failed");
      }
    };
    window.addEventListener("message", this._odListener);
  },
  beforeDestroy() { if (this._odListener) window.removeEventListener("message", this._odListener); },
  methods: {
    load() {
      this.isLoading = true;
      axios.get(`super-admin/companies/${this.companyId}/detail`).then(({ data }) => {
        this.company = data.company;
        this.primaryDomain = data.primary_domain;
        if (data.platform_domain) this.platformDomain = data.platform_domain;
        this.isLoading = false;
        this.loadFeatures();
        this.loadDomains();
        this.loadLicenseKeys();
        this.loadDbPw();
        this.loadUsers();
      }).catch((e) => { this.isLoading = false; this.makeToast("danger", this.apiError(e, "Could not load site")); });
    },
    // ---- helpers ----
    fmtDate(d) { return d ? String(d).slice(0, 10) : ""; },
    backupLabel(h) { return { completed: "Completed", running: "In progress", failed: "Failed" }[h] || "None"; },
    subDaysLabel(sub) {
      if (sub.days_left === null || sub.days_left === undefined) return "";
      if (sub.days_left < 0) return Math.abs(sub.days_left) + "d overdue";
      return sub.days_left + "d left";
    },
    apiError(e, fallback) {
      if (typeof e === "string") return e || fallback;
      const d = e && e.response && e.response.data;
      if (d) { if (d.errors) { const f = Object.values(d.errors)[0]; if (Array.isArray(f) && f.length) return f[0]; } if (d.message) return d.message; }
      if (e && e.message) return e.message;
      return fallback || "Request failed";
    },
    makeToast(variant, msg) { this.$bvToast.toast(msg, { variant, solid: true, title: "Super Admin" }); },
    // ---- subscription ----
    renew() {
      this.$refs.renewModal.open({ id: this.company.id, name: this.company.name, plan: this.company.plan, endsAt: this.company.subscription && this.company.subscription.ends_at, currency: this.company.currency_symbol });
    },
    resyncFeatures() {
      if (this.resyncing) return;
      if (!confirm(`Re-apply the "${this.company.plan || 'basic'}" plan's features to ${this.company.name}? This enables the plan's features and disables the rest (your manual Feature Control toggles are kept).`)) return;
      this.resyncing = true;
      axios.post(`super-admin/companies/${this.company.id}/resync-features`).then(({ data }) => {
        this.makeToast("success", data.message || "Features re-synced to the plan." + (data ? ` (${data.enabled} on, ${data.disabled} off)` : ""));
      }).catch(e => this.makeToast("danger", this.apiError(e))).then(() => { this.resyncing = false; });
    },
    cancelPlan() {
      if (!confirm(`Cancel ${this.company.name}'s paid plan? It will be downgraded to Basic (free) and keep working on Basic features.`)) return;
      axios.post(`super-admin/companies/${this.company.id}/cancel-subscription`).then(() => {
        this.makeToast("warning", `${this.company.name} downgraded to Basic (free).`); this.load();
      }).catch(e => this.makeToast("danger", this.apiError(e)));
    },
    // ---- storage ----
    increaseStorage() {
      const cur = this.company.storage ? Math.round(this.company.storage.limit_mb / 1024) : 5;
      const val = window.prompt(`Set storage limit for "${this.company.name}" in GB (blank = plan default):`, cur);
      if (val === null) return;
      const mb = val.trim() === "" ? null : Math.round(parseFloat(val) * 1024);
      axios.post(`super-admin/companies/${this.company.id}/storage-limit`, { storage_limit_mb: mb }).then(() => {
        this.makeToast("success", "Storage limit updated"); this.load();
      }).catch(e => this.makeToast("danger", this.apiError(e)));
    },
    // ---- backup ----
    openBackup() { this.backupBusy = false; this.loadOneDrive(); this.$bvModal.show("cdBackupChoice"); },
    doBackup(dest) {
      if (this.backupBusy) return;
      this.backupBusy = true;
      const row = this.company;
      if (dest === "local") {
        axios.post(`super-admin/backups/${row.id}/run`, { destination: "local" }, { responseType: "blob" }).then((resp) => {
          const url = URL.createObjectURL(new Blob([resp.data], { type: "application/sql" }));
          const a = document.createElement("a"); a.href = url; a.download = `backup-${row.slug || ("company-" + row.id)}.sql`;
          document.body.appendChild(a); a.click(); a.remove(); URL.revokeObjectURL(url);
          this.makeToast("success", "Backup downloaded"); this.$bvModal.hide("cdBackupChoice"); this.load();
        }).catch(e => this.makeToast("danger", this.apiError(e))).then(() => { this.backupBusy = false; });
        return;
      }
      axios.post(`super-admin/backups/${row.id}/run`, { destination: "hosting" }).then(({ data }) => {
        this.makeToast(data.success ? "success" : "warning", data.success ? "Backup saved on hosting" : "Backup failed");
        this.$bvModal.hide("cdBackupChoice"); this.load();
      }).catch(e => this.makeToast("danger", this.apiError(e))).then(() => { this.backupBusy = false; });
    },
    // ---- OneDrive off-site backup ----
    loadOneDrive() {
      axios.get("super-admin/onedrive/status").then(({ data }) => {
        this.onedrive.configured = !!data.configured;
        this.onedrive.connected = !!data.connected;
        this.onedrive.account_email = data.account_email || null;
      }).catch(() => {});
    },
    connectOneDrive() {
      // One-time OAuth consent in a popup; OneDriveAuthController postMessages back when done.
      const w = 520, h = 660;
      const left = window.screenX + (window.outerWidth - w) / 2;
      const top = window.screenY + (window.outerHeight - h) / 2;
      window.open("/super-admin/onedrive/connect", "onedrive_connect", `width=${w},height=${h},left=${left},top=${top}`);
    },
    backupToOneDrive() {
      if (this.onedrive.busy) return;
      this.onedrive.busy = true;
      axios.post(`super-admin/backups/${this.company.id}/onedrive`).then(({ data }) => {
        this.makeToast(data.success ? "success" : "warning", data.message || (data.success ? "Uploaded to OneDrive" : "Upload failed"));
        if (data.success) { this.$bvModal.hide("cdBackupChoice"); this.load(); }
      }).catch(e => this.makeToast("danger", this.apiError(e))).then(() => { this.onedrive.busy = false; });
    },
    disconnectOneDrive() {
      if (!confirm("Disconnect the OneDrive backup account? Scheduled OneDrive uploads will stop until you reconnect.")) return;
      axios.post("super-admin/onedrive/disconnect").then(() => {
        this.makeToast("warning", "OneDrive disconnected"); this.loadOneDrive();
      }).catch(e => this.makeToast("danger", this.apiError(e)));
    },
    // ---- quick settings ----
    // Map the stored symbol to a dropdown option. Only $/PKR are supported, so anything
    // else (or blank) shows as PKR rather than leaving the select empty.
    currencyKey(symbol) { return symbol === "$" ? "USD" : "PKR"; },
    setCurrency(val) {
      axios.put(`super-admin/companies/${this.company.id}/currency`, { currency: val }).then(({ data }) => {
        this.company.currency_symbol = data.currency.symbol; this.makeToast("success", data.message);
      }).catch(e => { this.makeToast("danger", this.apiError(e)); this.load(); });
    },
    toggleOffline(val) {
      const enabled = val ? 1 : 0;
      axios.post(`super-admin/companies/${this.company.id}/offline`, { offline_enabled: enabled }).then(() => {
        this.company.offline_enabled = enabled; this.makeToast(enabled ? "success" : "warning", `Offline mode ${enabled ? "enabled" : "disabled"}`);
      }).catch(e => { this.makeToast("danger", this.apiError(e)); this.load(); });
    },
    // ---- link ----
    copyLink(domain) {
      const url = "https://" + domain;
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(url).then(() => this.makeToast("success", "Link copied")).catch(() => this.makeToast("info", url));
      else this.makeToast("info", url);
    },
    // ---- settings ----
    saveCompany() {
      this.savingDetail = true;
      axios.put(`super-admin/companies/${this.company.id}`, {
        name: this.company.name, slug: this.company.slug, email: this.company.email, phone: this.company.phone, country: this.company.country,
      }).then(() => { this.savingDetail = false; this.makeToast("success", "Site updated"); this.load(); })
        .catch(e => { this.savingDetail = false; this.makeToast("danger", this.apiError(e, "Update failed")); });
    },
    // ---- features ----
    loadFeatures() {
      this.loadingFeatures = true; this.features = [];
      axios.get(`super-admin/companies/${this.company.id}/features`).then(({ data }) => { this.features = data.features || []; this.loadingFeatures = false; }).catch(() => { this.loadingFeatures = false; });
    },
    setAllFeatures(val) { this.features = this.features.map(f => ({ ...f, enabled: val })); },
    saveFeatures() {
      this.savingFeatures = true;
      const disabled = this.features.filter(f => !f.enabled).map(f => f.key);
      axios.put(`super-admin/companies/${this.company.id}/features`, { disabled }).then(() => { this.savingFeatures = false; this.makeToast("success", "Feature access updated"); })
        .catch(e => { this.savingFeatures = false; this.makeToast("danger", this.apiError(e, "Update failed")); });
    },
    // ---- domains ----
    loadDomains() {
      this.loadingDomains = true; this.domains = []; this.lastDns = null;
      axios.get(`super-admin/companies/${this.company.id}/domains`).then(({ data }) => { this.domains = data.domains || []; this.loadingDomains = false; }).catch(() => { this.loadingDomains = false; });
    },
    addDomain() {
      if (!this.newDomain) return; this.addingDomain = true;
      axios.post(`super-admin/companies/${this.company.id}/domains`, { domain: this.newDomain }).then(({ data }) => {
        this.addingDomain = false; this.newDomain = "";
        const dns = data.dns_instructions || {}; this.lastDns = { domain: data.domain.domain, txt: (dns.TXT || {}).value, a: (dns.A || {}).value };
        this.makeToast("success", data.message); this.loadDomains();
      }).catch(e => { this.addingDomain = false; this.makeToast("danger", this.apiError(e, "Could not add domain")); });
    },
    verifyDomain(d) { axios.post(`super-admin/companies/${this.company.id}/domains/${d.id}/verify`).then(({ data }) => { this.makeToast("success", data.message); this.loadDomains(); }).catch(e => this.makeToast("warning", this.apiError(e, "Verification failed"))); },
    forceVerifyDomain(d) { axios.post(`super-admin/companies/${this.company.id}/domains/${d.id}/force-verify`).then(({ data }) => { this.makeToast("success", data.message); this.loadDomains(); }).catch(e => this.makeToast("danger", this.apiError(e))); },
    deleteDomain(d) { axios.delete(`super-admin/companies/${this.company.id}/domains/${d.id}`).then(({ data }) => { this.makeToast("info", data.message); this.loadDomains(); }).catch(() => this.makeToast("danger", "Could not remove domain")); },
    // ---- license keys ----
    loadLicenseKeys() {
      this.loadingKeys = true; this.licenseKeys = [];
      axios.get(`super-admin/companies/${this.company.id}/license-keys`).then(({ data }) => {
        this.licenseKeys = data.keys || []; this.keyCounts = data.counts || { total: 0, active: 0, unused: 0, blocked: 0 }; this.requireActivation = !!data.require_activation; this.loadingKeys = false;
      }).catch((e) => { this.loadingKeys = false; if (e.response && e.response.status === 422) this.makeToast("warning", e.response.data.message); });
    },
    toggleRequireActivation(val) {
      this.savingRequireActivation = true;
      axios.post(`super-admin/companies/${this.company.id}/require-activation`, { require_activation: val ? 1 : 0 })
        .then(({ data }) => { this.savingRequireActivation = false; this.makeToast(val ? "success" : "warning", data.message); })
        .catch(e => { this.savingRequireActivation = false; this.requireActivation = !val; this.makeToast("danger", this.apiError(e)); });
    },
    generateKeys() {
      this.generatingKeys = true; const count = Math.max(1, Math.min(parseInt(this.newKeyCount, 10) || 1, 50));
      axios.post(`super-admin/companies/${this.company.id}/license-keys`, { count }).then(({ data }) => { this.generatingKeys = false; this.makeToast("success", data.message); this.loadLicenseKeys(); }).catch(e => { this.generatingKeys = false; this.makeToast("danger", this.apiError(e)); });
    },
    blockKey(k) { axios.post(`super-admin/companies/${this.company.id}/license-keys/${k.id}/block`).then(({ data }) => { this.makeToast("warning", data.message); this.loadLicenseKeys(); }).catch(() => this.makeToast("danger", "Could not block the key.")); },
    unblockKey(k) { axios.post(`super-admin/companies/${this.company.id}/license-keys/${k.id}/unblock`).then(({ data }) => { this.makeToast("success", data.message); this.loadLicenseKeys(); }).catch(() => this.makeToast("danger", "Could not unblock the key.")); },
    deleteKey(k) { axios.delete(`super-admin/companies/${this.company.id}/license-keys/${k.id}`).then(({ data }) => { this.makeToast("info", data.message); this.loadLicenseKeys(); }).catch(() => this.makeToast("danger", "Could not delete the key.")); },
    copyKey(k) { if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(k.key).then(() => this.makeToast("success", "Key copied")).catch(() => this.makeToast("info", k.key)); else this.makeToast("info", k.key); },
    // ---- desktop db password ----
    loadDbPw() {
      this.loadingDbPw = true; this.showDbPw = false; this.dbPwInput = "";
      axios.get(`super-admin/companies/${this.company.id}/desktop-db-password`).then(({ data }) => { this.dbPw = data; this.loadingDbPw = false; }).catch((e) => { this.loadingDbPw = false; if (e.response && e.response.status === 422) this.makeToast("warning", e.response.data.message); });
    },
    saveDbPw(action) {
      this.savingDbPw = true;
      const body = action === "set" ? { action, password: this.dbPwInput } : { action };
      axios.post(`super-admin/companies/${this.company.id}/desktop-db-password`, body).then(({ data }) => { this.savingDbPw = false; this.dbPw = data; this.dbPwInput = ""; this.showDbPw = action !== "clear"; this.makeToast(action === "clear" ? "warning" : "success", data.message); }).catch(e => { this.savingDbPw = false; this.makeToast("danger", this.apiError(e, "Could not save the password.")); });
    },
    copyText(text, message) { if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(() => this.makeToast("success", message)).catch(() => this.makeToast("info", text)); else this.makeToast("info", text); },
    // ---- users & passwords ----
    loadUsers() {
      this.pwLoading = true; this.pwUsers = []; this.pwExpanded = null; this.pwValue = "";
      axios.get(`super-admin/companies/${this.company.id}/users`).then(({ data }) => { this.pwUsers = data.users || []; this.pwLoading = false; }).catch(e => { this.pwLoading = false; this.makeToast("danger", this.apiError(e, "Could not load users")); });
    },
    submitUserPassword(u) {
      if ((this.pwValue || "").length < 6) { this.makeToast("warning", "Password must be at least 6 characters."); return; }
      this.pwSaving = true;
      axios.post(`super-admin/companies/${this.company.id}/users/${u.id}/reset-password`, { new_password: this.pwValue }).then(({ data }) => { this.pwSaving = false; this.pwExpanded = null; this.pwValue = ""; this.makeToast("success", (data && data.message) || "Password reset."); }).catch(e => { this.pwSaving = false; this.makeToast("danger", this.apiError(e, "Could not reset password")); });
    },
    // ---- impersonate ----
    impersonate() {
      axios.get(`super-admin/companies/${this.company.id}/users`).then(({ data }) => { this.impUsers = data.users || []; this.$bvModal.show("cdPickUser"); }).catch(e => this.makeToast("danger", this.apiError(e, "Could not load users")));
    },
    doImpersonate(userId) {
      axios.post(`/super-admin/impersonate/${this.company.id}`, { user_id: userId }, { baseURL: "" }).then(() => {
        localStorage.setItem("impersonating_company", this.company.name); this.$bvModal.hide("cdPickUser"); this.makeToast("success", `Now impersonating ${this.company.name}`); window.location.href = "/app/dashboard";
      }).catch(e => this.makeToast("danger", this.apiError(e, "Impersonate failed")));
    },
    // ---- danger ----
    suspend() { axios.post(`super-admin/companies/${this.company.id}/suspend`).then(() => { this.makeToast("warning", `${this.company.name} suspended`); this.load(); }); },
    activate() { axios.post(`super-admin/companies/${this.company.id}/activate`).then(() => { this.makeToast("success", `${this.company.name} activated`); this.load(); }); },
    remove() {
      if (!confirm(`Delete site "${this.company.name}"? Its data is retained but hidden.`)) return;
      axios.delete(`super-admin/companies/${this.company.id}`).then(() => { this.makeToast("danger", `${this.company.name} deleted`); this.$router.push("/app/super-admin/companies"); });
    },
    openPurge() { this.purgeConfirm = ""; this.$bvModal.show("cdPurge"); },
    confirmPurge() {
      if (this.purgeConfirm !== this.company.name || this.purgeBusy) return;
      this.purgeBusy = true;
      axios.delete(`super-admin/companies/${this.company.id}`, { params: { mode: "hard" }, data: { confirm: this.purgeConfirm } })
        .then(({ data }) => { this.$bvModal.hide("cdPurge"); this.makeToast("danger", (data && data.message) || `${this.company.name} permanently deleted`); this.$router.push("/app/super-admin/companies"); })
        .catch(e => this.makeToast("danger", "Permanent delete failed: " + this.apiError(e)))
        .then(() => { this.purgeBusy = false; });
    },
  },
};
</script>

<style scoped>
.cd-wrap { color:#2b2b3a; }
.cd-back { display:inline-block; font-size:13px; color:#7c5cff; margin-bottom:12px; cursor:pointer; }
.cd-back:hover { text-decoration:underline; }

.cd-head { display:flex; align-items:center; gap:18px; background:linear-gradient(120deg,#1e1b4b 0%,#4c1d95 55%,#6d28d9 100%);
  color:#fff; border-radius:16px; padding:22px 26px; margin-bottom:18px; }
.cd-avatar { width:66px; height:66px; border-radius:16px; background:rgba(255,255,255,.16); display:flex; align-items:center; justify-content:center; font-size:30px; font-weight:800; flex:0 0 auto; }
.cd-name { font-size:24px; font-weight:800; line-height:1.15; }
.cd-sub { display:flex; align-items:center; gap:10px; margin-top:6px; font-size:13px; color:rgba(255,255,255,.85); flex-wrap:wrap; }
.cd-dom { color:rgba(255,255,255,.9); text-decoration:none; display:inline-flex; align-items:center; gap:5px; }
.cd-dom:hover { color:#fff; text-decoration:underline; }
.cd-pill { display:inline-flex; align-items:center; gap:5px; font-size:11px; font-weight:700; padding:3px 10px; border-radius:20px; text-transform:capitalize; }
.cd-pill .dot { width:6px; height:6px; border-radius:50%; background:currentColor; }
.cd-pill-plan { background:#dbeafe; color:#1d4ed8; }
.cd-pill-active { background:#dcfce7; color:#15803d; }
.cd-pill-susp { background:#fee2e2; color:#b91c1c; }
.cd-site-id { color:rgba(255,255,255,.7); }
.cd-head-actions { margin-left:auto; }
.cd-head-actions .cd-hbtn-light { font-weight:600; }

.cd-tabs { display:flex; gap:4px; border-bottom:1px solid #ededf3; margin-bottom:18px; flex-wrap:wrap; }
.cd-tab { padding:11px 18px; font-size:14px; font-weight:600; color:#8a8aa0; cursor:pointer; border-bottom:2px solid transparent; }
.cd-tab.on { color:#7c5cff; border-bottom-color:#7c5cff; }
.cd-tab:hover { color:#2b2b3a; }

.cd-metrics { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; margin-bottom:18px; }
.cd-metric { background:#fff; border:1px solid #ededf3; border-radius:14px; padding:16px 18px; border-left:4px solid #ccc; }
.cd-metric .v { font-size:24px; font-weight:800; line-height:1.1; }
.cd-metric .l { font-size:12px; color:#8a8aa0; margin-top:3px; }
.cd-metric.m-blue { border-left-color:#3b82f6; } .cd-metric.m-blue .v { color:#3b82f6; }
.cd-metric.m-indigo { border-left-color:#6366f1; } .cd-metric.m-indigo .v { color:#6366f1; }
.cd-metric.m-green { border-left-color:#22c55e; } .cd-metric.m-green .v { color:#22c55e; }
.cd-metric.m-amber { border-left-color:#f59e0b; } .cd-metric.m-amber .v { color:#f59e0b; }

.cd-grid3 { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; margin-bottom:18px; }
.cd-grid2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:18px; }
.cd-card { background:#fff; border:1px solid #ededf3; border-radius:14px; padding:18px; }
.cd-card h3 { font-size:12px; text-transform:uppercase; letter-spacing:.04em; color:#8a8aa0; margin:0 0 12px; font-weight:700; }
.cd-big { font-size:16px; font-weight:700; margin-bottom:5px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.cd-muted { font-size:12px; color:#8a8aa0; margin-bottom:12px; }
.cd-dim { color:#8a8aa0; font-weight:500; font-size:13px; }
.cd-bar { height:6px; border-radius:5px; background:#eee; overflow:hidden; margin:8px 0 12px; }
.cd-bar > i { display:block; height:100%; background:#2bb673; } .cd-bar > i.warn { background:#f0a500; } .cd-bar > i.danger { background:#e8505b; }
.cd-btnrow { display:flex; gap:8px; flex-wrap:wrap; }
.cd-btn-danger { border-color:#f3b4ae !important; background:#fdecec !important; color:#b42318 !important; }
.cd-badge { display:inline-flex; align-items:center; gap:5px; font-size:11px; font-weight:700; padding:3px 10px; border-radius:20px; text-transform:capitalize; }
.cd-badge .dot { width:6px; height:6px; border-radius:50%; background:currentColor; }
.cd-sub--active { background:#e7f7f0; color:#17a673; } .cd-sub--trial { background:#e5f6f6; color:#0ea5a5; }
.cd-sub--grace { background:#fff4e5; color:#d97706; } .cd-sub--expired { background:#fdeaea; color:#ef4444; } .cd-sub--none { background:#eef1f5; color:#94a3b8; }
.cd-backup--completed { background:#e7f7f0; color:#17a673; } .cd-backup--running { background:#eaf1ff; color:#2f6bff; } .cd-backup--failed { background:#fdeaea; color:#ef4444; } .cd-backup--none { background:#eef1f5; color:#94a3b8; }
.cd-setrow { display:flex; align-items:center; justify-content:space-between; gap:16px; padding:13px 0; border-top:1px solid #f0f1f5; }
.cd-setrow:first-of-type { border-top:0; padding-top:2px; }
.cd-qlbl { font-size:13px; font-weight:700; color:#3a4149; }
.cd-qhint { font-size:11.5px; color:#8a8aa0; margin-top:2px; }
.cd-switch-wrap { display:flex; align-items:center; gap:10px; }
.cd-switch { position:relative; width:42px; height:24px; border-radius:24px; border:none; background:#d7d9e0; cursor:pointer; padding:0; transition:background .15s; flex:0 0 auto; }
.cd-switch.on { background:#7c5cff; }
.cd-switch-knob { position:absolute; top:3px; left:3px; width:18px; height:18px; border-radius:50%; background:#fff; box-shadow:0 1px 3px rgba(0,0,0,.25); transition:left .15s; }
.cd-switch.on .cd-switch-knob { left:21px; }
.cd-switch-text { font-size:13px; font-weight:600; color:#64748b; min-width:22px; }
.cd-currency { width:130px; flex:0 0 auto; }
.cd-link-url { font-family:monospace; font-size:13px; color:#7c5cff; word-break:break-all; margin-bottom:12px; }
.cd-card label { font-size:12px; font-weight:600; color:#64748b; margin-bottom:4px; }

.cd-danger { border-color:#f3b4ae; }
.cd-danger-row { display:flex; align-items:center; justify-content:space-between; gap:16px; padding:14px 0; border-top:1px solid #f4e4e2; }
.cd-danger-row:first-of-type { border-top:0; }

@media (max-width:1000px){ .cd-metrics { grid-template-columns:repeat(2,1fr); } .cd-grid3,.cd-grid2 { grid-template-columns:1fr; } }
@media (max-width:760px){
  .cd-head { flex-wrap:wrap; gap:12px; }
  .cd-head-actions { margin-left:0; }
  .cd-tabs { overflow-x:auto; flex-wrap:nowrap; -webkit-overflow-scrolling:touch; }
  .cd-tab { flex:0 0 auto; padding:11px 14px; }
  .cd-card table { display:block; overflow-x:auto; white-space:nowrap; }
  .cd-setrow { flex-wrap:wrap; }
}
</style>
