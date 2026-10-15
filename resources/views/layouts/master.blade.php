<!DOCTYPE html>
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />
    <meta name="viewport" content="width=device-width,initial-scale=1.0" />
    <link rel=icon href=/images/favicon.ico>
    <!-- PWA (offline mode Phase 5) -->
    <link rel="manifest" href="/manifest.json">
    <meta name="theme-color" content="#7c4dff">
    <link rel="apple-touch-icon" href="/images/logo.png">
    <link rel="stylesheet" href="/css/master.css?v={{ @filemtime(public_path('css/master.css')) ?: '4.0.8' }}">

    <title>POS</title>
  </head>

  <body class="text-left">
    <noscript>
      <strong>
        We're sorry but Stocky doesn't work properly without JavaScript
        enabled. Please enable it to continue.</strong
      >
    </noscript>

    <!-- built files will be auto injected -->
    <div class="loading_wrap" id="loading_wrap">
      <div class="loader_logo">
      <img src="/images/logo.png" class="" alt="logo" />

      </div>

      <div class="loading"></div>
    </div>
    <div id="app">
      <script src="/assets_setup/js/qrcode.js"></script>
      <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
      <!-- <script src="/js/custom.js"></script>
      <script src="{{ asset('js/custom.js') }}"></script> -->

    </div>

    <script>
      window.config = {
        "ModulesEnabled" : @json($ModulesEnabled),
        "ModulesInstalled" : @json($ModulesInstalled),
      };
    </script>

    <script src="/js/main.min.js?v={{ @filemtime(public_path('js/main.min.js')) ?: '4.0.8' }}"></script>

  </body>
</html>
