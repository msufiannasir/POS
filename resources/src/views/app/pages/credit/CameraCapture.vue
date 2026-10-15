<template>
  <!-- In-app camera capture: opens the device camera (desktop webcam or phone camera),
       shows a live preview, and lets the cashier snap a payment-proof photo. Emits a
       ready-to-upload JPEG File via the "captured" event. Call open() to launch. -->
  <b-modal :id="modalId" title="Take payment-proof photo" size="lg" centered hide-footer
           @shown="startCamera" @hidden="stopCamera">
    <div class="cc-body">
      <div v-if="error" class="cc-error">
        <i class="i-Camera"></i>
        <p>{{ error }}</p>
        <label class="btn btn-sm btn-outline-primary mb-0">
          <i class="i-Add"></i> Pick an image instead
          <input type="file" accept="image/*" hidden @change="onFallbackPick" />
        </label>
      </div>

      <template v-else>
        <!-- Live preview (hidden once a shot is taken) -->
        <video v-show="!shot" ref="video" class="cc-video" autoplay playsinline muted></video>
        <!-- Captured still -->
        <img v-if="shot" :src="shot" class="cc-video" alt="captured proof" />
        <canvas ref="canvas" class="cc-hidden"></canvas>

        <div class="cc-actions">
          <button v-if="!shot" type="button" class="btn btn-primary" :disabled="!ready" @click="capture">
            <i class="i-Camera"></i> Capture
          </button>
          <template v-else>
            <button type="button" class="btn btn-outline-secondary" @click="retake">
              <i class="i-Reload"></i> Retake
            </button>
            <button type="button" class="btn btn-success" @click="usePhoto">
              <i class="i-Yes"></i> Use photo
            </button>
          </template>
        </div>
      </template>
    </div>
  </b-modal>
</template>

<script>
// Reusable webcam/phone-camera capture modal. Parent calls $refs.cam.open(), listens for
// @captured="(file) => ..." and receives a JPEG File ready for the same proof upload path.
// Requires a secure context (https or localhost) for getUserMedia — true on the live site
// and on localhost dev; a plain http LAN IP will fall back to the file picker.
export default {
  name: "CameraCapture",
  props: {
    // Unique modal id so several instances on one page don't clash.
    modalId: { type: String, default: "cc_camera" },
  },
  data() {
    return {
      stream: null,   // active MediaStream (stopped on close)
      ready: false,   // video is playing and a frame can be grabbed
      shot: null,     // data URL of the captured still (preview)
      blob: null,     // captured image Blob (becomes the File on "Use photo")
      error: "",      // set when the camera can't be opened
      seq: 0,         // suffix so repeated captures get distinct filenames
    };
  },
  methods: {
    open() {
      this.error = ""; this.shot = null; this.blob = null;
      this.$bvModal.show(this.modalId);
    },
    async startCamera() {
      this.ready = false;
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        this.error = "This device/browser can't open the camera. Pick an image file instead.";
        return;
      }
      try {
        this.stream = await navigator.mediaDevices.getUserMedia({
          video: { facingMode: "environment", width: { ideal: 1280 }, height: { ideal: 960 } },
          audio: false,
        });
        const v = this.$refs.video;
        if (v) {
          v.srcObject = this.stream;
          v.onloadedmetadata = () => { v.play(); this.ready = true; };
        }
      } catch (e) {
        this.error = "Couldn't access the camera (permission denied or no camera). Pick an image file instead.";
      }
    },
    stopCamera() {
      if (this.stream) {
        this.stream.getTracks().forEach(t => t.stop());
        this.stream = null;
      }
      this.ready = false;
      const v = this.$refs.video;
      if (v) v.srcObject = null;
    },
    capture() {
      const v = this.$refs.video, c = this.$refs.canvas;
      if (!v || !c || !v.videoWidth) return;
      c.width = v.videoWidth;
      c.height = v.videoHeight;
      c.getContext("2d").drawImage(v, 0, 0, c.width, c.height);
      this.shot = c.toDataURL("image/jpeg", 0.85);
      c.toBlob(b => { this.blob = b; }, "image/jpeg", 0.85);
    },
    retake() {
      this.shot = null; this.blob = null;
    },
    usePhoto() {
      if (!this.blob) { this.$bvModal.hide(this.modalId); return; }
      this.seq += 1;
      const name = "proof_" + Date.now() + "_" + this.seq + ".jpg";
      const file = new File([this.blob], name, { type: "image/jpeg" });
      this.$emit("captured", file);
      this.$bvModal.hide(this.modalId);
    },
    onFallbackPick(e) {
      const f = (e.target.files || [])[0];
      e.target.value = "";
      if (f) { this.$emit("captured", f); this.$bvModal.hide(this.modalId); }
    },
  },
  beforeDestroy() {
    this.stopCamera();
  },
};
</script>

<style scoped>
.cc-body { display: flex; flex-direction: column; align-items: center; gap: 14px; }
.cc-video {
  width: 100%;
  max-height: 60vh;
  background: #000;
  border-radius: 10px;
  object-fit: contain;
}
.cc-hidden { display: none; }
.cc-actions { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
.cc-error { text-align: center; color: #8a8fa3; display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 24px 8px; }
.cc-error i { font-size: 40px; color: #c9c5e0; }
</style>
