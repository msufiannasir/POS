<template>
  <div class="main-content">
    <breadcumb :page="'Sites'" :folder="'Super Admin'"/>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <b-card class="wrapper" v-if="!isLoading">
      <!-- Toolbar: search + filter (left) · My Password / Impersonation Log / Add Site (right) -->
      <div class="ss-toolbar">
        <div class="ss-toolbar-left">
          <div class="ss-search">
            <i class="i-Magnifi-Glass1 ss-search-ico"></i>
            <input v-model="search" type="text" class="ss-search-input" placeholder="Search companies…" />
          </div>
          <b-dropdown no-caret toggle-class="ss-filter-btn" menu-class="ss-filter-menu" variant="light">
            <template #button-content>
              <i class="i-Filter-2"></i> Filter <i class="i-Arrow-Down text-12"></i>
            </template>
            <b-dropdown-header>Plan</b-dropdown-header>
            <b-dropdown-item @click="planFilter=''" :active="planFilter===''">All plans</b-dropdown-item>
            <b-dropdown-item @click="planFilter='basic'" :active="planFilter==='basic'">Basic</b-dropdown-item>
            <b-dropdown-item @click="planFilter='max'" :active="planFilter==='max'">Max</b-dropdown-item>
            <b-dropdown-item @click="planFilter='pro'" :active="planFilter==='pro'">Pro</b-dropdown-item>
            <b-dropdown-divider/>
            <b-dropdown-header>Status</b-dropdown-header>
            <b-dropdown-item @click="statusFilter=''" :active="statusFilter===''">All status</b-dropdown-item>
            <b-dropdown-item @click="statusFilter='active'" :active="statusFilter==='active'">Active</b-dropdown-item>
            <b-dropdown-item @click="statusFilter='suspended'" :active="statusFilter==='suspended'">Suspended</b-dropdown-item>
          </b-dropdown>
          <span class="ss-count-pill">{{ filteredCompanies.length }} sites · {{ activeCount }} active</span>
        </div>
        <div class="ss-toolbar-right">
          <b-button @click="openOwnPassword()" variant="btn btn-outline-secondary btn-icon m-1" class="btn-rounded" title="Change your own super-admin password">
            <i class="i-Lock-2"></i> My Password
          </b-button>
          <b-button @click="$router.push('/app/super-admin/impersonation-logs')" variant="btn btn-outline-primary btn-icon m-1" class="btn-rounded" title="View impersonation audit log">
            <i class="i-Clock-3"></i> Impersonation Log
          </b-button>
          <b-button @click="openCreate()" variant="btn btn-primary btn-icon m-1" class="btn-rounded">
            <i class="i-Add"></i> Add Site
          </b-button>
        </div>
      </div>

      <!-- Clean table: Company · Plan · Usage · Status · ⋯  (click a row to expand full details) -->
      <div class="ss-table-wrap">
        <table class="ss-tbl">
          <thead>
            <tr>
              <th class="ss-th-caret"></th>
              <th>Company</th>
              <th class="ss-th-plan">Plan</th>
              <th class="ss-th-usage">Usage</th>
              <th class="ss-th-status">Status</th>
              <th class="ss-th-act"></th>
            </tr>
          </thead>
          <tbody>
            <template v-for="row in pagedCompanies">
              <!-- summary row -->
              <tr :key="row.id" class="ss-tr" :class="{ open: expandedId === row.id }">
                <td class="ss-td-caret" @click="toggleExpand(row.id)">
                  <span class="ss-caret">&#9654;</span>
                </td>
                <td>
                  <a href="#" @click.prevent="toggleExpand(row.id)" class="ss-cname" title="Click to view details">{{ row.name }}</a>
                </td>
                <td>
                  <span class="ss-badge" :class="'ss-plan--' + (row.plan || 'basic')">{{ row.plan || 'basic' }}</span>
                </td>
                <td>
                  <div class="ss-usage-main">{{ row.products_count }} items</div>
                  <template v-if="row.storage">
                    <div class="ss-usage-sub">{{ row.storage.used_human }} of {{ row.storage.limit_human }} · {{ row.storage.percent }}%</div>
                    <div class="ss-bar ss-bar--inline">
                      <div class="ss-bar-fill"
                        :class="row.storage.over_limit ? 'is-danger' : (row.storage.percent > 80 ? 'is-warn' : 'is-ok')"
                        :style="{ width: Math.min(100, Math.max(2, row.storage.percent)) + '%' }"></div>
                    </div>
                  </template>
                </td>
                <td>
                  <span class="ss-badge" :class="row.is_active ? 'ss-sub--active' : 'ss-sub--expired'">
                    <span class="ss-dot"></span>{{ row.is_active ? 'Active' : 'Suspended' }}
                  </span>
                </td>
                <td class="ss-td-act">
                  <b-dropdown right no-caret boundary="window" variant="link"
                              toggle-class="ss-dots-btn" menu-class="ss-actions-menu">
                    <template #button-content><span class="ss-dots">&#8230;</span></template>
                    <b-dropdown-item @click="openDesktopInstall(row)">
                      <i :class="desktopBusy[row.id] ? 'i-Loading' : 'i-Download'"></i> Install desktop POS
                    </b-dropdown-item>
                    <b-dropdown-item v-if="isInstallable(row)" @click="openPhone(row)">
                      <i class="i-QR-Code"></i> Connect a phone
                    </b-dropdown-item>
                    <b-dropdown-item @click="impersonate(row)">
                      <i class="i-Administrator"></i> Impersonate
                    </b-dropdown-item>
                    <b-dropdown-item @click="openUserPasswords(row)">
                      <i class="i-Key"></i> Users &amp; passwords
                    </b-dropdown-item>
                    <b-dropdown-divider/>
                    <b-dropdown-item v-if="row.is_active" @click="suspend(row)">
                      <i class="i-Lock-2"></i> Suspend
                    </b-dropdown-item>
                    <b-dropdown-item v-else @click="activate(row)">
                      <i class="i-Unlock"></i> Activate
                    </b-dropdown-item>
                    <b-dropdown-item @click="remove(row)">
                      <i class="i-Close-Window"></i> Delete (recoverable)
                    </b-dropdown-item>
                    <b-dropdown-item v-if="row.id !== 1" variant="danger" @click="openPurge(row)">
                      <i class="i-Trash-withMen"></i> Delete permanently
                    </b-dropdown-item>
                  </b-dropdown>
                </td>
              </tr>

              <!-- expanded detail panel -->
              <tr v-if="expandedId === row.id" :key="row.id + '-detail'" class="ss-detail-row">
                <td colspan="6">
                  <div class="ss-panel">
                    <!-- key metrics -->
                    <div class="ss-pstats">
                      <div class="ss-pstat"><div class="v ss-c-blue">#{{ row.id }}</div><div class="l">Site ID</div></div>
                      <div class="ss-pstat"><div class="v ss-c-indigo">{{ row.users_count }}</div><div class="l">Users</div></div>
                      <div class="ss-pstat"><div class="v ss-c-green">{{ row.products_count }}</div><div class="l">Products</div></div>
                      <div class="ss-pstat"><div class="v ss-c-amber">{{ row.sales_count }}</div><div class="l">Sales</div></div>
                    </div>

                    <!-- info cards -->
                    <div class="ss-pgrid">
                      <div class="ss-pcard">
                        <div class="ss-pcard-t">Storage</div>
                        <template v-if="row.storage">
                          <div class="ss-pcard-big">{{ row.storage.used_human }} / {{ row.storage.limit_human }} ({{ row.storage.percent }}%)</div>
                          <div class="ss-bar">
                            <div class="ss-bar-fill"
                              :class="row.storage.over_limit ? 'is-danger' : (row.storage.percent > 80 ? 'is-warn' : 'is-ok')"
                              :style="{ width: Math.min(100, Math.max(2, row.storage.percent)) + '%' }"></div>
                          </div>
                        </template>
                        <span v-else class="ss-dim ss-pcard-big">—</span>
                        <a href="#" class="ss-plink" @click.prevent="increaseStorage(row)"><i class="i-Add"></i> Increase storage</a>
                      </div>

                      <div class="ss-pcard">
                        <div class="ss-pcard-t">Backup</div>
                        <div class="ss-pcard-big">
                          <span class="ss-badge" :class="'ss-backup--' + row.backup_health">
                            <span class="ss-dot"></span>{{ backupLabel(row.backup_health) }}
                          </span>
                          <span v-if="row.backup_last_at" class="ss-pcard-note">{{ fmtDate(row.backup_last_at) }}</span>
                        </div>
                        <a href="#" class="ss-plink" @click.prevent="openBackup(row)"><i class="i-Data-Backup"></i> Backup now</a>
                      </div>

                      <div class="ss-pcard">
                        <div class="ss-pcard-t">Subscription</div>
                        <div class="ss-pcard-big">
                          <template v-if="row.subscription">
                            <span class="ss-badge" :class="'ss-sub--' + row.subscription.state">{{ row.subscription.state }}</span>
                            <span v-if="row.subscription.ends_at" class="ss-pcard-note">{{ subDaysLabel(row.subscription) }}</span>
                          </template>
                          <span v-else class="ss-dim">None</span>
                        </div>
                        <a href="#" class="ss-plink" @click.prevent="renewSubscription(row)"><i class="i-Repeat-2"></i> Renew / change plan</a>
                      </div>

                      <div class="ss-pcard">
                        <div class="ss-pcard-t">Customer link</div>
                        <template v-if="row.primary_domain">
                          <a :href="'https://' + row.primary_domain" target="_blank" rel="noopener"
                             class="ss-pcard-link" title="Open the customer's site">{{ row.primary_domain }}</a>
                          <a href="#" class="ss-plink" @click.prevent="copyLink(row.primary_domain)"><i class="i-Copy"></i> Copy link</a>
                        </template>
                        <span v-else class="ss-dim ss-pcard-big">No link yet</span>
                      </div>
                    </div>

                    <!-- per-site switches (preserved from the old Offline / Currency columns) -->
                    <div class="ss-psettings">
                      <div class="ss-pset">
                        <span class="ss-pset-lbl">Offline selling</span>
                        <b-form-checkbox switch :checked="row.offline_enabled != 0"
                          @change="toggleOffline(row, $event)"
                          title="Allow this site's users to sell/buy while offline"/>
                      </div>
                      <div class="ss-pset">
                        <span class="ss-pset-lbl">Currency</span>
                        <b-form-select size="sm" style="width:120px"
                          :value="currencyKey(row.currency_symbol)"
                          :options="currencyOptions"
                          @change="setCurrency(row, $event)"
                          title="Set this site's selling currency ($ or PKR)"/>
                      </div>
                    </div>

                    <!-- quick actions -->
                    <div class="ss-pactions">
                      <b-button size="sm" variant="primary" @click="openDetail(row)"><i class="i-Settings mr-1"></i> Manage site</b-button>
                      <b-button size="sm" variant="outline-primary" @click="openBackup(row)">Backup now</b-button>
                      <b-button size="sm" variant="outline-primary" @click="renewSubscription(row)">Renew</b-button>
                      <b-button size="sm" variant="outline-primary" @click="impersonate(row)">Impersonate</b-button>
                    </div>
                  </div>
                </td>
              </tr>
            </template>

            <tr v-if="!pagedCompanies.length">
              <td colspan="6" class="ss-empty">No companies found.</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="ss-foot">
        <span class="ss-foot-count">
          Showing {{ showingFrom }}–{{ showingTo }} of {{ filteredCompanies.length }} companies
        </span>
        <div class="ss-pager" v-if="pageCount > 1">
          <button class="ss-pg" :disabled="currentPage <= 1" @click="currentPage--" title="Previous">&lsaquo;</button>
          <button v-for="p in pageCount" :key="p" class="ss-pg" :class="{ 'is-active': p === currentPage }" @click="currentPage = p">{{ p }}</button>
          <button class="ss-pg" :disabled="currentPage >= pageCount" @click="currentPage++" title="Next">&rsaquo;</button>
        </div>
      </div>
    </b-card>

    <!-- Backup choice: save on hosting (server) OR download to this computer -->
    <b-modal hide-footer size="sm" id="backupChoice"
             :title="backupRow ? ('Backup — ' + backupRow.name) : 'Backup'">
      <p class="small text-muted mb-3">
        Back up this shop's database records as a <strong>.sql</strong> file. Choose where to keep it:
      </p>
      <b-button block variant="outline-primary" class="mb-2 text-left" :disabled="backupBusy" @click="doBackup('hosting')">
        <i class="i-Data-Backup mr-1"></i> Save on hosting
        <small class="d-block text-muted">Kept on the server — you can re-download it later.</small>
      </b-button>
      <b-button block variant="primary" class="text-left" :disabled="backupBusy" @click="doBackup('local')">
        <i class="i-Download mr-1"></i> Download to this computer
        <small class="d-block">Saves the file straight to your PC now (nothing stored on the server).</small>
      </b-button>
      <div v-if="backupBusy" class="text-center text-muted small mt-3">
        <i class="i-Loading"></i> Preparing backup…
      </div>
    </b-modal>

    <!-- Renew / change plan: pick a plan (sets the site's feature preset) + duration -->
    <b-modal hide-footer hide-header size="lg" id="renewPlanModal"
             modal-class="ss-renew-modal" body-class="ss-renew-body">
      <div class="rp-head">
        <button type="button" class="rp-x" @click="$bvModal.hide('renewPlanModal')" title="Close">&times;</button>
        <div class="rp-ic"><i class="i-Repeat-2"></i></div>
        <div>
          <div class="rp-title">Renew / change plan</div>
          <div class="rp-sub" v-if="renewRow">
            {{ renewRow.name }} &nbsp;·&nbsp; Current plan: <strong>{{ renewRow.plan || 'basic' }}</strong>
            <span v-if="renewRow.subscription && renewRow.subscription.ends_at">&nbsp;·&nbsp; expires {{ fmtDate(renewRow.subscription.ends_at) }}</span>
          </div>
        </div>
      </div>

      <div class="rp-step"><b>1.</b> Choose the plan for this site</div>
      <div class="rp-plans">
        <div v-for="p in plans" :key="p.key" class="rp-plan" :class="{ sel: renewPlan === p.key }" @click="renewPlan = p.key">
          <div v-if="renewRow && (renewRow.plan || 'basic') === p.key" class="rp-cur">CURRENT</div>
          <div v-else-if="p.key === 'max'" class="rp-ribbon">POPULAR</div>
          <div class="rp-phead">
            <span class="rp-radio"><i v-if="renewPlan === p.key" class="i-Yes"></i></span>
            <div class="rp-pname">{{ p.name }}</div>
          </div>
          <div class="rp-specs" v-if="planSpecs[p.key]">
            <span class="rp-chip">{{ planSpecs[p.key].seats }}</span>
            <span class="rp-chip">{{ planSpecs[p.key].storage }}</span>
            <span class="rp-chip">{{ planSpecs[p.key].backup }}</span>
          </div>
          <ul class="rp-feat">
            <li v-for="(f,i) in p.included" :key="'i'+i" class="ok"><i class="i-Yes"></i>{{ f }}</li>
            <li v-for="(f,i) in p.excluded" :key="'x'+i" class="no"><i class="i-Close"></i>{{ f }}</li>
          </ul>
        </div>
      </div>

      <div class="rp-step"><b>2.</b> Billing period</div>
      <div class="rp-period">
        <div v-for="m in [1,3,6,12]" :key="m" class="rp-per" :class="{ sel: renewMonths === m }" @click="renewMonths = m">
          {{ m }} month<span v-if="m > 1">s</span>
        </div>
      </div>

      <div class="rp-summary">
        <i class="i-Calendar-4"></i>
        <div>
          Set <strong>{{ renewPlanName }}</strong> for <strong>{{ renewMonths }} month<span v-if="renewMonths > 1">s</span></strong>
          <span v-if="renewExpiryPreview">&nbsp;·&nbsp; new expiry <strong>{{ renewExpiryPreview }}</strong></span>
        </div>
      </div>
      <div class="rp-warn" v-if="renewRow && renewPlan !== (renewRow.plan || 'basic')">
        <i class="i-Danger"></i>
        <div>This sets the site's features to <strong>exactly the {{ renewPlanName }} plan</strong> — features in the plan turn <strong>on</strong>, anything not in it turns <strong>off</strong>. You can fine-tune later in <strong>Feature Control</strong>.</div>
      </div>

      <div class="rp-foot">
        <b-button variant="outline-secondary" @click="$bvModal.hide('renewPlanModal')" :disabled="renewBusy">Cancel</b-button>
        <b-button variant="primary" :disabled="renewBusy || !renewPlan" @click="confirmRenew">
          <i :class="renewBusy ? 'i-Loading' : 'i-Yes'" class="mr-1"></i>{{ renewBusy ? 'Applying…' : 'Apply plan & renew' }}
        </b-button>
      </div>
    </b-modal>

    <!-- Install / Download the POS app (super-admin only — this whole page is super-admin) -->
    <b-modal hide-footer size="md" id="installModal"
      :title="'Install POS' + (installRow ? ' — ' + installRow.name : '')">
      <template v-if="installRow && installRow.primary_domain">
        <p style="font-size:13px" class="mb-3">
          Install this site's POS as an app on the shop's computer. The device needs internet
          <strong>once</strong> to install; after that it runs <strong>offline</strong> and
          syncs automatically whenever it's online.
        </p>
        <div class="text-center mb-3">
          <img v-if="qrImageUrl" :src="qrImageUrl" width="160" height="160"
            alt="Install QR" class="d-inline-block p-2 bg-white rounded border"/>
          <div class="text-muted" style="font-size:11px">Scan to open on the shop device</div>
        </div>
        <label class="text-muted mb-1" style="font-size:12px">Install link</label>
        <div class="d-flex align-items-center mb-3">
          <b-form-input readonly :value="installUrl" size="sm" class="text-monospace"/>
          <b-button size="sm" variant="outline-primary" class="ml-2"
            @click="copyLink(installRow.primary_domain)">Copy</b-button>
        </div>
        <ol class="pl-3" style="font-size:13px">
          <li>On the shop's PC (with internet), open the link above.</li>
          <li>Log in, then <strong>Install the app</strong> (browser menu → "Install app", or the
            install icon in the address bar).</li>
          <li>It opens in its own window and keeps working offline afterward.</li>
        </ol>
        <b-button v-if="pwaInstallable" variant="primary" block @click="installHere">
          <i class="i-Download mr-1"></i> Install now on this device
        </b-button>
        <small v-else class="text-muted d-block text-center">
          Open the link on the device you want to install on, then use the browser's Install option.
        </small>
      </template>
      <template v-else>
        <p class="text-muted mb-0">
          This site has no link yet. Create its subdomain first (see the <strong>Customer Link</strong>
          column), then install.
        </p>
      </template>
    </b-modal>

    <!-- Connect a phone: install the slim scanner app on a phone via QR/link (Phase 1) -->
    <b-modal hide-footer size="md" id="phoneModal" @hidden="pairingToken = ''"
      :title="'Connect a phone' + (phoneRow ? ' — ' + phoneRow.name : '')">
      <template v-if="phoneUrl">
        <p style="font-size:13px" class="mb-3">
          Scan this with the phone's camera to open the scanner app, then use the browser's
          <strong>Add to Home screen</strong> / <strong>Install app</strong> option to install it.
        </p>
        <div class="text-center mb-3">
          <qrcode-vue :value="phoneUrl" :size="180" level="M"
            class="d-inline-block p-2 bg-white rounded border" />
          <div class="text-muted" style="font-size:11px">Scan to open the scanner on the phone</div>
        </div>
        <label class="text-muted mb-1" style="font-size:12px">Phone link</label>
        <div class="d-flex align-items-center mb-2">
          <b-form-input readonly :value="phoneUrl" size="sm" class="text-monospace" />
          <b-button size="sm" variant="outline-primary" class="ml-2" @click="copyText(phoneUrl)">Copy</b-button>
        </div>
        <hr class="my-3" />
        <label class="text-muted mb-1" style="font-size:12px">Log this phone in to {{ phoneRow.name }}</label>
        <div v-if="!pairingToken" class="mb-2">
          <b-button size="sm" variant="primary" :disabled="pairingBusy" @click="generatePairing">
            <i :class="pairingBusy ? 'i-Loading' : 'i-QR-Code'" class="mr-1"></i> Generate pairing QR
          </b-button>
          <div class="text-muted mt-1" style="font-size:11px">
            A secure one-time code the phone scans to log in to this shop.
          </div>
        </div>
        <div v-else class="text-center mb-2">
          <qrcode-vue :value="pairingUrl" :size="180" level="M"
            class="d-inline-block p-2 bg-white rounded border" />
          <div class="text-muted" style="font-size:11px">
            Scan with the phone to log it in.
          </div>
          <b-button size="sm" variant="outline-primary" class="mt-2" :disabled="pairingBusy" @click="generatePairing">
            Regenerate
          </b-button>
        </div>
        <small class="text-muted d-block">
          Once paired, the phone can send scanned items to the bill open on the till, or ring up a cash sale itself.
        </small>

        <hr class="my-3" />
        <label class="text-muted mb-1" style="font-size:12px">Paired phones</label>
        <div v-if="devicesBusy && !pairedDevices.length" class="text-muted small">Loading…</div>
        <div v-else-if="!pairedDevices.length" class="text-muted small">No phones paired yet.</div>
        <table v-else class="table table-sm mb-0">
          <tbody>
            <tr v-for="d in pairedDevices" :key="d.id">
              <td class="align-middle">
                <div style="font-size:13px">
                  {{ d.device_label || 'Phone' }}
                  <span v-if="d.status !== 'active'" class="badge badge-secondary ml-1">revoked</span>
                </div>
                <small class="text-muted">last seen {{ fmtSeen(d.last_seen_at) }}</small>
              </td>
              <td class="align-middle text-right">
                <b-button v-if="d.status === 'active'" size="sm" variant="outline-danger"
                  :disabled="devicesBusy" @click="revokeDevice(d.id)">Revoke</b-button>
              </td>
            </tr>
          </tbody>
        </table>
      </template>
      <template v-else>
        <p class="text-muted mb-0">
          This site has no link yet. Create its subdomain first (see the <strong>Customer Link</strong>
          column), then connect a phone.
        </p>
      </template>
    </b-modal>

    <!-- Desktop POS install: shared Engine (once) + this site's Data pack (seconds) -->
    <b-modal hide-footer size="md" id="desktopModal" @hidden="stopFullPoll"
      :title="'Install Desktop POS' + (desktopRow ? ' — ' + desktopRow.name : '')">
      <p style="font-size:13px" class="mb-3">
        One file installs everything for
        <strong>{{ desktopRow ? desktopRow.name : 'this site' }}</strong> — the app, its database
        and this site's data. After install it runs fully offline and syncs to the cloud when
        online. It opens <strong>only {{ desktopRow ? desktopRow.name : 'this site' }}</strong>.
      </p>

      <!-- Single all-in-one installer for THIS site -->
      <div class="border rounded p-3">
        <div class="d-flex align-items-center mb-1">
          <span class="badge badge-primary mr-2"><i class="i-Download"></i></span>
          <strong style="font-size:13px">{{ desktopRow ? desktopRow.name : 'This site' }} — Desktop Installer</strong>
          <span class="ml-auto" style="font-size:11px"
            :class="full.state === 'ready' ? 'text-success' : 'text-muted'">
            {{ fullLabel }}
          </span>
        </div>
        <p class="text-muted mb-2" style="font-size:12px">
          One ~200&nbsp;MB file — install it, launch, and log in. No separate engine step.
        </p>
        <!-- While building: live timer (auto-flips to Download when ready, no re-click) -->
        <div v-if="full.state === 'building'" class="text-center p-2" style="font-size:13px">
          <b-spinner small variant="primary" class="mr-2"></b-spinner>
          <strong>Building {{ desktopRow ? desktopRow.name : 'this site' }}'s installer…</strong>
          <div class="text-muted" style="font-size:11px">
            Takes about 12&nbsp;minutes<span v-if="fullElapsed"> — {{ fullElapsed }} elapsed</span>.
            It becomes downloadable automatically; you can close this and come back.
          </div>
        </div>
        <!-- Windows-only: the live cloud is Linux and cannot compile a Windows .exe. Show clear
             guidance (the exact command to run on the Windows build machine) instead of a
             broken-looking "Build failed" that re-triggers a doomed build. -->
        <div v-else-if="full.state === 'windows_only'" class="rounded p-2"
             style="font-size:12px; background:#f3f1fb; border:1px solid #e2ddf5; color:#4b4760">
          <div class="mb-1"><i class="i-Windows-2 mr-1"></i><strong>Built on the Windows machine</strong></div>
          <div class="mb-2">The installer is compiled on the Windows build PC, then it appears here to download.
            On that PC, run:</div>
          <code class="d-block p-2 mb-1" style="background:#fff;border:1px solid #e2ddf5;border-radius:6px;user-select:all">
            php artisan site:publish-installer {{ desktopRow ? desktopRow.id : '' }}
          </code>
          <div class="text-muted" style="font-size:11px">This cloud server is Linux and can't build a Windows .exe — this is expected, not an error.</div>
        </div>
        <b-button v-else size="sm" block :variant="full.state === 'ready' ? 'primary' : 'outline-primary'"
          :disabled="fullBusy" @click="fullAction">
          <i :class="fullBusy ? 'i-Loading' : 'i-Download'" class="mr-1"></i>
          <template v-if="full.state === 'ready'">Download Installer ({{ full.size_mb || '~200' }} MB)</template>
          <template v-else-if="full.state === 'error'">Build failed — retry</template>
          <template v-else>Build this site's installer (~12 min)</template>
        </b-button>
        <!-- Regenerate: rebuild with the LATEST site data / app version. -->
        <a v-if="full.state === 'ready'" href="#" class="d-block text-center mt-2 text-muted"
          style="font-size:11px" @click.prevent="regenerateFull">
          <i class="i-Repeat-2"></i> Rebuild with the latest data
        </a>
      </div>
    </b-modal>

    <!-- Permanent delete (hard purge) — danger, typed-name confirmation -->
    <b-modal hide-footer size="md" id="purgeModal"
      :title="'Permanently delete' + (purgeRow ? ' — ' + purgeRow.name : '')"
      header-bg-variant="danger" header-text-variant="white">
      <template v-if="purgeRow">
        <b-alert show variant="danger" class="mb-3" style="font-size:13px">
          <strong>This cannot be undone.</strong> Every record for
          <strong>{{ purgeRow.name }}</strong> — products, sales, purchases, users, settings,
          domains, HRM, everything — is permanently erased from the database.
        </b-alert>
        <p class="text-muted mb-2" style="font-size:12px">
          A backup is written to <code>deploy/backups/</code> first, but recovery is manual.
          To confirm, type the site's exact name below:
        </p>
        <b-form-input v-model="purgeConfirm" :placeholder="purgeRow.name" size="sm"
          class="mb-3" :state="purgeConfirm ? purgeConfirm === purgeRow.name : null"
          @keyup.enter="purgeConfirm === purgeRow.name && confirmPurge()" autocomplete="off"/>
        <b-button variant="danger" block :disabled="purgeConfirm !== purgeRow.name || purgeBusy"
          @click="confirmPurge">
          <i :class="purgeBusy ? 'i-Loading' : 'i-Trash-withMen'" class="mr-1"></i>
          Permanently delete this site
        </b-button>
        <b-button variant="outline-secondary" size="sm" block class="mt-2"
          @click="$bvModal.hide('purgeModal')">Cancel</b-button>
      </template>
    </b-modal>

    <!-- Create company wizard: Details -> Plan -> Backup -->
    <validation-observer ref="createCompany">
      <b-modal hide-footer size="lg" id="createCompany" title="Create Site" body-class="cw-body">

        <!-- Stepper -->
        <div class="cw-steps">
          <div class="cw-step" :class="{ active: wizardStep===1, done: wizardStep>1 }">
            <span class="cw-dot">1</span><span class="cw-lbl">Details</span>
          </div>
          <div class="cw-bar" :class="{ done: wizardStep>1 }"></div>
          <div class="cw-step" :class="{ active: wizardStep===2, done: wizardStep>2 }">
            <span class="cw-dot">2</span><span class="cw-lbl">Plan</span>
          </div>
          <div class="cw-bar" :class="{ done: wizardStep>2 }"></div>
          <div class="cw-step" :class="{ active: wizardStep===3 }">
            <span class="cw-dot">3</span><span class="cw-lbl">Backup</span>
          </div>
        </div>

        <b-form @submit.prevent="wizardStep<3 ? wizardNext() : null">

          <!-- STEP 1 — shop + owner details -->
          <div v-show="wizardStep===1">
            <b-row>
              <b-col md="12" class="mb-2">
                <label>Site Name *</label>
                <b-form-input v-model="form.company_name" placeholder="e.g. Zainab Traders"/>
              </b-col>
              <b-col md="12" class="mb-2">
                <label>Domain</label>
                <b-form-input v-model="form.domain" placeholder="e.g. mycompany.com or shop.localhost"
                  @input="form.domain = (form.domain || '').toLowerCase().replace(/[^a-z0-9.-]/g,'')"/>
                <small class="text-muted">
                  Leave blank to auto-generate. This site will be reachable at
                  <strong>{{ form.domain ? form.domain : ('yoursite.' + platformDomain) }}</strong>
                </small>
              </b-col>
              <b-col md="6" class="mb-2">
                <label>Owner Email *</label>
                <b-form-input type="email" v-model="form.owner_email"/>
              </b-col>
              <b-col md="6" class="mb-2">
                <label>Phone *</label>
                <b-form-input v-model="form.company_phone" placeholder="e.g. 03001234567"
                  @input="form.company_phone = (form.company_phone || '').replace(/[^0-9+ -]/g,'')"/>
              </b-col>
              <b-col md="6" class="mb-2">
                <label>Owner First Name</label>
                <b-form-input v-model="form.owner_firstname"/>
              </b-col>
              <b-col md="6" class="mb-2">
                <label>Owner Last Name</label>
                <b-form-input v-model="form.owner_lastname"/>
              </b-col>
              <b-col md="12" class="mb-2">
                <label>Owner Password *</label>
                <b-form-input type="password" v-model="form.owner_password" placeholder="At least 8 characters"/>
              </b-col>
            </b-row>
          </div>

          <!-- STEP 2 — choose a plan + trial -->
          <div v-show="wizardStep===2">
            <p class="cw-hint">Choose the plan for this shop. It sets which features are turned on (you can change them later in Feature Control).</p>
            <div class="cw-plans">
              <div v-for="p in plans" :key="p.key" class="cw-plan"
                   :class="{ selected: selectedPlan===p.key }" @click="selectPlan(p.key)">
                <div v-if="p.key==='max'" class="cw-ribbon">Popular</div>
                <div class="cw-plan-head">
                  <span class="cw-radio"><i v-if="selectedPlan===p.key" class="i-Yes"></i></span>
                  <div>
                    <div class="cw-plan-name">{{ p.name }}</div>
                    <div class="cw-plan-price">{{ p.price }}</div>
                  </div>
                </div>
                <div class="cw-plan-tag">{{ p.tagline }}</div>
                <ul class="cw-feat">
                  <li v-for="(f,i) in p.included" :key="'i'+i" class="ok"><i class="i-Yes"></i>{{ f }}</li>
                  <li v-for="(f,i) in p.excluded" :key="'x'+i" class="no"><i class="i-Close"></i>{{ f }}</li>
                </ul>
              </div>
            </div>
            <label class="cw-trial">
              <input type="checkbox" v-model="isTrial"/>
              <span><strong>Start as a trial period</strong> — the shop gets full access to this plan for a limited time, then is reminded to subscribe.</span>
            </label>
          </div>

          <!-- STEP 3 — backup setup -->
          <div v-show="wizardStep===3">
            <p class="cw-hint">Backups for the <strong>{{ selectedPlanObj.name }}</strong> plan:</p>
            <div class="cw-backup">
              <i class="i-Data-Backup"></i>
              <div>
                <div class="cw-backup-mode">{{ selectedPlanObj.backup }}</div>
                <div class="cw-backup-sub">These backups run automatically for this plan — nothing to configure on the shop side.</div>
              </div>
            </div>

            <div class="cw-onedrive">
              <label class="mb-1"><strong>OneDrive folder (optional)</strong></label>
              <b-form-input v-model="onedriveFolder" placeholder="e.g. C:\Users\Shop\OneDrive\TechsolsPOS-Backups"/>
              <small class="text-muted">
                On a desktop shop with OneDrive installed, point backups at a folder inside OneDrive and they upload to the cloud automatically.
                Leave blank to use the default local backup folder.
              </small>
            </div>

            <div class="cw-summary">
              <div><span>Site</span><strong>{{ form.company_name || '—' }}</strong></div>
              <div><span>Plan</span><strong>{{ selectedPlanObj.name }}</strong></div>
              <div><span>Mode</span><strong>{{ isTrial ? 'Trial' : 'Subscription (1 month)' }}</strong></div>
            </div>
          </div>

          <!-- Footer nav -->
          <div class="cw-nav">
            <b-button v-if="wizardStep>1" variant="outline-secondary" @click="wizardBack" :disabled="submitting">Back</b-button>
            <span class="cw-nav-spacer"></span>
            <b-button v-if="wizardStep<3" type="button" variant="primary" @click="wizardNext">Next</b-button>
            <b-button v-else type="button" variant="success" :disabled="submitting" @click="createCompany">
              <i class="i-Add mr-1"></i>{{ submitting ? 'Creating…' : 'Create Site' }}
            </b-button>
          </div>
        </b-form>
      </b-modal>
    </validation-observer>

    <!-- Pick which user to impersonate (shown when a company has >1 user) -->
    <b-modal hide-footer id="pickUser" :title="impCompany ? ('Impersonate a user — ' + impCompany.name) : 'Impersonate'">
      <p class="text-muted mb-2">This site has multiple users. Choose which one to log in as:</p>
      <b-list-group>
        <b-list-group-item v-for="u in impUsers" :key="u.id"
          class="d-flex justify-content-between align-items-center">
          <div>
            <strong>{{ (u.firstname || '') + ' ' + (u.lastname || '') }}</strong>
            <b-badge class="ml-1" variant="light">{{ u.role || 'no role' }}</b-badge><br>
            <small class="text-muted">{{ u.email }}</small>
          </div>
          <b-button size="sm" variant="primary" @click="doImpersonate(impCompany.id, u.id, impCompany.name)">
            Impersonate
          </b-button>
        </b-list-group-item>
      </b-list-group>
    </b-modal>

    <!-- Users & passwords: reset any user's password for a company -->
    <b-modal hide-footer id="userPasswords" :title="pwCompany ? ('Users & passwords — ' + pwCompany.name) : 'Users & passwords'">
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
            <b-button size="sm" variant="outline-primary" @click="pwExpanded = (pwExpanded === u.id ? null : u.id); pwValue = ''">
              <i class="i-Key"></i> Reset password
            </b-button>
          </div>
          <div v-if="pwExpanded === u.id" class="mt-2">
            <b-input-group>
              <b-form-input type="text" v-model="pwValue" placeholder="New password (min 6 chars)"
                            @keydown.enter.native.prevent="submitUserPassword(u)"></b-form-input>
              <b-input-group-append>
                <b-button variant="primary" :disabled="pwSaving || (pwValue || '').length < 6" @click="submitUserPassword(u)">
                  {{ pwSaving ? 'Saving…' : 'Save' }}
                </b-button>
              </b-input-group-append>
            </b-input-group>
            <small class="text-muted">The user can sign in with this new password right away (online). Offline desktop installs keep their old password until re-provisioned.</small>
          </div>
        </b-list-group-item>
      </b-list-group>
    </b-modal>

    <!-- Change the super-admin's OWN password -->
    <b-modal hide-footer id="ownPassword" title="Change my password">
      <b-form-group label="Current password">
        <b-form-input type="password" v-model="ownPw.current" placeholder="Current password" autocomplete="current-password"></b-form-input>
      </b-form-group>
      <b-form-group label="New password">
        <b-form-input type="password" v-model="ownPw.next" placeholder="New password (min 6 chars)" autocomplete="new-password"
                      @keydown.enter.native.prevent="submitOwnPassword"></b-form-input>
      </b-form-group>
      <div class="text-right">
        <b-button variant="secondary" class="mr-2" @click="$bvModal.hide('ownPassword')">Cancel</b-button>
        <b-button variant="primary" :disabled="ownPwSaving || !ownPw.current || (ownPw.next || '').length < 6" @click="submitOwnPassword">
          {{ ownPwSaving ? 'Saving…' : 'Change password' }}
        </b-button>
      </div>
    </b-modal>

    <!-- Company detail / edit (click the company name) -->
    <b-modal hide-footer hide-header id="companyDetail" size="lg"
             modal-class="ss-detail-modal" body-class="ss-detail-body">
      <!-- Professional profile header -->
      <div class="ss-dh">
        <button type="button" class="ss-dh-close" @click="$bvModal.hide('companyDetail')" title="Close">&times;</button>
        <div class="ss-dh-avatar">{{ (detail.name || '?').charAt(0).toUpperCase() }}</div>
        <div class="ss-dh-id">
          <div class="ss-dh-name">{{ detail.name || 'Site detail' }}</div>
          <a v-if="detail.primary_domain" :href="'https://' + detail.primary_domain" target="_blank" rel="noopener" class="ss-dh-sub">
            <i class="i-Globe"></i> <span>{{ detail.primary_domain }}</span>
          </a>
          <div v-else class="ss-dh-sub"><i class="i-Globe"></i> <span>{{ detail.slug || 'site' }}</span></div>
        </div>
        <div class="ss-dh-badges">
          <span class="ss-badge" :class="'ss-plan--' + (detail.plan || 'basic')">{{ detail.plan || 'basic' }}</span>
          <span class="ss-badge" :class="detail.is_active ? 'ss-sub--active' : 'ss-sub--expired'">
            <span class="ss-dot"></span>{{ detail.is_active ? 'Active' : 'Suspended' }}
          </span>
        </div>
      </div>

      <!-- Key metrics -->
      <div class="ss-metrics">
        <div class="ss-metric ss-m-blue">
          <div class="ss-metric-val">#{{ detail.id }}</div><div class="ss-metric-lbl">Site ID</div>
        </div>
        <div class="ss-metric ss-m-indigo">
          <div class="ss-metric-val">{{ detail.users_count }}</div><div class="ss-metric-lbl">Users</div>
        </div>
        <div class="ss-metric ss-m-green">
          <div class="ss-metric-val">{{ detail.products_count }}</div><div class="ss-metric-lbl">Products</div>
        </div>
        <div class="ss-metric ss-m-amber">
          <div class="ss-metric-val">{{ detail.sales_count }}</div><div class="ss-metric-lbl">Sales</div>
        </div>
      </div>

      <div class="ss-dsec-title">Site settings</div>
      <!-- editable fields -->
      <b-form @submit.prevent="saveCompany">
        <b-row>
          <b-col md="6" class="mb-2"><label>Site Name *</label>
            <b-form-input v-model="detail.name" required/></b-col>
          <b-col md="6" class="mb-2"><label>Domain *</label>
            <b-form-input v-model="detail.slug" required placeholder="e.g. mycompany.com or site.localhost"
              @input="detail.slug = (detail.slug || '').toLowerCase().replace(/[^a-z0-9.-]/g,'')"/>
            <small class="text-muted">Full domain: <strong>{{ detail.slug || 'site' }}</strong></small>
          </b-col>
          <b-col md="6" class="mb-2"><label>Email</label>
            <b-form-input type="email" v-model="detail.email"/></b-col>
          <b-col md="6" class="mb-2"><label>Phone</label>
            <b-form-input v-model="detail.phone"/></b-col>
          <b-col md="6" class="mb-2"><label>Country</label>
            <b-form-input v-model="detail.country"/></b-col>
        </b-row>
        <div class="text-right mt-2">
          <b-button variant="secondary" class="mr-2" @click="$bvModal.hide('companyDetail')">Close</b-button>
          <b-button type="submit" variant="primary" :disabled="savingDetail">Save changes</b-button>
        </div>
      </b-form>

      <hr>
      <!-- Per-company feature access (enable/disable sidebar sections) -->
      <div class="mt-2">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="mb-0">Feature access</h6>
          <small class="text-muted">Turn a section off to hide it from this site.</small>
        </div>
        <div v-if="loadingFeatures" class="text-muted small">Loading features…</div>
        <b-row v-else>
          <b-col md="6" v-for="f in features" :key="f.key" class="mb-1">
            <b-form-checkbox v-model="f.enabled" switch>{{ f.label }}</b-form-checkbox>
          </b-col>
        </b-row>
        <div class="text-right mt-2">
          <b-button size="sm" variant="outline-primary" class="mr-2" @click="setAllFeatures(true)">Enable all</b-button>
          <b-button size="sm" variant="outline-secondary" class="mr-2" @click="setAllFeatures(false)">Disable all</b-button>
          <b-button size="sm" variant="primary" :disabled="savingFeatures || loadingFeatures" @click="saveFeatures">Save features</b-button>
        </div>
      </div>

      <hr>
      <!-- Custom domains: attach a customer's own domain to this company -->
      <div class="mt-2">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="mb-0">Custom domains</h6>
          <small class="text-muted">Attach a customer's own domain; verify to activate tenant routing.</small>
        </div>
        <div v-if="loadingDomains" class="text-muted small">Loading domains…</div>
        <table v-else-if="domains.length" class="table table-sm mb-2">
          <thead><tr><th>Domain</th><th>Type</th><th>Status</th><th class="text-right">Actions</th></tr></thead>
          <tbody>
            <tr v-for="d in domains" :key="d.id">
              <td class="align-middle text-monospace">{{ d.domain }}
                <b-badge v-if="d.is_primary" variant="info">primary</b-badge></td>
              <td class="align-middle">{{ d.type }}</td>
              <td class="align-middle">
                <b-badge :variant="d.verified_at ? 'success' : 'warning'">{{ d.verified_at ? 'verified' : 'pending' }}</b-badge>
              </td>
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
            @input="newDomain = (newDomain || '').toLowerCase().replace(/[^a-z0-9.-]/g,'')"
            @keydown.enter.prevent="addDomain"/>
          <b-input-group-append>
            <b-button variant="primary" :disabled="addingDomain || !newDomain" @click="addDomain">Add domain</b-button>
          </b-input-group-append>
        </b-input-group>

        <div v-if="lastDns" class="mt-2 p-2 border rounded bg-light small">
          <strong>DNS records to create for {{ lastDns.domain }}:</strong>
          <div class="text-monospace">TXT&nbsp; @ → {{ lastDns.txt }}</div>
          <div class="text-monospace">A&nbsp;&nbsp;&nbsp; @ → {{ lastDns.a }}</div>
          <div class="text-muted">Point the domain's A record at your server, then click <em>Verify (DNS)</em>. (Locally, use <em>Mark verified (dev)</em>.)</div>
        </div>
      </div>

      <hr>
      <!-- Per-site + per-device license keys: one key activates on ONE computer; block to lock it. -->
      <div class="mt-2">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="mb-0">License keys <small class="text-muted">(one key = one computer)</small></h6>
          <b-form-checkbox v-model="requireActivation" switch :disabled="savingRequireActivation"
            @change="toggleRequireActivation">
            Require activation
          </b-form-checkbox>
        </div>
        <p class="text-muted small mb-2" v-if="!requireActivation">
          Licensing is <strong>off</strong> for this site — installs run without a key. Turn it on, then
          generate a key for each computer. Block a key to stop that computer's POS (takes effect when it's online).
        </p>

        <div v-if="loadingKeys" class="text-muted small">Loading keys…</div>
        <template v-else>
          <div class="mb-2 small text-muted" v-if="licenseKeys.length">
            {{ keyCounts.total }} total · {{ keyCounts.active }} active · {{ keyCounts.unused }} unused ·
            {{ keyCounts.blocked }} blocked
          </div>
          <table v-if="licenseKeys.length" class="table table-sm mb-2">
            <thead><tr><th>Key</th><th>Status</th><th>Computer</th><th>Last seen</th><th class="text-right">Actions</th></tr></thead>
            <tbody>
              <tr v-for="k in licenseKeys" :key="k.id">
                <td class="align-middle text-monospace">{{ k.key }}</td>
                <td class="align-middle">
                  <b-badge :variant="k.status==='active' ? 'success' : (k.status==='blocked' ? 'danger' : 'secondary')">{{ k.status }}</b-badge>
                </td>
                <td class="align-middle small">
                  <span v-if="k.device_label">{{ k.device_label }}</span>
                  <span v-else class="text-muted">—</span>
                </td>
                <td class="align-middle small">{{ k.last_seen_at || '—' }}</td>
                <td class="text-right align-middle">
                  <b-button size="sm" variant="outline-secondary" class="mr-1" @click="copyKey(k)" title="Copy key">Copy</b-button>
                  <b-button v-if="k.status!=='blocked'" size="sm" variant="outline-danger" class="mr-1" @click="blockKey(k)">Block</b-button>
                  <b-button v-else size="sm" variant="outline-success" class="mr-1" @click="unblockKey(k)">Unblock</b-button>
                  <b-button size="sm" variant="outline-danger" @click="deleteKey(k)" title="Delete key">✕</b-button>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-else class="text-muted small mb-2">No keys generated yet.</div>

          <b-input-group style="max-width: 320px;">
            <b-form-input v-model.number="newKeyCount" type="number" min="1" max="50" style="max-width:90px;"/>
            <b-input-group-append>
              <b-button variant="primary" :disabled="generatingKeys" @click="generateKeys">Generate key(s)</b-button>
            </b-input-group-append>
          </b-input-group>
        </template>
      </div>

      <hr>
      <!-- Password for the desktop (offline .exe) install's own database. -->
      <div class="mt-2">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="mb-0">Desktop database password</h6>
          <b-badge v-if="dbPw.set && dbPw.applied" variant="success">Applied on the shop</b-badge>
          <b-badge v-else-if="dbPw.version > 0 && !dbPw.applied" variant="warning">Waiting for the shop</b-badge>
          <b-badge v-else variant="secondary">No password</b-badge>
        </div>
        <p class="text-muted small mb-2">
          Locks the database inside this site's desktop app so nobody can open it with a database tool.
          The shop applies a change on its next sync (needs internet; the first time also one app restart).
          The POS itself keeps working with no change for the cashier.
        </p>
        <div v-if="loadingDbPw" class="text-muted small">Loading…</div>
        <template v-else>
          <div v-if="dbPw.set" class="d-flex align-items-center mb-2">
            <span class="text-monospace mr-2">{{ showDbPw ? dbPw.password : '••••••••••••••••' }}</span>
            <b-button size="sm" variant="outline-secondary" class="mr-1" @click="showDbPw = !showDbPw">{{ showDbPw ? 'Hide' : 'Show' }}</b-button>
            <b-button size="sm" variant="outline-secondary" @click="copyText(dbPw.password, 'Password copied')">Copy</b-button>
          </div>
          <div class="small text-muted mb-2" v-if="dbPw.applied_at">
            Shop last reported version {{ dbPw.applied_version }} at {{ dbPw.applied_at }}
          </div>
          <b-input-group class="mb-2" style="max-width: 460px;">
            <b-form-input v-model="dbPwInput" placeholder="12-64 letters and digits"
              @input="dbPwInput = (dbPwInput || '').replace(/[^A-Za-z0-9]/g, '')"/>
            <b-input-group-append>
              <b-button variant="primary" :disabled="savingDbPw || dbPwInput.length < 12" @click="saveDbPw('set')">Set</b-button>
            </b-input-group-append>
          </b-input-group>
          <b-button size="sm" variant="outline-primary" class="mr-2" :disabled="savingDbPw" @click="saveDbPw('generate')">Generate strong password</b-button>
          <b-button v-if="dbPw.set" size="sm" variant="outline-danger" :disabled="savingDbPw" @click="saveDbPw('clear')">Remove password</b-button>
        </template>
      </div>
    </b-modal>
  </div>
</template>

<script>
import axios from "axios";

export default {
  data() {
    return {
      isLoading: true,
      submitting: false,
      companies: [],
      totalRows: 0,
      // Customer Management grid: client-side search / filter / pagination (all companies are
      // loaded at once, so this is instant and needs no extra requests).
      search: "",
      planFilter: "",
      statusFilter: "",
      currentPage: 1,
      perPage: 10,
      expandedId: null,   // id of the row whose detail panel is open (click a row to expand)
      impUsers: [],
      impCompany: null,
      // Password reset (super-admin): reset any company user's password + change own.
      pwCompany: null,     // company whose users are open in the passwords modal
      pwUsers: [],
      pwLoading: false,
      pwExpanded: null,    // user id whose reset-password input is open
      pwValue: '',
      pwSaving: false,
      ownPw: { current: '', next: '' },
      ownPwSaving: false,
      detail: {},          // company being viewed/edited
      savingDetail: false,
      features: [],        // [{key,label,enabled}] for the open company
      loadingFeatures: false,
      savingFeatures: false,
      // custom domains for the open company
      domains: [],
      loadingDomains: false,
      newDomain: "",
      addingDomain: false,
      lastDns: null,       // DNS records to show after adding a domain
      // per-site + per-device license keys for the open company
      licenseKeys: [],
      keyCounts: { total: 0, active: 0, unused: 0, blocked: 0 },
      requireActivation: false,
      savingRequireActivation: false,
      loadingKeys: false,
      generatingKeys: false,
      newKeyCount: 1,
      // desktop install's database password for the open company
      dbPw: { set: false, password: null, version: 0, applied: true, applied_version: null, applied_at: null },
      loadingDbPw: false,
      savingDbPw: false,
      showDbPw: false,
      dbPwInput: "",
      platformDomain: "eliteposapp.com",   // suffix for subdomains (from PLATFORM_DOMAIN); overwritten by the API
      form: {
        company_name: "", owner_email: "", owner_firstname: "", owner_lastname: "", owner_password: "", domain: "", company_phone: "",
      },
      // Create-Site wizard state (step 1 details -> step 2 plan -> step 3 backup).
      wizardStep: 1,
      selectedPlan: "max",
      isTrial: false,
      onedriveFolder: "",
      // Plan cards (display mirror of config/plans.php; the backend maps the chosen key to features).
      plans: [
        { key: "basic", name: "Basic", price: "Free",
          tagline: "Offline desktop POS, core features, manual local backups.",
          included: ["Full offline POS (desktop .exe)", "All core POS features", "Version update on request", "Local backups — manual only"],
          excluded: ["Automatic daily backup", "Cloud backups", "Mobile selling", "AI features"],
          backup: "Local backups — manual only (no cloud)" },
        { key: "max", name: "Max", price: "Popular",
          tagline: "Mobile selling, product photos, daily PC backup + 1 month of cloud backups.",
          included: ["Always on the latest version", "Mobile selling — 1 salesperson", "Mobile product create / update + photos", "Mobile invoice sharing (text)", "Automatic daily backup saved on your PC", "Cloud backups kept 1 month"],
          excluded: ["AI features"],
          backup: "Daily backup on your PC  +  cloud backups kept 1 month" },
        { key: "pro", name: "Pro", price: "All features",
          tagline: "Everything, plus AI bill reading, two-way sync, daily PC backup + cloud backups.",
          included: ["Desktop app + cloud, both active", "Two-way sync (offline + cloud)", "Multi-device mobile selling", "Mobile PDF invoice sharing", "Upload old bill pictures (AI reads them)", "Payment-proof attachments", "Automatic daily backup saved on your PC", "Cloud backups kept 1 week"],
          excluded: [],
          backup: "Daily backup on your PC  +  cloud backups kept 1 week" },
      ],
      columns: [
        { label: "Id", field: "id" },
        { label: "Name", field: "name" },
        { label: "Slug", field: "slug" },
        { label: "Users", field: "users_count" },
        { label: "Products", field: "products_count" },
        { label: "Sales", field: "sales_count" },
        { label: "Plan", field: "plan", sortable: false },
        { label: "Storage", field: "storage", sortable: false },
        { label: "Backup", field: "backup_health", sortable: false },
        { label: "Subscription", field: "subscription", sortable: false },
        { label: "Status", field: "is_active" },
        { label: "Offline", field: "offline_enabled", sortable: false },
        { label: "Currency", field: "currency_symbol", sortable: false },
        { label: "Customer Link", field: "primary_domain", sortable: false },
        { label: "Actions", field: "actions", sortable: false },
      ],
      currencyOptions: [
        { value: "PKR", text: "PKR" },
        { value: "USD", text: "$ (USD)" },
      ],
      // Backup-choice modal state (save on hosting vs download to this computer)
      backupRow: null,
      backupBusy: false,
      // Renew / change-plan modal: pick a plan (re-seeds its feature preset) + extend by N months.
      renewRow: null,
      renewPlan: "",
      renewMonths: 1,
      renewBusy: false,
      // Per-plan one-line specs shown as chips on the renew/change-plan cards (mirror config/plans.php).
      planSpecs: {
        basic: { seats: "1 user", storage: "5 GB", backup: "Manual backup" },
        max: { seats: "3 users", storage: "20 GB", backup: "Daily + cloud 1mo" },
        pro: { seats: "10 users", storage: "100 GB", backup: "Daily + cloud 1wk" },
      },
      // Install / Download modal state
      installRow: null,
      phoneRow: null,    // "Connect a phone" modal — which site's scanner link to show
      pairingToken: "",  // one-time pairing token (raw) for the current phoneRow; shown as a QR
      pairingExpiresMin: 0,
      pairingBusy: false,
      pairedDevices: [], // phones paired to the current phoneRow (Phase 4 manage/revoke)
      devicesBusy: false,
      pwaInstallable: false,
      desktopBusy: {},   // per-company spinner on the Actions download icon
      // Desktop install — ONE single-file installer per site (engine + data in one .exe)
      desktopRow: null,
      full: { state: "not_built", size_mb: null, at: null },
      fullBusy: false,
      nowTs: Date.now(),   // ticks every 1s while a build runs → live elapsed timer
      // Permanent-delete (hard purge) modal state
      purgeRow: null,
      purgeConfirm: "",
      purgeBusy: false,
    };
  },
  computed: {
    // --- Customer Management grid: search + filter + pagination (client-side) ---
    filteredCompanies() {
      let list = this.companies || [];
      const q = (this.search || "").trim().toLowerCase();
      if (q) {
        list = list.filter(c =>
          [c.name, c.slug, String(c.id), c.primary_domain].some(v => (v || "").toString().toLowerCase().includes(q))
        );
      }
      if (this.planFilter) list = list.filter(c => (c.plan || "basic") === this.planFilter);
      if (this.statusFilter) list = list.filter(c => this.statusFilter === "active" ? c.is_active : !c.is_active);
      return list;
    },
    pageCount() {
      return Math.max(1, Math.ceil(this.filteredCompanies.length / this.perPage));
    },
    pagedCompanies() {
      const start = (this.currentPage - 1) * this.perPage;
      return this.filteredCompanies.slice(start, start + this.perPage);
    },
    showingFrom() {
      return this.filteredCompanies.length ? (this.currentPage - 1) * this.perPage + 1 : 0;
    },
    showingTo() {
      return Math.min(this.filteredCompanies.length, this.currentPage * this.perPage);
    },
    // Count of active sites shown next to the total in the toolbar.
    activeCount() {
      return this.filteredCompanies.filter((c) => c.is_active).length;
    },
    // Display name of the plan chosen in the renew modal.
    renewPlanName() {
      const p = this.plans.find((x) => x.key === this.renewPlan);
      return p ? p.name : (this.renewPlan || "");
    },
    // Preview the new expiry date = max(today, current end) + chosen months (matches the backend).
    renewExpiryPreview() {
      if (!this.renewRow) return "";
      const cur = this.renewRow.subscription && this.renewRow.subscription.ends_at
        ? new Date(this.renewRow.subscription.ends_at) : null;
      const now = new Date();
      const base = cur && cur > now ? new Date(cur.getTime()) : now;
      const d = new Date(base.getTime());
      d.setMonth(d.getMonth() + (this.renewMonths || 1));
      return d.toISOString().slice(0, 10);
    },
    // The plan card object currently chosen in the wizard (defaults to the first).
    selectedPlanObj() {
      return this.plans.find(p => p.key === this.selectedPlan) || this.plans[0];
    },
    fullLabel() {
      return { ready: "Ready", building: "Building…", error: "Failed", windows_only: "Build on Windows", not_built: "Not built" }[this.full.state] || "";
    },
    // Live mm:ss elapsed since the build started (counts up during the ~12 min compile).
    fullElapsed() {
      if (!this.full || this.full.state !== "building" || !this.full.at) return "";
      const secs = Math.max(0, Math.floor((this.nowTs - Date.parse(this.full.at)) / 1000));
      const m = Math.floor(secs / 60), s = secs % 60;
      return m + "m " + (s < 10 ? "0" + s : s) + "s";
    },
    installUrl() {
      return this.installRow && this.installRow.primary_domain
        ? "https://" + this.installRow.primary_domain : "";
    },
    // Phone scanner link = the site's domain + the slim scanner route (/m).
    phoneUrl() {
      return this.phoneRow && this.phoneRow.primary_domain
        ? "https://" + this.phoneRow.primary_domain + "/m" : "";
    },
    // Pairing QR = the scanner link with the one-time token in the fragment (#p=…). The fragment
    // is never sent to the server; the phone reads it client-side and POSTs it over HTTPS.
    pairingUrl() {
      return this.pairingToken && this.phoneUrl
        ? this.phoneUrl + "#p=" + this.pairingToken : "";
    },
    // QR of the install link (rendered on demand; the super-admin is online when installing).
    qrImageUrl() {
      return this.installUrl
        ? "https://api.qrserver.com/v1/create-qr-code/?size=160x160&margin=4&data=" +
            encodeURIComponent(this.installUrl)
        : "";
    },
  },
  watch: {
    // Any change to the search box or filters jumps back to page 1 so results are visible.
    search() { this.currentPage = 1; },
    planFilter() { this.currentPage = 1; },
    statusFilter() { this.currentPage = 1; },
    // Keep the page in range if the filtered set shrinks below the current page.
    pageCount(n) { if (this.currentPage > n) this.currentPage = n; },
  },
  methods: {
    // Open/close a row's inline detail panel (clean table → click a company to expand).
    toggleExpand(id) { this.expandedId = this.expandedId === id ? null : id; },
    // ---- SaaS command-center column helpers (storage / backup / subscription) ----
    apiError(e) { return (e && e.response && e.response.data && e.response.data.message) || 'Request failed'; },
    fmtDate(d) { return d ? String(d).slice(0, 10) : ''; },
    planVariant(p) { return { basic: 'secondary', max: 'info', pro: 'primary' }[p] || 'secondary'; },
    backupVariant(h) { return { completed: 'success', running: 'info', failed: 'danger' }[h] || 'light'; },
    backupLabel(h) { return { completed: 'Completed', running: 'In progress', failed: 'Failed' }[h] || 'None'; },
    subVariant(s) { return { active: 'success', trial: 'info', grace: 'warning', expired: 'danger' }[s] || 'light'; },
    subDaysLabel(sub) {
      if (sub.days_left === null || sub.days_left === undefined) return '';
      if (sub.days_left < 0) return Math.abs(sub.days_left) + 'd overdue';
      return sub.days_left + 'd left';
    },
    increaseStorage(row) {
      const cur = row.storage ? Math.round(row.storage.limit_mb / 1024) : 5;
      const val = window.prompt(`Set storage limit for "${row.name}" in GB (blank = plan default):`, cur);
      if (val === null) return;
      const mb = val.trim() === '' ? null : Math.round(parseFloat(val) * 1024);
      axios.post(`super-admin/companies/${row.id}/storage-limit`, { storage_limit_mb: mb }).then(() => {
        this.makeToast('success', `Storage limit updated for ${row.name}`);
        this.getCompanies();
      }).catch(e => this.makeToast('danger', this.apiError(e)));
    },
    openBackup(row) {
      this.backupRow = row;
      this.backupBusy = false;
      this.$bvModal.show('backupChoice');
    },
    doBackup(dest) {
      const row = this.backupRow;
      if (!row || this.backupBusy) return;
      this.backupBusy = true;

      if (dest === 'local') {
        // Stream the .sql straight to the admin's computer (nothing stored on the server).
        axios.post(`super-admin/backups/${row.id}/run`, { destination: 'local' }, { responseType: 'blob' })
          .then((resp) => {
            const url = URL.createObjectURL(new Blob([resp.data], { type: 'application/sql' }));
            const a = document.createElement('a');
            a.href = url;
            a.download = `backup-${row.slug || ('company-' + row.id)}.sql`;
            document.body.appendChild(a); a.click(); a.remove();
            URL.revokeObjectURL(url);
            this.makeToast('success', `Backup of ${row.name} downloaded to your computer`);
            this.$bvModal.hide('backupChoice');
            this.getCompanies();
          })
          .catch(e => this.makeToast('danger', this.apiError(e)))
          .then(() => { this.backupBusy = false; });
        return;
      }

      // Save on hosting (server).
      axios.post(`super-admin/backups/${row.id}/run`, { destination: 'hosting' })
        .then(({ data }) => {
          this.makeToast(data.success ? 'success' : 'warning',
            data.success ? `Backup of ${row.name} saved on hosting` : `Backup: ${(data.result && data.result.reason) || 'failed'}`);
          this.$bvModal.hide('backupChoice');
          this.getCompanies();
        })
        .catch(e => this.makeToast('danger', this.apiError(e)))
        .then(() => { this.backupBusy = false; });
    },
    // Open the professional "Renew / change plan" modal (replaces the old window.prompt).
    renewSubscription(row) {
      this.renewRow = row;
      this.renewPlan = row.plan || 'basic';
      this.renewMonths = 1;
      this.renewBusy = false;
      this.$bvModal.show('renewPlanModal');
    },
    // Apply the chosen plan (re-seeds its feature preset on the backend) + extend by N months.
    confirmRenew() {
      if (!this.renewRow || !this.renewPlan || this.renewBusy) return;
      const row = this.renewRow;
      this.renewBusy = true;
      axios.post(`super-admin/companies/${row.id}/renew`, { plan: this.renewPlan, months: this.renewMonths })
        .then(({ data }) => {
          this.makeToast('success', `${row.name} set to ${this.renewPlanName} until ${data.subscription.ends_at}`);
          this.$bvModal.hide('renewPlanModal');
          this.getCompanies();
        })
        .catch(e => this.makeToast('danger', this.apiError(e)))
        .then(() => { this.renewBusy = false; });
    },
    // Copy the customer's full https link to the clipboard (one-click to hand over).
    copyLink(domain) {
      const url = "https://" + domain;
      const done = () => this.$bvToast.toast(url, {
        title: "Customer link copied", variant: "success", solid: true, autoHideDelay: 2500,
      });
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(url).then(done).catch(() => this.copyLinkFallback(url, done));
      } else {
        this.copyLinkFallback(url, done);
      }
    },
    copyLinkFallback(text, done) {
      try {
        const el = document.createElement("textarea");
        el.value = text; el.setAttribute("readonly", "");
        el.style.position = "absolute"; el.style.left = "-9999px";
        document.body.appendChild(el); el.select();
        document.execCommand("copy"); document.body.removeChild(el);
        done();
      } catch (e) {
        this.$bvToast.toast(text, { title: "Copy this link", variant: "info", solid: true });
      }
    },
    // --- Install / Download the POS app (super-admin only) ---
    // Only sites with a REAL domain link (a hostname containing a dot, e.g. name.techsolsint.com)
    // can be installed. Hides the button for junk/placeholder links like "httplocalhost8890",
    // bare labels, and sites that have no subdomain created yet.
    isInstallable(row) {
      const d = row && row.primary_domain ? String(row.primary_domain).trim() : "";
      return d.indexOf(".") > 0 && !/\s/.test(d);
    },
    openInstall(row) {
      this.installRow = row;
      this.$bvModal.show("installModal");
    },
    // Connect a phone: show the slim scanner's install link + offline QR for this site.
    openPhone(row) {
      this.phoneRow = row;
      this.pairingToken = "";   // start fresh — pairing codes are one-time + short-lived
      this.pairedDevices = [];
      this.loadPairedDevices(row.id);
      this.$bvModal.show("phoneModal");
    },
    // Phase 4: list + revoke the phones paired to this site.
    fmtSeen(ts) {
      if (!ts) return "—";
      try { return new Date(ts).toLocaleString(); } catch (e) { return ts; }
    },
    loadPairedDevices(id) {
      this.devicesBusy = true;
      axios.get("super-admin/companies/" + id + "/mobile-devices")
        .then(({ data }) => { this.pairedDevices = (data && data.devices) || []; })
        .catch(() => { this.pairedDevices = []; })
        .then(() => { this.devicesBusy = false; });
    },
    revokeDevice(deviceId) {
      if (!this.phoneRow) return;
      this.devicesBusy = true;
      axios.post("super-admin/companies/" + this.phoneRow.id + "/mobile-devices/" + deviceId + "/revoke")
        .then(() => {
          this.$bvToast.toast("Phone unpaired.", { title: "Paired phones", variant: "success", solid: true });
          this.loadPairedDevices(this.phoneRow.id);
        })
        .catch(() => {
          this.$bvToast.toast("Could not revoke this phone.", { title: "Paired phones", variant: "warning", solid: true });
          this.devicesBusy = false;
        });
    },
    // Mint a one-time pairing token for this site (plan Phase 2). Shown as a QR the phone scans to
    // log in. Regenerable because each token is single-use and expires in minutes.
    generatePairing() {
      if (!this.phoneRow) return;
      this.pairingBusy = true;
      axios.post("super-admin/companies/" + this.phoneRow.id + "/pairing-token")
        .then(({ data }) => {
          this.pairingToken = data.token;
          this.pairingExpiresMin = data.ttl_minutes || 10;
        })
        .catch(() => this.$bvToast.toast("Could not create a pairing code. Please try again.",
          { title: "Connect a phone", variant: "warning", solid: true }))
        .then(() => { this.pairingBusy = false; });
    },
    // Copy arbitrary text (e.g. the phone link) to the clipboard, with a graceful fallback.
    copyText(text) {
      if (!text) return;
      const done = () => this.$bvToast.toast(text, {
        title: "Link copied", variant: "success", solid: true, autoHideDelay: 2500,
      });
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(() => this.copyLinkFallback(text, done));
      } else {
        this.copyLinkFallback(text, done);
      }
    },
    // Desktop POS = ONE single-file installer per site (engine + that site's data in one .exe).
    // The shop installs the one file on a PC that may never have internet after setup; it then
    // runs fully offline on its bundled database, opens ONLY this site, and syncs when online.
    openDesktopInstall(row) {
      this.desktopRow = row;
      this.full = { state: "not_built", size_mb: null, at: null };
      this.$bvModal.show("desktopModal");
      this.refreshFullStatus(row.id);
      this.startFullPoll();   // auto-refresh so "Building…" flips to "Download" by itself
    },
    refreshFullStatus(id) {
      return axios.get("super-admin/companies/" + id + "/desktop/full/status")
        .then(({ data }) => { if (data) this.full = data; return data; }).catch(() => null);
    },
    // Poll the installer status while the modal is open so "Building…" flips to "Download" on
    // its own, and tick a 1s clock so the elapsed timer counts up live during the ~12 min build.
    startFullPoll() {
      this.stopFullPoll();
      this._fullTick = setInterval(() => { this.nowTs = Date.now(); }, 1000);
      this._fullPoll = setInterval(() => {
        if (!this.desktopRow) { this.stopFullPoll(); return; }
        this.refreshFullStatus(this.desktopRow.id);
      }, 5000);
    },
    stopFullPoll() {
      if (this._fullPoll) { clearInterval(this._fullPoll); this._fullPoll = null; }
      if (this._fullTick) { clearInterval(this._fullTick); this._fullTick = null; }
    },
    // The one button: download if ready, else kick off the ~12 min build (background).
    fullAction() {
      if (!this.desktopRow || this.fullBusy) return;
      const id = this.desktopRow.id;
      this.fullBusy = true;
      axios.get("super-admin/companies/" + id + "/desktop/full/link")
        .then(({ data }) => {
          if (data && data.ready && data.url) {
            this.$bvToast.toast("Installer download starting (" + (data.size_mb || "~200") + " MB). Keep this tab open until it finishes.",
              { title: "Desktop installer", variant: "success", solid: true });
            window.location.href = data.url;
            return;
          }
          if (data && data.state === "building") {
            this.$bvToast.toast("The installer is still building — it'll become downloadable automatically.",
              { title: "Desktop installer", variant: "info", solid: true });
            return;
          }
          if (data && data.state === "windows_only") {
            // Linux cloud can't compile a Windows .exe — surface the guidance, don't fake a build.
            this.full = Object.assign({}, this.full, data);
            return;
          }
          return axios.post("super-admin/companies/" + id + "/desktop/full/build").then(({ data: b }) => {
            if (b && b.state === "windows_only") { this.full = Object.assign({}, this.full, b); return; }
            this.full = Object.assign({}, this.full, { state: "building", at: new Date().toISOString() });
            this.$bvToast.toast("Building this site's installer now — about 12 minutes. It'll become downloadable automatically.",
              { title: "Desktop installer", variant: "info", solid: true });
            this.startFullPoll();
          });
        })
        .catch(() => this.$bvToast.toast("Could not start the installer. Please try again.",
          { title: "Desktop installer", variant: "warning", solid: true }))
        .then(() => { this.fullBusy = false; });
    },
    // Force a fresh rebuild with the latest site data / app version (~12 min; auto-updates live).
    regenerateFull() {
      if (!this.desktopRow || this.fullBusy) return;
      const id = this.desktopRow.id;
      this.fullBusy = true;
      axios.post("super-admin/companies/" + id + "/desktop/full/build", null, { params: { force: 1 } })
        .then(() => {
          this.full = Object.assign({}, this.full, { state: "building", at: new Date().toISOString() });
          this.$bvToast.toast("Rebuilding this site's installer with the latest data — about 12 minutes.",
            { title: "Desktop installer", variant: "info", solid: true });
          this.startFullPoll();
        })
        .catch(() => this.$bvToast.toast("Could not start the rebuild. Please try again.",
          { title: "Desktop installer", variant: "warning", solid: true }))
        .then(() => { this.fullBusy = false; });
    },
    installHere() {
      const dp = window.__deferredInstallPrompt;
      if (dp && dp.prompt) {
        dp.prompt();
        (dp.userChoice || Promise.resolve()).catch(() => {}).finally(() => {
          window.__deferredInstallPrompt = null; this.pwaInstallable = false;
        });
      } else {
        this.$bvToast.toast(
          "Open the install link on the device you want to install on, then use the browser's Install option.",
          { title: "Install", variant: "info", solid: true }
        );
      }
    },
    getCompanies() {
      this.isLoading = true;
      axios.get("super-admin/companies").then(({ data }) => {
        this.companies = data.companies;
        this.totalRows = data.companies.length;
        if (data.platform_domain) this.platformDomain = data.platform_domain;
        this.isLoading = false;
      }).catch(() => { this.isLoading = false; });
    },
    openCreate() {
      this.form = { company_name: "", owner_email: "", owner_firstname: "", owner_lastname: "", owner_password: "", domain: "", company_phone: "" };
      this.wizardStep = 1;
      this.selectedPlan = "max";
      this.isTrial = false;
      this.onedriveFolder = "";
      this.$bvModal.show("createCompany");
    },
    // Wizard step 1 -> require the essentials before moving on to plan selection.
    wizardNext() {
      if (this.wizardStep === 1) {
        if (!this.form.company_name || !this.form.owner_email || !this.form.owner_password) {
          this.makeToast("danger", "Please fill the site name, owner email and password first.");
          return;
        }
        if (!this.form.company_phone || this.form.company_phone.replace(/[^0-9]/g, "").length < 7) {
          this.makeToast("danger", "Please enter a valid phone number.");
          return;
        }
        if ((this.form.owner_password || "").length < 8) {
          this.makeToast("danger", "Owner password must be at least 8 characters.");
          return;
        }
      }
      if (this.wizardStep < 3) this.wizardStep++;
    },
    wizardBack() { if (this.wizardStep > 1) this.wizardStep--; },
    selectPlan(key) { this.selectedPlan = key; },
    openDetail(row) {
      // seed from the row, then refresh from the server for the latest values
      this.detail = { ...row };
      this.$bvModal.show("companyDetail");
      axios.get(`super-admin/companies/${row.id}/detail`).then(({ data }) => {
        this.detail = { ...this.detail, ...data.company, primary_domain: data.primary_domain };
        if (data.platform_domain) this.platformDomain = data.platform_domain;
      }).catch(() => {});
      this.loadFeatures(row.id);
      this.loadDomains(row.id);
      this.loadLicenseKeys(row.id);
      this.loadDbPw(row.id);
    },
    // ---------- desktop install database password ----------
    loadDbPw(id) {
      this.loadingDbPw = true;
      this.showDbPw = false;
      this.dbPwInput = "";
      axios.get(`super-admin/companies/${id}/desktop-db-password`).then(({ data }) => {
        this.dbPw = data;
        this.loadingDbPw = false;
      }).catch((e) => {
        this.loadingDbPw = false;
        if (e.response && e.response.status === 422) this.makeToast("warning", e.response.data.message);
      });
    },
    saveDbPw(action) {
      this.savingDbPw = true;
      const body = action === "set" ? { action, password: this.dbPwInput } : { action };
      axios.post(`super-admin/companies/${this.detail.id}/desktop-db-password`, body)
        .then(({ data }) => {
          this.savingDbPw = false;
          this.dbPw = data;
          this.dbPwInput = "";
          this.showDbPw = action !== "clear";
          this.makeToast(action === "clear" ? "warning" : "success", data.message);
        })
        .catch((e) => {
          this.savingDbPw = false;
          this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not save the password.");
        });
    },
    copyText(text, message) {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(() => this.makeToast("success", message)).catch(() => this.makeToast("info", text));
      } else {
        this.makeToast("info", text);
      }
    },
    // ---------- per-site + per-device license keys ----------
    loadLicenseKeys(id) {
      this.loadingKeys = true;
      this.licenseKeys = [];
      axios.get(`super-admin/companies/${id}/license-keys`).then(({ data }) => {
        this.licenseKeys = data.keys || [];
        this.keyCounts = data.counts || { total: 0, active: 0, unused: 0, blocked: 0 };
        this.requireActivation = !!data.require_activation;
        this.loadingKeys = false;
      }).catch((e) => {
        this.loadingKeys = false;
        // 422 = migration not run on this DB yet; stay quiet other than a soft note.
        if (e.response && e.response.status === 422) this.makeToast("warning", e.response.data.message);
      });
    },
    toggleRequireActivation(val) {
      this.savingRequireActivation = true;
      axios.post(`super-admin/companies/${this.detail.id}/require-activation`, { require_activation: val ? 1 : 0 })
        .then(({ data }) => { this.savingRequireActivation = false; this.makeToast(val ? "success" : "warning", data.message); })
        .catch((e) => {
          this.savingRequireActivation = false;
          this.requireActivation = !val; // revert the switch
          this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not update licensing.");
        });
    },
    generateKeys() {
      this.generatingKeys = true;
      const count = Math.max(1, Math.min(parseInt(this.newKeyCount, 10) || 1, 50));
      axios.post(`super-admin/companies/${this.detail.id}/license-keys`, { count })
        .then(({ data }) => { this.generatingKeys = false; this.makeToast("success", data.message); this.loadLicenseKeys(this.detail.id); })
        .catch((e) => { this.generatingKeys = false; this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not generate keys."); });
    },
    blockKey(k) {
      axios.post(`super-admin/companies/${this.detail.id}/license-keys/${k.id}/block`)
        .then(({ data }) => { this.makeToast("warning", data.message); this.loadLicenseKeys(this.detail.id); })
        .catch(() => this.makeToast("danger", "Could not block the key."));
    },
    unblockKey(k) {
      axios.post(`super-admin/companies/${this.detail.id}/license-keys/${k.id}/unblock`)
        .then(({ data }) => { this.makeToast("success", data.message); this.loadLicenseKeys(this.detail.id); })
        .catch(() => this.makeToast("danger", "Could not unblock the key."));
    },
    deleteKey(k) {
      axios.delete(`super-admin/companies/${this.detail.id}/license-keys/${k.id}`)
        .then(({ data }) => { this.makeToast("info", data.message); this.loadLicenseKeys(this.detail.id); })
        .catch(() => this.makeToast("danger", "Could not delete the key."));
    },
    copyKey(k) {
      const done = () => this.makeToast("success", "Key copied: " + k.key);
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(k.key).then(done).catch(() => this.makeToast("info", k.key));
      } else {
        this.makeToast("info", k.key);
      }
    },
    // ---------- custom domains ----------
    loadDomains(id) {
      this.loadingDomains = true;
      this.domains = [];
      this.lastDns = null;
      axios.get(`super-admin/companies/${id}/domains`).then(({ data }) => {
        this.domains = data.domains || [];
        this.loadingDomains = false;
      }).catch(() => { this.loadingDomains = false; });
    },
    addDomain() {
      if (!this.newDomain) return;
      this.addingDomain = true;
      axios.post(`super-admin/companies/${this.detail.id}/domains`, { domain: this.newDomain })
        .then(({ data }) => {
          this.addingDomain = false;
          this.newDomain = "";
          const dns = data.dns_instructions || {};
          this.lastDns = { domain: data.domain.domain, txt: (dns.TXT || {}).value, a: (dns.A || {}).value };
          this.makeToast("success", data.message);
          this.loadDomains(this.detail.id);
        })
        .catch((e) => {
          this.addingDomain = false;
          this.makeToast("danger", (e.response && e.response.data && (e.response.data.message || (e.response.data.errors && e.response.data.errors.domain && e.response.data.errors.domain[0]))) || "Could not add domain");
        });
    },
    verifyDomain(d) {
      axios.post(`super-admin/companies/${this.detail.id}/domains/${d.id}/verify`)
        .then(({ data }) => { this.makeToast("success", data.message); this.loadDomains(this.detail.id); })
        .catch((e) => this.makeToast("warning", (e.response && e.response.data && e.response.data.message) || "Verification failed"));
    },
    forceVerifyDomain(d) {
      axios.post(`super-admin/companies/${this.detail.id}/domains/${d.id}/force-verify`)
        .then(({ data }) => { this.makeToast("success", data.message); this.loadDomains(this.detail.id); })
        .catch((e) => this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Failed"));
    },
    deleteDomain(d) {
      axios.delete(`super-admin/companies/${this.detail.id}/domains/${d.id}`)
        .then(({ data }) => { this.makeToast("info", data.message); this.loadDomains(this.detail.id); })
        .catch(() => this.makeToast("danger", "Could not remove domain"));
    },
    loadFeatures(id) {
      this.loadingFeatures = true;
      this.features = [];
      axios.get(`super-admin/companies/${id}/features`).then(({ data }) => {
        this.features = data.features || [];
        this.loadingFeatures = false;
      }).catch(() => { this.loadingFeatures = false; });
    },
    setAllFeatures(val) {
      this.features = this.features.map((f) => ({ ...f, enabled: val }));
    },
    saveFeatures() {
      this.savingFeatures = true;
      const disabled = this.features.filter((f) => !f.enabled).map((f) => f.key);
      axios.put(`super-admin/companies/${this.detail.id}/features`, { disabled }).then(() => {
        this.savingFeatures = false;
        this.makeToast("success", "Feature access updated");
      }).catch((e) => {
        this.savingFeatures = false;
        this.makeToast("danger", e.response?.data?.message || "Update failed");
      });
    },
    saveCompany() {
      this.savingDetail = true;
      axios.put(`super-admin/companies/${this.detail.id}`, {
        name: this.detail.name,
        slug: this.detail.slug,
        email: this.detail.email,
        phone: this.detail.phone,
        country: this.detail.country,
      }).then(() => {
        this.savingDetail = false;
        this.$bvModal.hide("companyDetail");
        this.makeToast("success", "Site updated");
        this.getCompanies();
      }).catch((e) => {
        this.savingDetail = false;
        this.makeToast("danger", this.apiError(e, "Update failed"));
      });
    },
    // Pull a human-readable message out of an API error. The global axios interceptor
    // (main.js) rejects with `error.response.data` for HTTP errors — i.e. the object
    // { message, errors } — or with a plain string for network failures. So we look at
    // the validation `errors` first (the specific field message, e.g. "The owner password
    // must be at least 8 characters."), then `message`, then a defensive raw-axios path.
    apiError(e, fallback) {
      if (typeof e === "string") return e || fallback;
      if (e && e.errors && typeof e.errors === "object") {
        const first = Object.values(e.errors)[0];
        if (Array.isArray(first) && first.length) return first[0];
      }
      if (e && e.message) return e.message;
      const d = e && e.response && e.response.data;
      if (d) {
        if (d.errors) {
          const f = Object.values(d.errors)[0];
          if (Array.isArray(f) && f.length) return f[0];
        }
        if (d.message) return d.message;
      }
      return fallback;
    },
    createCompany() {
      this.submitting = true;
      // send the typed full domain as `slug` (blank -> backend auto-generates).
      // The backend validates/normalizes authoritatively; this is only convenience.
      const payload = { ...this.form };
      payload.slug = (this.form.domain || "").trim();
      delete payload.domain;
      // Wizard choices: plan, trial flag, and (for cloud/OneDrive backup) an optional folder.
      payload.plan = this.selectedPlan;
      payload.is_trial = this.isTrial ? 1 : 0;
      payload.onedrive_folder = (this.onedriveFolder || "").trim();
      axios.post("super-admin/companies", payload).then(() => {
        this.submitting = false;
        this.$bvModal.hide("createCompany");
        this.makeToast("success", "Site created on the " + this.selectedPlan + " plan — its desktop installer is being generated automatically.");
        this.getCompanies();
      }).catch((e) => {
        this.submitting = false;
        this.makeToast("danger", this.apiError(e, "Create failed"));
      });
    },
    suspend(row) {
      axios.post(`super-admin/companies/${row.id}/suspend`).then(() => {
        this.makeToast("warning", `${row.name} suspended`); this.getCompanies();
      });
    },
    toggleOffline(row, val) {
      const enabled = val ? 1 : 0;
      axios.post(`super-admin/companies/${row.id}/offline`, { offline_enabled: enabled }).then(() => {
        row.offline_enabled = enabled;
        this.makeToast(enabled ? "success" : "warning", `Offline mode ${enabled ? "enabled" : "disabled"} for ${row.name}`);
      }).catch((e) => {
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not update offline setting");
        this.getCompanies();   // revert the switch to the server's truth
      });
    },
    activate(row) {
      axios.post(`super-admin/companies/${row.id}/activate`).then(() => {
        this.makeToast("success", `${row.name} activated`); this.getCompanies();
      });
    },
    // Map the stored currency symbol back to the dropdown's canonical key.
    currencyKey(symbol) {
      return symbol === "$" ? "USD" : (symbol === "PKR" ? "PKR" : null);
    },
    // Super-admin sets a tenant's selling currency ($ / PKR). Takes effect for the
    // tenant on their next login (the POS reads the symbol from the user session).
    setCurrency(row, val) {
      axios.put(`super-admin/companies/${row.id}/currency`, { currency: val }).then(({ data }) => {
        row.currency_symbol = data.currency.symbol;
        this.makeToast("success", data.message);
      }).catch((e) => {
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not update currency");
        this.getCompanies();   // revert to server truth
      });
    },
    impersonate(row) {
      this.impCompany = row;
      // ALWAYS show the user list so the super-admin can pick which user to log in as.
      axios.get(`super-admin/companies/${row.id}/users`).then(({ data }) => {
        this.impUsers = data.users || [];
        this.$bvModal.show("pickUser");
      }).catch((e) => this.makeToast("danger", e.response?.data?.message || "Could not load users"));
    },
    // ---- Password resets (super-admin) ----
    // Open the Users & passwords modal for a company and load its users.
    openUserPasswords(row) {
      this.pwCompany = row;
      this.pwUsers = [];
      this.pwExpanded = null;
      this.pwValue = '';
      this.pwLoading = true;
      this.$bvModal.show("userPasswords");
      axios.get(`super-admin/companies/${row.id}/users`).then(({ data }) => {
        this.pwUsers = data.users || [];
        this.pwLoading = false;
      }).catch((e) => {
        this.pwLoading = false;
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not load users");
      });
    },
    // Reset a specific company user's password.
    submitUserPassword(u) {
      if ((this.pwValue || '').length < 6) { this.makeToast("warning", "Password must be at least 6 characters."); return; }
      this.pwSaving = true;
      axios.post(`super-admin/companies/${this.pwCompany.id}/users/${u.id}/reset-password`, { new_password: this.pwValue })
        .then(({ data }) => {
          this.pwSaving = false;
          this.pwExpanded = null;
          this.pwValue = '';
          this.makeToast("success", (data && data.message) || "Password reset.");
        }).catch((e) => {
          this.pwSaving = false;
          this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not reset password");
        });
    },
    // Open the "change my password" modal for the super-admin.
    openOwnPassword() {
      this.ownPw = { current: '', next: '' };
      this.$bvModal.show("ownPassword");
    },
    submitOwnPassword() {
      if (!this.ownPw.current || (this.ownPw.next || '').length < 6) {
        this.makeToast("warning", "Enter your current password and a new one (min 6 chars).");
        return;
      }
      this.ownPwSaving = true;
      axios.post("super-admin/reset-own-password", { current_password: this.ownPw.current, new_password: this.ownPw.next })
        .then(({ data }) => {
          this.ownPwSaving = false;
          this.$bvModal.hide("ownPassword");
          this.makeToast("success", (data && data.message) || "Your password has been changed.");
        }).catch((e) => {
          this.ownPwSaving = false;
          this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not change password");
        });
    },
    doImpersonate(companyId, userId, companyName) {
      // web-pipeline route (baseURL:'' so it is NOT under /api) — seamless switch
      axios.post(`/super-admin/impersonate/${companyId}`, { user_id: userId }, { baseURL: '' }).then(() => {
        localStorage.setItem("impersonating_company", companyName);
        this.$bvModal.hide("pickUser");
        this.makeToast("success", `Now impersonating ${companyName}`);
        window.location.href = "/app/dashboard";
      }).catch((e) => this.makeToast("danger", e.response?.data?.message || "Impersonate failed"));
    },
    remove(row) {
      if (!confirm(`Delete site "${row.name}"? Its data is retained but hidden.`)) return;
      axios.delete(`super-admin/companies/${row.id}`).then(() => {
        this.makeToast("danger", `${row.name} deleted`); this.getCompanies();
      });
    },
    // Permanent (hard) delete — opens the typed-name danger modal.
    openPurge(row) {
      this.purgeRow = row;
      this.purgeConfirm = "";
      this.$bvModal.show("purgeModal");
    },
    confirmPurge() {
      if (!this.purgeRow || this.purgeConfirm !== this.purgeRow.name || this.purgeBusy) return;
      const row = this.purgeRow;
      this.purgeBusy = true;
      axios
        .delete(`super-admin/companies/${row.id}`, {
          params: { mode: "hard" },
          data: { confirm: this.purgeConfirm },
        })
        .then(({ data }) => {
          this.$bvModal.hide("purgeModal");
          this.makeToast("danger",
            (data && data.message) || `${row.name} permanently deleted`);
          this.getCompanies();
        })
        .catch((e) => {
          const serverMsg = e && e.response && e.response.data && e.response.data.message;
          this.makeToast(
            "danger",
            serverMsg
              ? `Permanent delete failed: ${serverMsg}`
              : "Permanent delete failed — no response from the server. Check your connection and try again."
          );
        })
        .then(() => { this.purgeBusy = false; });
    },
    makeToast(variant, msg) {
      this.$bvToast.toast(msg, { variant, solid: true, title: "Super Admin" });
    },
  },
  mounted() {
    this.getCompanies();
    // reflect whether the browser can install the PWA on THIS device (for the "Install now" button)
    this.pwaInstallable = !!window.__deferredInstallPrompt;
    this._onInstallable = () => { this.pwaInstallable = true; };
    this._onInstalled = () => { this.pwaInstallable = false; };
    window.addEventListener("pwa-installable", this._onInstallable);
    window.addEventListener("pwa-installed", this._onInstalled);
  },
  beforeDestroy() {
    window.removeEventListener("pwa-installable", this._onInstallable);
    window.removeEventListener("pwa-installed", this._onInstalled);
    this.stopFullPoll();
  },
};
</script>

<style scoped>
/* vue-good-table floats the table-actions slot to the right inside a half-width container;
   override it so our toolbar spans the FULL card width (search far-left, buttons far-right). */
::v-deep .vgt-global-search { border:none; background:transparent; padding:0 0 4px; }
::v-deep .vgt-global-search__input { display:none; }
::v-deep .vgt-global-search__actions { float:none !important; width:100%; margin:0; padding:0; }

/* ===== Customer Management toolbar: search + filter (left) / actions (right) ===== */
.ss-toolbar { display:flex; align-items:center; justify-content:space-between; gap:12px;
  flex-wrap:wrap; width:100%; margin:4px 2px 18px; }
.ss-toolbar-left { display:flex; align-items:center; gap:10px; }
.ss-toolbar-right { display:flex; align-items:center; flex-wrap:wrap; }
.ss-search { position:relative; display:flex; align-items:center; }
.ss-search-ico { position:absolute; left:14px; color:#9aa3b2; font-size:16px; pointer-events:none; }
.ss-search-input { width:300px; max-width:52vw; height:44px; padding:0 16px 0 40px; font-size:14px;
  color:#334155; background:#fff; border:1px solid #e6e9f0; border-radius:12px; outline:none; transition:.15s; }
.ss-search-input::placeholder { color:#9aa3b2; }
.ss-search-input:focus { border-color:#7c5cff; box-shadow:0 0 0 3px rgba(124,92,255,.12); }
.ss-toolbar ::v-deep .ss-filter-btn { height:44px; display:inline-flex; align-items:center; gap:8px;
  padding:0 16px; font-size:14px; font-weight:600; color:#475569; background:#fff;
  border:1px solid #e6e9f0; border-radius:12px; }
.ss-toolbar ::v-deep .ss-filter-btn:hover { background:#f8f9fc; }
.ss-toolbar ::v-deep .ss-filter-menu { border:1px solid #eef0f5; border-radius:12px; padding:6px;
  box-shadow:0 12px 32px rgba(20,24,40,.12); }
.ss-count-pill { font-size:12px; color:#8a94a6; margin-left:2px; white-space:nowrap; }

/* ===== Clean companies table ===== */
.ss-table-wrap { overflow-x:auto; }
.ss-tbl { width:100%; border-collapse:collapse; }
.ss-tbl thead th { text-align:left; font-size:11px; letter-spacing:.04em; text-transform:uppercase;
  color:#9aa3b2; font-weight:700; padding:10px 14px; border-bottom:1px solid #eef0f5; white-space:nowrap; }
.ss-th-caret { width:34px; }
.ss-th-plan { width:120px; }
.ss-th-usage { width:230px; }
.ss-th-status { width:130px; }
.ss-th-act { width:60px; }
.ss-tbl tbody td { padding:15px 14px; border-bottom:1px solid #f0f1f5; vertical-align:middle; font-size:14px; color:#2b2b3a; }
.ss-tr { transition:background .12s; }
.ss-tr:hover { background:#faf9ff; }
.ss-tr.open { background:#f7f5ff; }
.ss-td-caret { cursor:pointer; }
.ss-caret { display:inline-block; width:16px; color:#b4bbc6; transition:transform .15s, color .15s; user-select:none; font-size:11px; }
.ss-tr.open .ss-caret { transform:rotate(90deg); color:#7c5cff; }
.ss-cname { font-weight:600; color:#7c5cff; cursor:pointer; }
.ss-cname:hover { text-decoration:underline; color:#5331d6; }
.ss-usage-main { font-weight:600; color:#2b2b3a; }
.ss-usage-sub { font-size:12px; color:#9aa3b2; margin-top:3px; }
.ss-bar--inline { width:150px; margin-top:6px; }
.ss-td-act { text-align:right; }
.ss-empty { text-align:center; color:#9aa3b2; padding:36px 14px; font-size:14px; }

/* ===== Inline detail panel (expanded row) ===== */
.ss-detail-row > td { padding:0 !important; background:#faf9ff; border-bottom:1px solid #eef0f5; }
.ss-panel { padding:20px 24px 22px; animation:ssSlide .18s ease; }
@keyframes ssSlide { from { opacity:0; transform:translateY(-4px); } to { opacity:1; transform:translateY(0); } }
.ss-pstats { display:flex; gap:30px; flex-wrap:wrap; margin-bottom:18px; }
.ss-pstat .v { font-size:22px; font-weight:800; line-height:1.1; }
.ss-pstat .l { font-size:11px; text-transform:uppercase; letter-spacing:.04em; color:#94a3b8; margin-top:2px; }
.ss-pstat .v.ss-c-blue { color:#3b82f6 !important; background:none !important; }
.ss-pstat .v.ss-c-indigo { color:#6366f1 !important; background:none !important; }
.ss-pstat .v.ss-c-green { color:#22c55e !important; background:none !important; }
.ss-pstat .v.ss-c-amber { color:#f59e0b !important; background:none !important; }
.ss-pgrid { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:12px; margin-bottom:16px; }
.ss-pcard { background:#fff; border:1px solid #eef0f5; border-radius:12px; padding:13px 15px; }
.ss-pcard-t { font-size:11px; text-transform:uppercase; letter-spacing:.04em; color:#94a3b8; font-weight:700; margin-bottom:8px; }
.ss-pcard-big { font-size:14px; font-weight:600; color:#2b2b3a; margin-bottom:9px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; min-height:22px; }
.ss-pcard .ss-bar { width:100%; margin:0 0 9px; }
.ss-pcard-note { font-size:12px; color:#9aa3b2; font-weight:500; }
.ss-pcard-link { font-size:12px; font-family:monospace; color:#7c5cff; word-break:break-all; display:block; margin-bottom:9px; }
.ss-plink { display:inline-flex; align-items:center; gap:5px; font-size:12px; font-weight:600; color:#7c5cff; cursor:pointer; }
.ss-plink:hover { color:#5331d6; text-decoration:underline; }
.ss-plink i { font-size:13px; }
.ss-psettings { display:flex; gap:28px; flex-wrap:wrap; align-items:center; padding:12px 15px; margin-bottom:16px;
  background:#fff; border:1px solid #eef0f5; border-radius:12px; }
.ss-pset { display:flex; align-items:center; gap:10px; }
.ss-pset-lbl { font-size:12px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:.03em; }
.ss-pactions { display:flex; gap:8px; flex-wrap:wrap; }

/* ===== Pagination footer ===== */
.ss-foot { display:flex; align-items:center; justify-content:space-between; gap:12px;
  flex-wrap:wrap; padding:16px 4px 4px; }
.ss-foot-count { font-size:13px; color:#8a93a3; }
.ss-pager { display:flex; align-items:center; gap:6px; }
.ss-pg { min-width:34px; height:34px; padding:0 9px; border:1px solid #e6e9f0; background:#fff;
  border-radius:9px; font-size:13px; font-weight:600; color:#475569; cursor:pointer; transition:.15s; }
.ss-pg:hover:not(:disabled):not(.is-active) { background:#f5f6fa; }
.ss-pg:disabled { opacity:.45; cursor:not-allowed; }
.ss-pg.is-active { background:#7c5cff; border-color:#7c5cff; color:#fff; }

/* ===== Actions "⋯" menu ===== */
::v-deep .ss-dots-btn { width:38px; height:34px; display:inline-flex; align-items:center; justify-content:center;
  padding:0; border:1px solid #e6e9f0 !important; border-radius:9px; background:#fff !important; color:#64748b !important; }
::v-deep .ss-dots-btn:hover { background:#f5f6fa !important; }
.ss-dots { font-size:22px; line-height:1; letter-spacing:1px; position:relative; top:-3px; font-weight:700; }
::v-deep .ss-actions-menu { border:1px solid #eef0f5; border-radius:12px; padding:6px;
  box-shadow:0 12px 32px rgba(20,24,40,.14); min-width:210px; }
::v-deep .ss-actions-menu .dropdown-item { display:flex; align-items:center; gap:10px; font-size:13px;
  padding:8px 12px; border-radius:8px; }
::v-deep .ss-actions-menu .dropdown-item i { font-size:16px; width:18px; text-align:center; color:#7c5cff; }
::v-deep .ss-actions-menu .dropdown-item.text-danger i { color:#ef4444; }

/* ===== SaaS command-center table cells (plan / storage / backup / subscription) ===== */
.ss-cell { display:inline-block; min-width:118px; }
.ss-badge { display:inline-flex; align-items:center; gap:5px; font-size:11px; font-weight:700; text-transform:capitalize;
  padding:3px 9px; border-radius:20px; line-height:1.4; }
.ss-sub { font-size:10px; color:#9aa3b2; margin-top:3px; }
.ss-dim { color:#b4bbc6; }
.ss-link { display:inline-flex; align-items:center; gap:3px; font-size:10px; font-weight:600; color:#2f6bff;
  margin-top:5px; padding:2px 7px; border-radius:6px; background:#eef3ff; transition:.15s; }
.ss-link:hover { background:#dfe8ff; color:#1f52e0; text-decoration:none; }
.ss-link i { font-size:11px; }

/* plan badges */
.ss-plan--basic { background:#eef1f5; color:#64748b; }
.ss-plan--max   { background:#eaf1ff; color:#2f6bff; }
.ss-plan--pro   { background:#f0ecff; color:#7c5cff; }

/* subscription state badges */
.ss-sub--active  { background:#e7f7f0; color:#17a673; }
.ss-sub--trial   { background:#e5f6f6; color:#0ea5a5; }
.ss-sub--grace   { background:#fff4e5; color:#d97706; }
.ss-sub--expired { background:#fdeaea; color:#ef4444; }
.ss-sub--none    { background:#eef1f5; color:#94a3b8; }

/* backup health badges */
.ss-backup--completed { background:#e7f7f0; color:#17a673; }
.ss-backup--running   { background:#eaf1ff; color:#2f6bff; }
.ss-backup--failed    { background:#fdeaea; color:#ef4444; }
.ss-backup--none      { background:#eef1f5; color:#94a3b8; }
.ss-badge .ss-dot { width:6px; height:6px; border-radius:50%; background:currentColor; display:inline-block; }

/* storage mini-bar */
.ss-store-top { display:flex; justify-content:space-between; align-items:center; gap:8px; font-size:11px; font-weight:600; white-space:nowrap; }
.ss-pct { color:#8a94a6; font-weight:700; }
.ss-bar { height:6px; background:#f1f3f7; border-radius:5px; overflow:hidden; margin:4px 0 2px; width:120px; }
.ss-bar-fill { height:100%; border-radius:5px; transition:width .4s ease; }
.ss-bar-fill.is-ok     { background:linear-gradient(90deg,#34c58b,#17a673); }
.ss-bar-fill.is-warn   { background:linear-gradient(90deg,#f5c24b,#f59e0b); }
.ss-bar-fill.is-danger { background:linear-gradient(90deg,#f87171,#ef4444); }

/* ===== Create-Site wizard ===== */
.cw-body { padding-top: 10px; }
.cw-steps { display:flex; align-items:center; justify-content:center; gap:6px; margin:4px 0 20px; }
.cw-step { display:flex; align-items:center; gap:8px; color:#9aa2ab; font-weight:700; font-size:13px; }
.cw-step .cw-dot { width:26px; height:26px; border-radius:50%; background:#eceff3; color:#9aa2ab;
  display:inline-flex; align-items:center; justify-content:center; font-size:13px; transition:.2s; }
.cw-step.active { color:#2f6bff; }
.cw-step.active .cw-dot { background:#2f6bff; color:#fff; box-shadow:0 0 0 4px rgba(47,107,255,.15); }
.cw-step.done .cw-dot { background:#1e9e57; color:#fff; }
.cw-step.done { color:#1e9e57; }
.cw-bar { width:46px; height:3px; border-radius:3px; background:#eceff3; }
.cw-bar.done { background:#1e9e57; }
.cw-hint { font-size:13px; color:#69707a; margin-bottom:14px; }

/* plan cards */
.cw-plans { display:grid; grid-template-columns:repeat(3,1fr); gap:12px; }
.cw-plan { position:relative; border:1.5px solid #e6e9ee; border-radius:12px; padding:14px; cursor:pointer;
  transition:.15s; background:#fff; }
.cw-plan:hover { border-color:#b9c7ff; box-shadow:0 4px 14px rgba(47,107,255,.08); }
.cw-plan.selected { border-color:#2f6bff; box-shadow:0 6px 18px rgba(47,107,255,.15); }
.cw-ribbon { position:absolute; top:-10px; right:12px; background:#2f6bff; color:#fff; font-size:10px;
  font-weight:800; letter-spacing:.4px; padding:2px 10px; border-radius:20px; }
.cw-plan-head { display:flex; align-items:center; gap:10px; }
.cw-radio { width:20px; height:20px; border-radius:50%; border:2px solid #cdd4dd; flex:0 0 auto;
  display:inline-flex; align-items:center; justify-content:center; color:#2f6bff; font-size:12px; }
.cw-plan.selected .cw-radio { border-color:#2f6bff; }
.cw-plan-name { font-weight:800; font-size:16px; color:#2a2f36; }
.cw-plan-price { font-size:12px; font-weight:700; color:#1e9e57; }
.cw-plan-tag { font-size:11.5px; color:#8a9099; margin:8px 0 10px; min-height:30px; }
.cw-feat { list-style:none; padding:0; margin:0; }
.cw-feat li { display:flex; align-items:flex-start; gap:7px; font-size:12px; line-height:1.5; margin-bottom:4px; }
.cw-feat li i { font-size:13px; margin-top:1px; flex:0 0 auto; }
.cw-feat li.ok { color:#3a4149; } .cw-feat li.ok i { color:#1e9e57; }
.cw-feat li.no { color:#aeb4bc; text-decoration:line-through; } .cw-feat li.no i { color:#d99; }

.cw-trial { display:flex; gap:10px; align-items:flex-start; margin-top:16px; padding:12px 14px;
  background:#f6f9ff; border:1px solid #dbe6ff; border-radius:10px; font-size:13px; color:#3a4149; cursor:pointer; }
.cw-trial input { margin-top:3px; width:16px; height:16px; }

/* backup step */
.cw-backup { display:flex; gap:12px; align-items:flex-start; padding:14px; border-radius:10px;
  background:#f3faf5; border:1px solid #cdecd8; }
.cw-backup i { font-size:26px; color:#1e9e57; }
.cw-backup-mode { font-weight:800; color:#1b7a44; font-size:14px; }
.cw-backup-sub { font-size:12px; color:#5f8a6f; margin-top:2px; }
.cw-onedrive { margin-top:16px; }
.cw-summary { margin-top:18px; border-top:1px dashed #e2e6ec; padding-top:12px; display:flex; gap:10px; flex-wrap:wrap; }
.cw-summary > div { flex:1 1 120px; background:#fafbfc; border:1px solid #eef1f4; border-radius:8px; padding:8px 12px; }
.cw-summary span { display:block; font-size:11px; color:#9aa2ab; font-weight:700; text-transform:uppercase; letter-spacing:.3px; }
.cw-summary strong { font-size:14px; color:#2a2f36; }

/* footer nav */
.cw-nav { display:flex; align-items:center; margin-top:22px; padding-top:14px; border-top:1px solid #eef1f4; }
.cw-nav-spacer { flex:1 1 auto; }

@media (max-width: 680px){ .cw-plans { grid-template-columns:1fr; } }
</style>

<!-- NON-scoped: a b-modal renders at <body>, outside this component's scoped DOM, so its
     styles must be global. Everything is prefixed with .ss-detail-modal to stay contained. -->
<style>
.ss-detail-modal .modal-content { border:none; border-radius:18px; overflow:hidden;
  box-shadow:0 24px 60px rgba(17,24,39,.22); }
.ss-detail-modal .ss-detail-body { padding:0 26px 26px; }

/* Profile header */
.ss-detail-modal .ss-dh { position:relative; display:flex; align-items:center; gap:16px;
  margin:0 -26px 20px; padding:26px 26px 22px;
  background:linear-gradient(120deg,#1e1b4b 0%,#4c1d95 55%,#6d28d9 100%); color:#fff; }
.ss-detail-modal .ss-dh-close { position:absolute; top:14px; right:16px; width:32px; height:32px;
  border:none; border-radius:9px; background:rgba(255,255,255,.14); color:#fff; font-size:20px;
  line-height:1; cursor:pointer; transition:.15s; }
.ss-detail-modal .ss-dh-close:hover { background:rgba(255,255,255,.28); }
.ss-detail-modal .ss-dh-avatar { flex:0 0 auto; width:62px; height:62px; border-radius:16px;
  background:rgba(255,255,255,.16); display:flex; align-items:center; justify-content:center;
  font-size:28px; font-weight:800; }
.ss-detail-modal .ss-dh-id { flex:1 1 auto; min-width:0; }
.ss-detail-modal .ss-dh-name { font-size:22px; font-weight:800; line-height:1.2; }
.ss-detail-modal .ss-dh-sub { display:inline-flex; align-items:center; gap:6px; margin-top:4px;
  font-size:13px; color:rgba(255,255,255,.82); text-decoration:none; }
.ss-detail-modal .ss-dh-sub:hover { color:#fff; text-decoration:underline; }
.ss-detail-modal .ss-dh-badges { display:flex; flex-direction:column; align-items:flex-end; gap:7px; margin-top:20px; }
.ss-detail-modal .ss-dh .ss-badge { display:inline-flex; align-items:center; gap:5px; font-size:11px;
  font-weight:700; text-transform:capitalize; padding:4px 11px; border-radius:20px; line-height:1.4; }
.ss-detail-modal .ss-dh .ss-dot { width:6px; height:6px; border-radius:50%; background:currentColor; }
.ss-detail-modal .ss-dh .ss-plan--basic { background:rgba(255,255,255,.18); color:#fff; }
.ss-detail-modal .ss-dh .ss-plan--max   { background:#dbeafe; color:#1d4ed8; }
.ss-detail-modal .ss-dh .ss-plan--pro    { background:#ede9fe; color:#6d28d9; }
.ss-detail-modal .ss-dh .ss-sub--active  { background:#dcfce7; color:#15803d; }
.ss-detail-modal .ss-dh .ss-sub--expired { background:#fee2e2; color:#b91c1c; }

/* Metric cards */
.ss-detail-modal .ss-metrics { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; margin-bottom:22px; }
.ss-detail-modal .ss-metric { border:1px solid #eef0f5; border-radius:14px; padding:14px 16px;
  background:#fff; border-left-width:4px; }
.ss-detail-modal .ss-metric-val { font-size:22px; font-weight:800; color:#1e293b; line-height:1.1; }
.ss-detail-modal .ss-metric-lbl { font-size:12px; color:#94a3b8; margin-top:3px; }
.ss-detail-modal .ss-m-blue   { border-left-color:#3b82f6; }
.ss-detail-modal .ss-m-indigo { border-left-color:#6366f1; }
.ss-detail-modal .ss-m-green  { border-left-color:#22c55e; }
.ss-detail-modal .ss-m-amber  { border-left-color:#f59e0b; }

/* Section titles + nicer dividers inside the modal */
.ss-detail-modal .ss-dsec-title { font-size:12px; font-weight:700; letter-spacing:.04em;
  text-transform:uppercase; color:#94a3b8; margin:0 0 12px; }
.ss-detail-modal hr { border-top:1px solid #eef1f5; margin:22px 0; }
.ss-detail-modal h6 { font-weight:700; color:#334155; }
.ss-detail-modal label { font-size:12px; font-weight:600; color:#64748b; margin-bottom:4px; }
.ss-detail-modal .form-control { border-radius:10px; border-color:#e6e9f0; }

@media (max-width:640px){ .ss-detail-modal .ss-metrics { grid-template-columns:repeat(2,1fr); } }

/* ===== Renew / change plan modal ===== */
.ss-renew-modal .modal-content { border:none; border-radius:18px; overflow:hidden; box-shadow:0 24px 60px rgba(17,24,39,.22); }
.ss-renew-body { padding:0 24px 20px; }
.ss-renew-modal .rp-head { display:flex; align-items:flex-start; gap:14px; margin:0 -24px 18px; padding:22px 24px;
  background:linear-gradient(120deg,#1e1b4b 0%,#4c1d95 55%,#6d28d9 100%); color:#fff; position:relative; }
.ss-renew-modal .rp-ic { width:46px; height:46px; border-radius:12px; background:rgba(255,255,255,.16);
  display:flex; align-items:center; justify-content:center; font-size:22px; flex:0 0 auto; }
.ss-renew-modal .rp-title { font-size:19px; font-weight:800; line-height:1.2; }
.ss-renew-modal .rp-sub { font-size:12.5px; color:rgba(255,255,255,.82); margin-top:4px; }
.ss-renew-modal .rp-sub strong { color:#fff; text-transform:capitalize; }
.ss-renew-modal .rp-x { position:absolute; top:14px; right:16px; width:30px; height:30px; border:none; border-radius:8px;
  background:rgba(255,255,255,.14); color:#fff; font-size:18px; line-height:1; cursor:pointer; transition:.15s; }
.ss-renew-modal .rp-x:hover { background:rgba(255,255,255,.28); }
.ss-renew-modal .rp-step { font-size:12px; font-weight:800; letter-spacing:.04em; text-transform:uppercase;
  color:#94a3b8; margin:0 0 12px; }
.ss-renew-modal .rp-step b { color:#7c5cff; }

.ss-renew-modal .rp-plans { display:grid; grid-template-columns:repeat(3,1fr); gap:12px; margin-bottom:22px; }
.ss-renew-modal .rp-plan { position:relative; border:1.5px solid #e6e9ee; border-radius:12px; padding:14px;
  cursor:pointer; transition:.15s; background:#fff; }
.ss-renew-modal .rp-plan:hover { border-color:#c3b7ff; box-shadow:0 4px 14px rgba(102,60,245,.08); }
.ss-renew-modal .rp-plan.sel { border-color:#7c5cff; box-shadow:0 6px 18px rgba(102,60,245,.16); }
.ss-renew-modal .rp-ribbon { position:absolute; top:-10px; right:12px; background:#2f6bff; color:#fff;
  font-size:10px; font-weight:800; letter-spacing:.4px; padding:2px 10px; border-radius:20px; }
.ss-renew-modal .rp-cur { position:absolute; top:-10px; left:12px; background:#111827; color:#fff;
  font-size:10px; font-weight:700; letter-spacing:.4px; padding:2px 10px; border-radius:20px; }
.ss-renew-modal .rp-phead { display:flex; align-items:center; gap:10px; margin-bottom:4px; }
.ss-renew-modal .rp-radio { width:20px; height:20px; border-radius:50%; border:2px solid #cdd4dd; flex:0 0 auto;
  display:inline-flex; align-items:center; justify-content:center; color:#7c5cff; font-size:12px; }
.ss-renew-modal .rp-plan.sel .rp-radio { border-color:#7c5cff; }
.ss-renew-modal .rp-pname { font-weight:800; font-size:17px; color:#2a2f36; }
.ss-renew-modal .rp-specs { display:flex; gap:6px; flex-wrap:wrap; margin:10px 0 9px; }
.ss-renew-modal .rp-chip { font-size:10.5px; font-weight:700; background:#f1f3f8; color:#4b5563;
  border-radius:20px; padding:2px 8px; }
.ss-renew-modal .rp-feat { list-style:none; padding:0; margin:0; }
.ss-renew-modal .rp-feat li { display:flex; align-items:flex-start; gap:7px; font-size:11.5px; line-height:1.55; margin-bottom:3px; }
.ss-renew-modal .rp-feat li i { font-size:12px; margin-top:1px; flex:0 0 auto; }
.ss-renew-modal .rp-feat li.ok { color:#3a4149; } .ss-renew-modal .rp-feat li.ok i { color:#1e9e57; }
.ss-renew-modal .rp-feat li.no { color:#aeb4bc; text-decoration:line-through; } .ss-renew-modal .rp-feat li.no i { color:#d99; }

.ss-renew-modal .rp-period { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px; }
.ss-renew-modal .rp-per { border:1.5px solid #e6e9ee; border-radius:10px; padding:9px 18px; font-size:13px;
  font-weight:700; color:#4b5563; cursor:pointer; background:#fff; transition:.15s; }
.ss-renew-modal .rp-per:hover { border-color:#c3b7ff; }
.ss-renew-modal .rp-per.sel { border-color:#7c5cff; background:#f3f1fb; color:#7c5cff; }

.ss-renew-modal .rp-summary { display:flex; align-items:center; gap:10px; background:#f6f9ff; border:1px solid #dbe6ff;
  border-radius:10px; padding:12px 14px; font-size:13px; color:#334155; margin-bottom:12px; }
.ss-renew-modal .rp-summary i { font-size:18px; color:#2f6bff; }
.ss-renew-modal .rp-summary strong { color:#2a2f36; }
.ss-renew-modal .rp-warn { display:flex; gap:9px; background:#fff8ec; border:1px solid #ffe3b0; border-radius:10px;
  padding:11px 14px; font-size:12.5px; color:#7a5b16; margin-bottom:4px; }
.ss-renew-modal .rp-warn i { font-size:15px; color:#d99500; flex:0 0 auto; }
.ss-renew-modal .rp-warn strong { color:#5c460f; }

.ss-renew-modal .rp-foot { display:flex; justify-content:flex-end; gap:10px; margin:16px -24px -20px;
  padding:14px 24px; border-top:1px solid #f0f1f4; }

@media (max-width:680px){ .ss-renew-modal .rp-plans { grid-template-columns:1fr; } }
</style>
