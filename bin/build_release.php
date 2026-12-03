<?php
/**
 * Builds upload-ready deployment packages (run on your development machine).
 *
 *   php bin/build_release.php [--domain=inbox.maliksolution.com] [--out=release]
 *
 * Produces, in <out>/:
 *   awan-inbox.zip            PRIVATE app (code, config, database, storage skeleton, cron, docs)  → extract to /home/USER/awan-inbox/
 *   <domain>.zip              PUBLIC web root (index.php, .htaccess, assets, webhooks/)           → extract into the domain's document root
 *   awan-inbox-single.zip     everything in one folder, for hosts that cannot keep files outside the web root (strict .htaccess rules inside)
 * Never included: .env, logs, uploaded media, setup keys, test/scratch files.
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
$domain = 'inbox.maliksolution.com'; $out = $root . '/release';
foreach ($argv as $a) {
    if (str_starts_with($a, '--domain=')) $domain = preg_replace('/[^a-z0-9.\-]/i', '', substr($a, 9));
    if (str_starts_with($a, '--out=')) $out = substr($a, 6);
}
if ($domain === '') exit("invalid --domain\n");
if (!str_starts_with($out, '/') && !preg_match('/^[A-Za-z]:/', $out)) $out = getcwd() . '/' . $out;

$rrm = function (string $d) use (&$rrm) { if (!is_dir($d)) return; foreach (scandir($d) as $f) { if ($f === '.' || $f === '..') continue; is_dir("$d/$f") && !is_link("$d/$f") ? $rrm("$d/$f") : @unlink("$d/$f"); } @rmdir($d); };
$copy = function (string $src, string $dst, callable $skip = null) use (&$copy) {
    if (is_dir($src)) {
        @mkdir($dst, 0775, true);
        foreach (scandir($src) as $f) { if ($f === '.' || $f === '..') continue; if ($skip && $skip("$src/$f", $f)) continue; $copy("$src/$f", "$dst/$f", $skip); }
    } else { @mkdir(dirname($dst), 0775, true); copy($src, $dst); }
};
// storage keeps its folders and deny rules but none of the runtime content
$skip = function (string $path, string $name) use ($root): bool {
    $rel = ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');
    if (preg_match('#^(\.git|release|vendor/\.cache|tests|scratch)(/|$)#', $rel)) return true;
    if (preg_match('#^\.env$|^\.env\.(?!example$|production\.example$)#', $rel)) return true;
    if (preg_match('#^storage/(logs|media|branding|queue)/(?!\.gitkeep$|\.htaccess$)#', $rel)) return true;
    if ($rel === 'storage/setup.key' || str_ends_with($rel, '.log') || str_ends_with($rel, '.lock') || str_ends_with($rel, '.zip')) return true;
    return false;
};
$deny = "# Private folder: nothing here is meant to be served by the web server.\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";

$rrm($out); @mkdir($out, 0775, true);
$stage = $out . '/_stage';

// 1) private app
$app = "$stage/awan-inbox";
foreach (['app', 'bin', 'config', 'cron', 'database', 'docs', 'resources', 'routes', 'storage'] as $d) $copy("$root/$d", "$app/$d", $skip);
foreach (['composer.json', '.env.example', '.env.production.example', 'README.md', '.gitignore'] as $f) if (is_file("$root/$f")) copy("$root/$f", "$app/$f");
file_put_contents("$app/.htaccess", $deny); // even if the folder is ever exposed by mistake, the web server refuses everything
foreach (['logs', 'media', 'branding', 'queue'] as $d) { @mkdir("$app/storage/$d", 0775, true); if (!is_file("$app/storage/$d/.gitkeep")) file_put_contents("$app/storage/$d/.gitkeep", ''); }

// 2) public web root
$pub = "$stage/$domain";
$copy("$root/public", $pub, $skip);

// 3) single-folder fallback = everything, with the root .htaccess that routes to public/ and refuses private paths
$single = "$stage/awan-inbox-single";
$copy($app, $single);
$copy("$root/public", "$single/public", $skip);
copy("$root/.htaccess", "$single/.htaccess");

/** Zip a folder with a pure-PHP writer: forward-slash paths and UTF-8 names (Windows' own zip tools write backslashes, which break on Linux hosts), no extension needed. */
$zip = function (string $dir, string $zipPath): bool {
    $base = basename($dir);
    $fh = fopen($zipPath, 'wb'); if (!$fh) return false;
    $central = ''; $count = 0; $now = getdate();
    $dosTime = ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2);
    $dosDate = (($now['year'] - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
    $add = function (string $name, ?string $data) use ($fh, &$central, &$count, $dosTime, $dosDate) {
        $isDir = $data === null; $data ??= '';
        $crc = crc32($data); $usize = strlen($data);
        $comp = $isDir || $usize === 0 ? '' : gzdeflate($data, 6); $method = $comp === '' ? 0 : 8;
        $csize = strlen($comp); $offset = ftell($fh);
        fwrite($fh, pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $dosTime, $dosDate, $crc, $csize, $usize, strlen($name), 0) . $name . $comp);
        $attr = $isDir ? ((040755 << 16) | 0x10) : (0100644 << 16);
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x031E, 20, 0x0800, $method, $dosTime, $dosDate, $crc, $csize, $usize, strlen($name), 0, 0, 0, 0, $attr, $offset) . $name;
        $count++;
    };
    $add($base . '/', null);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = $base . '/' . str_replace(chr(92), '/', substr($f->getPathname(), strlen($dir) + 1));
        $f->isDir() ? $add($rel . '/', null) : $add($rel, (string)file_get_contents($f->getPathname()));
    }
    $cdOffset = ftell($fh); fwrite($fh, $central);
    fwrite($fh, pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), $cdOffset, 0));
    fclose($fh);
    return is_file($zipPath);
};
$ok = true;
foreach ([$app => 'awan-inbox.zip', $pub => "$domain.zip", $single => 'awan-inbox-single.zip'] as $dir => $name) {
    $good = $zip($dir, "$out/$name");
    printf("%-28s %s\n", $name, $good ? number_format(filesize("$out/$name")) . ' bytes' : 'FAILED');
    $ok = $ok && $good;
}
// keep the staged folders for inspection / manual upload
foreach ([$app, $pub, $single] as $d) { $to = "$out/" . basename($d); $rrm($to); rename($d, $to); }
@rmdir($stage);
echo $ok ? "\nPackages in $out\n" : "\nSome packages failed.\n";
exit($ok ? 0 : 1);
