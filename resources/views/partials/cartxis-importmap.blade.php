{{-- Shared runtime + SDK for prebuilt extension/theme bundles. Must precede every module script. --}}
@php
    try {
        $cartxisImportMap = \App\Support\FrontendBundles::importMap();
        $cartxisSdkCss = \App\Support\FrontendBundles::sdkCss();
    } catch (\Throwable $e) {
        $cartxisImportMap = [];
        $cartxisSdkCss = [];
    }
@endphp
@if ($cartxisImportMap !== [])
    <script type="importmap">{!! json_encode(['imports' => $cartxisImportMap], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
    <script type="application/json" id="cartxis-sdk-css">{!! json_encode((object) $cartxisSdkCss, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endif
