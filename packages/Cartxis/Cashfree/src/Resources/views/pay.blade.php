<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Redirecting to secure payment…</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f8fafc;font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#0f172a}
        .card{width:100%;max-width:420px;margin:16px;padding:32px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 10px 30px rgba(15,23,42,.06);text-align:center}
        .spinner{width:36px;height:36px;margin:0 auto 18px;border:3px solid #e2e8f0;border-top-color:#2563eb;border-radius:50%;animation:spin .8s linear infinite}
        @keyframes spin{to{transform:rotate(360deg)}}
        h1{margin:0 0 6px;font-size:18px}
        p{margin:0 0 8px;font-size:14px;color:#475569}
        .error{color:#b91c1c}
        button{margin-top:12px;padding:10px 20px;font-size:14px;font-weight:600;color:#fff;background:#2563eb;border:0;border-radius:10px;cursor:pointer}
        a{display:inline-block;margin-top:16px;font-size:13px;color:#64748b}
        [hidden]{display:none!important}
    </style>
</head>
<body>
<div class="card">
    <div class="spinner" id="cf-spinner"></div>
    <h1>Redirecting to secure payment…</h1>
    <p>Order #{{ $orderNumber }}</p>
    <p class="error" id="cf-error" hidden>We could not open the payment window. Please try again.</p>
    <button type="button" id="cf-retry" hidden>Pay now</button>
    <div><a href="{{ $cancelUrl }}">Cancel and return to cart</a></div>
</div>

<script src="{{ $sdkUrl }}"></script>
<script>
    (function () {
        var sessionId = @json($sessionId);
        var mode = @json($mode);
        var spinner = document.getElementById('cf-spinner');
        var errorEl = document.getElementById('cf-error');
        var retryBtn = document.getElementById('cf-retry');

        function fail() {
            spinner.hidden = true;
            errorEl.hidden = false;
            retryBtn.hidden = false;
        }

        function launch() {
            errorEl.hidden = true;
            retryBtn.hidden = true;
            spinner.hidden = false;

            if (typeof window.Cashfree !== 'function') {
                return fail();
            }

            try {
                var cashfree = window.Cashfree({ mode: mode });
                var result = cashfree.checkout({ paymentSessionId: sessionId, redirectTarget: '_self' });

                if (result && typeof result.then === 'function') {
                    result.then(function (res) {
                        if (res && res.error) { fail(); }
                    }, fail);
                }
            } catch (e) {
                fail();
            }
        }

        retryBtn.addEventListener('click', launch);
        launch();
    })();
</script>
</body>
</html>
