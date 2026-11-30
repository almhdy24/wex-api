<?php

declare(strict_types=1);

/**
 * Fails (exit 1, file:line) when a route registered in app/Config/Routes.php is missing from
 * docs/openapi.yaml or from the wex-web API-INVENTORY.md.
 *
 * Usage: php tools/check_openapi_routes.php [--dump] [--inventory=/path/to/API-INVENTORY.md]
 * Inventory default: ../wex-web/docs/API-INVENTORY.md (skipped with a warning if the file is absent
 * unless --strict-inventory is given).
 *
 * Line-based on purpose (no YAML library in vendor): openapi.yaml keeps paths at 2-space indent and
 * methods at 4-space indent; path keys are absolute (/api/v1/... or root-level for SEO pages and the installer).
 */

$root = dirname(__DIR__);

/** @return list<array{method:string,path:string,line:int}> normalised: placeholders -> {} ; full path with leading slash */
function parse_routes(string $file): array
{
    $lines  = file($file, FILE_IGNORE_NEW_LINES) ?: [];
    $stack  = []; // [prefix, depthAtOpen]
    $depth  = 0;
    $out    = [];
    foreach ($lines as $i => $line) {
        $code = preg_replace('#^\s*//.*$#', '', $line) ?? $line;
        if (preg_match('/\$routes->group\(\s*\'([^\']*)\'/', $code, $m)) {
            $stack[] = [$m[1], $depth];
        } elseif (preg_match('/\$routes->(get|post|put|patch|delete|match|options|head)\(\s*(\[[^\]]*\]|\'[^\']*\')\s*,?\s*\'?([^\',]*)\'?/', $code, $m)) {
            $verbs = $m[1] === 'match'
                ? array_map(static fn ($v) => strtoupper(trim($v, " '\"")), explode(',', trim($m[2], '[]')))
                : [strtoupper($m[1])];
            $path = $m[1] === 'match' ? $m[3] : trim($m[2], "'");
            // match(): first arg is verbs, second is the path
            if ($m[1] === 'match' && preg_match('/match\(\s*\[[^\]]*\]\s*,\s*\'([^\']*)\'/', $code, $mm)) {
                $path = $mm[1];
            }
            $prefix = implode('/', array_filter(array_map(static fn ($s) => trim($s[0], '/'), $stack), static fn ($p) => $p !== ''));
            $full   = '/' . trim(($prefix !== '' ? $prefix . '/' : '') . trim($path, '/'), '/');
            $full   = preg_replace('/\((:num|:segment|:any)\)/', '{}', $full);
            foreach ($verbs as $v) {
                $out[] = ['method' => $v, 'path' => $full, 'line' => $i + 1];
            }
        }
        $depth += substr_count($code, '{') - substr_count($code, '}');
        while ($stack !== [] && $depth <= end($stack)[1]) {
            array_pop($stack);
        }
    }

    return $out;
}

/** @return array<string, array{file:string,line:int}> key "METHOD /full/path" (placeholders -> {}) */
function parse_openapi(string $file): array
{
    $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
    $set   = [];
    $path  = null;
    $in    = false;
    foreach ($lines as $i => $line) {
        if (preg_match('/^paths:\s*$/', $line)) {
            $in = true;
            continue;
        }
        if (!$in) {
            continue;
        }
        if (preg_match('/^\S/', $line)) {
            break; // next top-level key
        }
        if (preg_match('/^  (\/[^\s:]*):\s*$/', $line, $m)) {
            $path = $m[1];
            continue;
        }
        if ($path !== null && preg_match('/^    (get|post|put|patch|delete):\s*$/', $line, $m)) {
            $full = preg_replace('/\{[^}]*\}/', '{}', $path);
            $set[strtoupper($m[1]) . ' ' . $full] = ['file' => $file, 'line' => $i + 1];
        }
    }

    return $set;
}

/** @return array<string, int> key "METHOD /full/path" => line */
function parse_inventory(string $file): array
{
    $set  = [];
    $root = false;
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
        if (preg_match('/^##\s+(\d+)\./', $line, $h)) {
            $root = (int) $h[1] === 9; // section 9 = server-rendered, outside /api/v1
        }
        if (!preg_match('/^\|\s*([A-Z, ]+?)\s*\|\s*`([^`]+)`/', $line, $m)) {
            continue;
        }
        $p = preg_replace('/\{[^}]*\}/', '{}', $m[2]);
        if (!$root && !str_starts_with($p, '/api/install')) {
            $p = '/api/v1' . $p;
        }
        foreach (array_map('trim', explode(',', $m[1])) as $v) {
            $set[$v . ' ' . $p] = $i + 1;
        }
    }

    return $set;
}

$routesFile = $root . '/app/Config/Routes.php';
$routes     = parse_routes($routesFile);

if (in_array('--dump', $argv, true)) {
    foreach ($routes as $r) {
        echo $r['method'] . ' ' . $r['path'] . ' ' . $r['line'] . PHP_EOL;
    }
    exit(0);
}

$openapiFile = $root . '/docs/openapi.yaml';
$openapi     = is_file($openapiFile) ? parse_openapi($openapiFile) : [];
$invFile     = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--inventory=')) {
        $invFile = substr($a, 12);
    }
}
$invFile ??= dirname($root) . '/wex-web/docs/API-INVENTORY.md';
$inventory = null;
if (is_file($invFile)) {
    $inventory = parse_inventory($invFile);
} else {
    fwrite(STDERR, "WARN: inventory not found at $invFile\n");
    if (in_array('--strict-inventory', $argv, true)) {
        exit(1);
    }
}

$fail = 0;
$routeKeys = [];
foreach ($routes as $r) {
    $key = $r['method'] . ' ' . $r['path'];
    $routeKeys[$key] = true;
    if (!isset($openapi[$key])) {
        fwrite(STDERR, "app/Config/Routes.php:{$r['line']}: missing from docs/openapi.yaml: $key\n");
        $fail++;
    }
    if ($inventory !== null && !isset($inventory[$key])) {
        fwrite(STDERR, "app/Config/Routes.php:{$r['line']}: missing from API-INVENTORY.md: $key\n");
        $fail++;
    }
}
// reverse: documented but not routed (stale docs)
foreach ($openapi as $k => $v) {
    if (!isset($routeKeys[$k])) {
        fwrite(STDERR, "docs/openapi.yaml:{$v['line']}: documented but not routed: $k\n");
        $fail++;
    }
}
if ($fail > 0) {
    fwrite(STDERR, "$fail problem(s)\n");
    exit(1);
}
echo 'OK: ' . count($routes) . " route registrations documented\n";
