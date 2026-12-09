<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Payment Proof — Upload Test</title>
  <style>
    body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; margin: 0; background: #0f1220; color: #e8ebf5; }
    .wrap { max-width: 620px; margin: 0 auto; padding: 18px 16px 60px; }
    h1 { font-size: 20px; margin: 10px 0 4px; }
    .sub { color: #9aa3bd; font-size: 13px; margin-bottom: 16px; }
    .card { background: #181c2e; border: 1px solid #2a3150; border-radius: 12px; padding: 14px; margin-bottom: 14px; }
    label { display: block; font-size: 13px; color: #b9c0d8; margin: 10px 0 5px; }
    input[type=file], input[type=text], textarea {
      width: 100%; box-sizing: border-box; background: #0f1220; color: #e8ebf5;
      border: 1px solid #333c63; border-radius: 8px; padding: 10px; font-size: 14px;
    }
    textarea { min-height: 54px; font-family: monospace; font-size: 12px; }
    .row { display: flex; gap: 10px; align-items: center; margin: 10px 0; }
    .row label { margin: 0; }
    button { background: #6d5efc; color: #fff; border: 0; border-radius: 10px; padding: 14px 16px;
      font-size: 16px; font-weight: 600; width: 100%; margin-top: 8px; }
    button:disabled { opacity: .55; }
    .ok { color: #44d07b; } .bad { color: #ff6b6b; } .muted { color: #9aa3bd; }
    pre { background: #0b0e1a; border: 1px solid #2a3150; border-radius: 8px; padding: 12px;
      white-space: pre-wrap; word-break: break-word; font-size: 12.5px; line-height: 1.5; margin: 6px 0 0; }
    .pill { display:inline-block; padding:2px 8px; border-radius:20px; font-size:12px; font-weight:600; }
    img.prev { max-width: 100%; border-radius: 8px; margin-top: 8px; border: 1px solid #2a3150; }
  </style>
</head>
<body>
<div class="wrap">
  <h1>Payment Proof — Upload Test</h1>
  <div class="sub">Posts straight to <code>POST /api/mobile/proof</code> (the same endpoint the scanner uses) and shows the exact server response / error.</div>

  <div class="card">
    <label>Pairing code (from the QR link, e.g. <code>/m#p=XXXX</code>)</label>
    <input type="text" id="paircode" placeholder="Paste the code after #p= here, or add #p=CODE to this page's URL">
    <button id="pair" style="margin-top:8px;background:#2a8c5a;">Pair &amp; get token</button>
    <div id="pairState" class="sub" style="margin-top:6px;"></div>

    <label style="margin-top:14px;">Bearer token (filled after pairing, or paste one)</label>
    <textarea id="token" placeholder="Auto-filled from the paired scanner on this phone (localStorage: elite_mobile), or by pairing above."></textarea>
    <div id="tokenState" class="sub" style="margin-top:6px;"></div>

    <label>Choose / take a photo</label>
    <input type="file" id="file" accept="image/*" capture="environment">

    <div class="row">
      <input type="checkbox" id="downscale" checked style="width:auto;">
      <label for="downscale">Downscale like the app (max 900px) — uncheck to send the original (tests large uploads)</label>
    </div>

    <button id="go" disabled>Upload</button>
  </div>

  <div class="card">
    <div><b>Result</b> <span id="status" class="pill muted">waiting…</span></div>
    <pre id="out">Pick a photo, then tap Upload. Everything the server says (and any network error) shows here.</pre>
    <img id="prev" class="prev" style="display:none;">
  </div>
</div>

<script>
(function () {
  var ENDPOINT = "/api/mobile/proof";
  var PAIR_ENDPOINT = "/api/mobile/pair";
  var fileEl = document.getElementById("file");
  var tokenEl = document.getElementById("token");
  var tokenState = document.getElementById("tokenState");
  var paircodeEl = document.getElementById("paircode");
  var pairBtn = document.getElementById("pair");
  var pairState = document.getElementById("pairState");
  var goEl = document.getElementById("go");
  var outEl = document.getElementById("out");
  var statusEl = document.getElementById("status");
  var prevEl = document.getElementById("prev");
  var downscaleEl = document.getElementById("downscale");

  // Reuse the scanner's token (same origin: localStorage key "elite_mobile" = {token, company}).
  try {
    var saved = JSON.parse(localStorage.getItem("elite_mobile") || "null");
    if (saved && saved.token) {
      tokenEl.value = saved.token;
      tokenState.innerHTML = '<span class="ok">✓ Using the paired scanner\'s token'
        + (saved.company && saved.company.name ? ' (shop: ' + saved.company.name + ')' : '') + '</span>';
    } else {
      tokenState.innerHTML = '<span class="bad">No paired token found on this device — pair the scanner at /m first, or paste a token above.</span>';
    }
  } catch (e) {
    tokenState.innerHTML = '<span class="bad">Could not read localStorage: ' + e.message + '</span>';
  }

  function setStatus(txt, cls) { statusEl.textContent = txt; statusEl.className = "pill " + (cls || "muted"); }
  function log(txt) { outEl.textContent = txt; }

  // If the page URL carries a pairing code (#p=CODE), prefill it.
  try {
    var m = (location.hash || "").match(/[#&]p=([^&]+)/);
    if (m && m[1]) paircodeEl.value = decodeURIComponent(m[1]);
  } catch (e) {}

  // A stable per-device id (so the server can label this pairing).
  function deviceId() {
    var k = "elite_mobile_device", id = "";
    try { id = localStorage.getItem(k) || ""; } catch (e) {}
    if (!id) { id = "pt-" + Math.random().toString(36).slice(2) + Date.now().toString(36); try { localStorage.setItem(k, id); } catch (e) {} }
    return id;
  }

  // Exchange a one-time pairing code for a Bearer token (same call the scanner makes).
  pairBtn.addEventListener("click", function () {
    var code = (paircodeEl.value || "").trim();
    if (!code) { pairState.innerHTML = '<span class="bad">Enter a pairing code first.</span>'; return; }
    pairBtn.disabled = true;
    pairState.innerHTML = '<span class="muted">Pairing…</span>';
    fetch(PAIR_ENDPOINT, {
      method: "POST",
      headers: { "Accept": "application/json", "Content-Type": "application/json" },
      body: JSON.stringify({ token: code, device_fingerprint: deviceId(), device_label: "proof-test page" })
    }).then(function (resp) {
      return resp.text().then(function (body) {
        var data = null; try { data = JSON.parse(body); } catch (e) {}
        if (resp.ok && data && data.access_token) {
          tokenEl.value = data.access_token;
          try { localStorage.setItem("elite_mobile", JSON.stringify({ token: data.access_token, company: data.company || null })); } catch (e) {}
          pairState.innerHTML = '<span class="ok">✓ Paired'
            + (data.company && data.company.name ? ' with ' + data.company.name : '') + ' — token filled in below.</span>';
          tokenState.innerHTML = '<span class="ok">✓ Token ready.</span>';
        } else {
          pairState.innerHTML = '<span class="bad">Pairing failed — HTTP ' + resp.status + ': '
            + ((data && data.message) ? data.message : body) + '</span>';
        }
      });
    }).catch(function (err) {
      pairState.innerHTML = '<span class="bad">Pairing request failed (network): ' + (err && err.message ? err.message : err) + '</span>';
    }).then(function () { pairBtn.disabled = false; });
  });

  fileEl.addEventListener("change", function () {
    goEl.disabled = !(fileEl.files && fileEl.files[0]);
    if (fileEl.files && fileEl.files[0]) {
      var f = fileEl.files[0];
      log("Selected: " + f.name + "\nType: " + (f.type || "?") + "\nSize: " + f.size + " bytes (" + (f.size/1024).toFixed(1) + " KB)");
    }
  });

  // Downscale a File to a JPEG data-URL (same approach as the scanner).
  function downscale(file, maxEdge, quality) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file);
      var img = new Image();
      img.onload = function () {
        try {
          var w = img.naturalWidth || img.width, h = img.naturalHeight || img.height;
          var scale = Math.min(1, maxEdge / Math.max(w, h || 1));
          w = Math.max(1, Math.round(w * scale)); h = Math.max(1, Math.round(h * scale));
          var c = document.createElement("canvas"); c.width = w; c.height = h;
          c.getContext("2d").drawImage(img, 0, 0, w, h);
          URL.revokeObjectURL(url);
          resolve(c.toDataURL("image/jpeg", quality));
        } catch (e) { URL.revokeObjectURL(url); reject(e); }
      };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error("Could not load the image")); };
      img.src = url;
    });
  }

  function fileToDataUrl(file) {
    return new Promise(function (resolve, reject) {
      var r = new FileReader();
      r.onload = function () { resolve(r.result); };
      r.onerror = function () { reject(new Error("Could not read the file")); };
      r.readAsDataURL(file);
    });
  }

  goEl.addEventListener("click", function () {
    var f = fileEl.files && fileEl.files[0];
    if (!f) return;
    var token = (tokenEl.value || "").trim();
    goEl.disabled = true;
    setStatus("uploading…", "muted");
    prevEl.style.display = "none";

    var prep = downscaleEl.checked ? downscale(f, 900, 0.6) : fileToDataUrl(f);
    var started = Date.now();
    var dataUrl;

    prep.then(function (du) {
      dataUrl = du;
      prevEl.src = du; prevEl.style.display = "block";
      log("Prepared image: " + Math.round(du.length/1024) + " KB (base64)\nPOST " + ENDPOINT + " …");
      return fetch(ENDPOINT, {
        method: "POST",
        headers: {
          "Accept": "application/json",
          "Content-Type": "application/json",
          "Authorization": token ? ("Bearer " + token) : ""
        },
        body: JSON.stringify({ image: dataUrl })
      });
    }).then(function (resp) {
      var ms = Date.now() - started;
      var headers = [];
      resp.headers.forEach(function (v, k) { headers.push(k + ": " + v); });
      return resp.text().then(function (body) {
        var pretty = body;
        try { pretty = JSON.stringify(JSON.parse(body), null, 2); } catch (e) {}
        setStatus("HTTP " + resp.status + " " + resp.statusText, (resp.ok ? "ok" : "bad"));
        log(
          "HTTP " + resp.status + " " + resp.statusText + "   (" + ms + " ms)\n" +
          "URL: " + resp.url + "\n" +
          "Image sent: " + Math.round((dataUrl||"").length/1024) + " KB base64\n\n" +
          "----- RESPONSE HEADERS -----\n" + headers.join("\n") + "\n\n" +
          "----- RESPONSE BODY -----\n" + (pretty || "(empty)")
        );
      });
    }).catch(function (err) {
      var ms = Date.now() - started;
      setStatus("NETWORK ERROR", "bad");
      log(
        "The request FAILED before a response was received (" + ms + " ms).\n" +
        "This usually means the connection dropped / was blocked / timed out.\n\n" +
        "Error: " + (err && err.name ? err.name + ": " : "") + (err && err.message ? err.message : String(err)) + "\n\n" +
        "navigator.onLine = " + navigator.onLine
      );
    }).then(function () { goEl.disabled = false; });
  });
})();
</script>
</body>
</html>
