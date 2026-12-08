param([Parameter(Mandatory = $true)][string]$Archive)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression.FileSystem
$zip = [IO.Compression.ZipFile]::OpenRead((Resolve-Path -LiteralPath $Archive).Path)
try {
    $entries = @{}
    foreach ($entry in $zip.Entries) {
        $name = $entry.FullName
        if ($name -match '\\|(^|/)\.\.(/|$)|^/|:' -or $entries.ContainsKey($name)) {
            throw "Unsafe or duplicate ZIP path: $name"
        }
        if (
            ($name -ne '.env.example' -and $name -match '(^|/)\.env($|\.)') -or
            $name -match '^(storage|vendor|node_modules|\.git|bootstrap/cache|public/storage|public/feeds)(/|$)' -or
            $name -in @('public/hot', 'public/firebase-messaging-sw.js') -or $name -match '\.(sqlite\w*|sql|zip|log)$'
        ) { throw "Runtime data or secret in release: $name" }
        $entries[$name] = $entry
    }
    $requiredFiles = @(
        'artisan', 'bootstrap/app.php',
        'resources/js/app.js', 'public/build/manifest.json', 'public/build/.htaccess',
        'RELEASE-MANIFEST.json',
        'public/images/art/auth.webp', 'resources/js/services/requestQuery.js'
    )
    foreach ($required in $requiredFiles) {
        if (-not $entries.ContainsKey($required)) { throw "Missing required file: $required" }
    }
    function Read-ZipJson([string]$name) {
        $reader = New-Object IO.StreamReader($entries[$name].Open())
        try { return ($reader.ReadToEnd() | ConvertFrom-Json) } finally { $reader.Dispose() }
    }
    $release = Read-ZipJson 'RELEASE-MANIFEST.json'
    if ($release.format -eq 'existing-dependencies-update') {
        foreach ($required in @('scripts/deploy-update.sh', 'app/Support/HomepageIntro.php')) {
            if (-not $entries.ContainsKey($required)) { throw "Missing update file: $required" }
        }
        foreach ($forbidden in @('composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'scripts/deploy.sh')) {
            if ($entries.ContainsKey($forbidden)) { throw "Dependency-preserving update would replace: $forbidden" }
        }
    } elseif ($release.format -eq 'existing-installation-update') {
        foreach ($required in @('composer.json', 'composer.lock', 'scripts/deploy.sh', 'DEPLOY-REVIEW.md')) {
            if (-not $entries.ContainsKey($required)) { throw "Missing release file: $required" }
        }
    } else {
        throw "Unknown release format: $($release.format)"
    }
    if (@($release.files).Count -ne $entries.Count - 1) { throw 'Release manifest file count mismatch' }
    foreach ($file in $release.files) {
        if (-not $entries.ContainsKey($file.path)) { throw "Manifest file missing: $($file.path)" }
        $entry = $entries[$file.path]
        if ($entry.Length -ne $file.bytes) { throw "File size mismatch: $($file.path)" }
        $sha = [Security.Cryptography.SHA256]::Create()
        $stream = $entry.Open()
        try { $actual = [BitConverter]::ToString($sha.ComputeHash($stream)).Replace('-', '').ToLowerInvariant() }
        finally { $stream.Dispose(); $sha.Dispose() }
        if ($actual -ne $file.sha256) { throw "File checksum mismatch: $($file.path)" }
    }
    $vite = Read-ZipJson 'public/build/manifest.json'
    foreach ($item in $vite.PSObject.Properties) {
        foreach ($asset in (@($item.Value.file) + @($item.Value.css) + @($item.Value.assets))) {
            if ($asset -and -not $entries.ContainsKey("public/build/$asset")) { throw "Missing Vite asset: $asset" }
        }
        foreach ($import in (@($item.Value.imports) + @($item.Value.dynamicImports))) {
            if ($import -and -not $vite.PSObject.Properties[$import]) { throw "Missing Vite import: $import" }
        }
    }
    Write-Output "Release verified: $($entries.Count) portable paths, file checksums and Vite dependencies."
} finally { $zip.Dispose() }
