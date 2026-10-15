<template>
  <div class="main-content">
    <breadcumb :page="'Branding'" :folder="'Super Admin'" />

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <b-card class="wrapper" v-if="!isLoading">
      <h4 class="mb-1">Platform Branding</h4>
      <p class="text-muted mb-4">
        Replace the platform-wide images shown to everyone. (A company's own logo is set separately in
        <b>Settings → System Settings</b>.) After uploading, do a hard refresh (Ctrl+Shift+R) to see the change.
      </p>

      <b-row>
        <b-col md="4" v-for="item in items" :key="item.type" class="mb-4">
          <b-card class="h-100 text-center border">
            <h6 class="mb-1">{{ item.title }}</h6>
            <p class="text-muted small mb-3">{{ item.hint }}</p>

            <div class="brand-preview mb-3" :class="item.type">
              <img v-if="item.version" :src="item.url + '?v=' + item.version" :alt="item.title" />
              <span v-else class="text-muted small">No image</span>
            </div>

            <b-form-file
              :id="'file-' + item.type"
              v-model="item.file"
              accept="image/*"
              :placeholder="'Choose ' + item.title"
              drop-placeholder="Drop image here..."
              class="mb-2 text-left"
            />

            <b-button
              variant="primary"
              block
              :disabled="!item.file || item.uploading"
              @click="upload(item)"
            >
              <span v-if="item.uploading">Uploading…</span>
              <span v-else>Upload</span>
            </b-button>
          </b-card>
        </b-col>
      </b-row>
    </b-card>
  </div>
</template>

<script>
import axios from "axios";

export default {
  metaInfo: { title: "Branding" },
  data() {
    return {
      isLoading: true,
      items: [
        {
          type: "avatar",
          title: "Default Avatar",
          hint: "Top-right icon for users without a photo. Square works best.",
          url: "/images/avatar/no_avatar.png",
          version: 0,
          file: null,
          uploading: false,
        },
        {
          type: "logo",
          title: "App Logo",
          hint: "Login screen, app loader and PWA icon. Square works best.",
          url: "/images/logo.png",
          version: 0,
          file: null,
          uploading: false,
        },
        {
          type: "favicon",
          title: "Favicon",
          hint: "Browser-tab icon. Any image — converted to .ico automatically.",
          url: "/images/favicon.ico",
          version: 0,
          file: null,
          uploading: false,
        },
      ],
    };
  },
  methods: {
    load() {
      this.isLoading = true;
      axios
        .get("super-admin/branding")
        .then(({ data }) => {
          const d = data.data || data;
          this.items.forEach((it) => {
            if (d[it.type]) it.version = d[it.type].version || 0;
          });
        })
        .catch(() => this.makeToast("danger", "Could not load branding"))
        .finally(() => (this.isLoading = false));
    },
    upload(item) {
      if (!item.file) return;
      item.uploading = true;
      const form = new FormData();
      form.append("type", item.type);
      form.append("image", item.file);
      axios
        .post("super-admin/branding", form, {
          headers: { "Content-Type": "multipart/form-data" },
        })
        .then(({ data }) => {
          const d = data.data || data;
          item.version = (d && d.version) || Date.now();
          item.file = null;
          this.makeToast("success", (d && d.type ? d.type : item.title) + " updated. Hard-refresh to see it everywhere.");
        })
        .catch((e) => {
          const msg =
            (e.response && e.response.data && e.response.data.message) ||
            "Upload failed";
          this.makeToast("danger", msg);
        })
        .finally(() => (item.uploading = false));
    },
    makeToast(variant, msg) {
      this.$bvToast.toast(msg, { variant, solid: true, title: "Super Admin" });
    },
  },
  mounted() {
    this.load();
  },
};
</script>

<style scoped>
.brand-preview {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 96px;
  background: #f7f7f9;
  border-radius: 8px;
}
.brand-preview img {
  max-height: 80px;
  max-width: 90%;
  object-fit: contain;
}
.brand-preview.avatar img {
  height: 64px;
  width: 64px;
  border-radius: 50%;
  object-fit: cover;
}
.brand-preview.favicon img {
  height: 48px;
  width: 48px;
}
</style>
