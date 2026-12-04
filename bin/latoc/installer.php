<?php
/**
 * Bounded, fresh LATOC Multisite installer. GPL-2.0-or-later.
 * PHP CLI only. No hosting account defaults, upgrades, deletion or adoption.
 */
declare(strict_types=1);
const LATOC_INSTALLER_VERSION = '1.0.0';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function require_ok(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
function read_json(string $file): array {
    $value = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    require_ok(is_array($value), 'Expected a JSON object.'); return $value;
}
function atomic_json(string $file, array $value): void {
    $tmp = $file . '.' . bin2hex(random_bytes(8));
    require_ok(file_put_contents($tmp, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false, 'Cannot write private receipt.');
    chmod($tmp, 0600); require_ok(rename($tmp, $file), 'Cannot commit private receipt.');
}
function below(string $a, string $b): bool { return $a === $b || str_starts_with($a, $b . '/'); }
function directory(string $path): string {
    require_ok(str_starts_with($path, '/') && !str_contains($path, '..') && !str_contains($path, "\0"), 'Use an absolute canonical POSIX path.');
    $real = realpath($path);
    require_ok($real !== false && $real === rtrim($path, '/') && $real !== '/' && is_dir($real), 'Directory must exist, be canonical and contain no symlink components.'); return $real;
}
function inventory(string $root, array $exclude = []): array {
    $out = [];
    $walk = function(string $dir, string $relative = '') use (&$walk, &$out, $exclude): void {
        foreach (new DirectoryIterator($dir) as $entry) {
            if ($entry->isDot()) { continue; }
            $name = ltrim($relative . '/' . $entry->getFilename(), '/');
            require_ok(!preg_match('/[\x00-\x1f\x7f]/', $name), 'Control character in file name refused.');
            if (array_filter($exclude, static fn($x) => below($name, $x))) { continue; }
            require_ok(!$entry->isLink(), 'Symlink refused in installation/archive source.');
            if ($entry->isDir()) { $walk($entry->getPathname(), $name); }
            elseif ($entry->isFile()) { $out[$name] = hash_file('sha256', $entry->getPathname()); }
            else { throw new RuntimeException('Special file refused.'); }
        }
    };
    $walk($root); ksort($out); return $out;
}
function tree_hash(array $files): string { ksort($files); return hash('sha256', json_encode($files, JSON_UNESCAPED_SLASHES)); }
function process_run(array $argv, ?string $input = null, bool $allow_failure = false): array {
    $p = proc_open($argv, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['file', '/dev/null', 'a']], $pipes, null, null, ['bypass_shell' => true]);
    require_ok(is_resource($p), 'Cannot start required executable.');
    if ($input !== null) { fwrite($pipes[0], $input); } fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]); $code = proc_close($p);
    // Never echo raw subprocess errors/arguments: they can contain private configuration.
    require_ok($allow_failure || $code === 0, 'Executable failed: '.basename($argv[0]).'; inspect the named phase and host configuration privately.');
    return [$code, $out];
}
function wp(array $cfg, array $args, ?string $input = null, bool $allow_failure = false): array {
    return process_run(array_merge([$cfg['php_bin'], $cfg['wp_cli'], '--path=' . $cfg['root']], $args), $input, $allow_failure);
}
function database(array $cfg): mysqli {
    $d = $cfg['database'];
    try { $db = new mysqli($d['host'], $d['user'], $d['password'], $d['name'], $d['port']); }
    catch (mysqli_sql_exception $e) { throw new RuntimeException('Database connection failed; check private credentials/grants.'); }
    require_ok(!$db->connect_errno, 'Database connection failed.'); return $db;
}
function table_count(array $cfg): int {
    $db = database($cfg); $result = $db->query('SHOW TABLES'); $n = $result->num_rows; $db->close(); return $n;
}
function zip_files(string $file, string $folder): array {
    $zip = new ZipArchive(); require_ok($zip->open($file) === true, 'Cannot read plugin ZIP.'); $files = [];
    for ($i=0; $i<$zip->numFiles; ++$i) {
        $name = $zip->getNameIndex($i);
        require_ok(is_string($name) && str_starts_with($name, $folder . '/') && !str_contains($name, '..') && !str_contains($name, '\\') && !str_contains($name, "\0"), 'Unsafe ZIP member.');
        $zip->getExternalAttributesIndex($i, $opsys, $attr); require_ok((($attr >> 16) & 0170000) !== 0120000, 'ZIP symlink refused.');
        if (str_ends_with($name, '/')) { continue; }
        require_ok(!isset($files[$name]), 'Duplicate ZIP member.'); $files[$name] = hash('sha256', $zip->getFromIndex($i));
    }
    $zip->close(); require_ok((bool)$files, 'Empty plugin ZIP.'); return $files;
}
function load_configuration(string $file): array {
    $file = (string) realpath($file); require_ok(is_file($file) && (fileperms($file) & 0077) === 0, 'Private configuration must exist with mode0600.');
    $c = read_json($file); $c['_file'] = $file;
    require_ok(is_bool($c['local_http'] ?? null),'local_http must be an explicit boolean.');
    if(isset($c['http_basic'])) { foreach(['username','password'] as $key) { require_ok(is_string($c['http_basic'][$key] ?? null) && !preg_match('/[\r\n]/',$c['http_basic'][$key]),'Invalid private HTTP access configuration.'); } }
    $c['_apache_preamble']='';
    if(isset($c['apache_preamble_file'])) { $p=(string)realpath($c['apache_preamble_file']); require_ok(is_file($p) && (fileperms($p)&0077)===0,'Approved Apache preamble must be a private file.');$c['_apache_preamble']=file_get_contents($p); }
    foreach (['root','state','photos','backups','core_source','bundle'] as $key) { require_ok(is_string($c[$key] ?? null), 'Missing directory configuration.'); $c[$key] = directory($c[$key]); }
    foreach (['state','photos','backups','core_source','bundle'] as $key) { require_ok(!below($c[$key], $c['root']) && !below($c['root'], $c[$key]), 'Private/source directory overlaps document root.'); }
    if(isset($c['apache_preamble_file'])) { require_ok(!below((string)realpath($c['apache_preamble_file']),$c['root']),'Approved Apache preamble source must remain outside web root.'); }
    foreach (['state','photos','backups'] as $a) { foreach (['state','photos','backups'] as $b) { if ($a !== $b) { require_ok(!below($c[$a],$c[$b]), 'Private directories overlap.'); } } }
    foreach ([$file, $c['mail_file'] ?? ''] as $private) { require_ok(is_file($private) && !below((string)realpath($private),$c['root']) && (fileperms($private) & 0077) === 0, 'Config/mail must be private, outside web root, mode0600.'); }
    require_ok(($c['format'] ?? null) === 1 && preg_match('/^[a-zA-Z0-9-]{8,80}$/', $c['installation_id'] ?? '') === 1, 'Invalid configuration version/installation ID.');
    $url = parse_url($c['url'] ?? '');
    require_ok(is_array($url) && isset($url['host']) && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment']) && in_array($url['path'] ?? '', ['', '/'], true) && !str_ends_with($c['url'], '/'), 'Use a canonical domain-root URL without trailing slash.');
    require_ok(($url['scheme'] ?? '') === 'https' || (($c['local_http'] ?? false) === true && ($url['scheme'] ?? '') === 'http' && str_ends_with($url['host'], '.test')), 'HTTPS required except explicit local .test rehearsal.');
    require_ok(!$c['local_http'] || str_ends_with($url['host'],'.test'),'Local/capture mode is restricted to reserved .test hosts.');
    require_ok(in_array($c['php_branch'] ?? '', ['8.2','8.4'], true) && PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION === $c['php_branch'], 'Installer process must use selected PHP8.2/8.4 branch.');
    foreach (['mysqli','fileinfo','exif','gd','openssl','zip'] as $ext) { require_ok(extension_loaded($ext), 'Required CLI extension missing: ' . $ext); }
    foreach (['php_bin','wp_cli'] as $k) { require_ok(is_file($c[$k] ?? '') && is_readable($c[$k]), 'Explicit PHP/WP-CLI executable missing.'); }
    [$status,$version] = process_run([$c['php_bin'],'-r','echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;']); require_ok(trim($version) === $c['php_branch'], 'Configured PHP executable branch differs.');
    $d = $c['database'] ?? [];
    require_ok(preg_match('/^[A-Za-z0-9_]{1,64}$/',$d['name'] ?? '') === 1 && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,30}_$/',$d['prefix'] ?? '') === 1 && is_int($d['port'] ?? null), 'Invalid database name/prefix/port.');
    foreach (['host','user','password'] as $k) { require_ok(is_string($d[$k] ?? null) && $d[$k] !== '' && !str_contains($d[$k],"\0"), 'Missing database setting.'); }
    require_ok(preg_match('/^[A-Za-z0-9_-]{1,60}$/',$c['administrator']['login'] ?? '') === 1 && filter_var($c['administrator']['email'] ?? '', FILTER_VALIDATE_EMAIL) && strlen($c['administrator']['password'] ?? '') >= 20, 'Supply independent administrator and strong password.');
    foreach (($c['protected_roots'] ?? []) as $protected) { $protected=directory($protected); foreach (['root','state','photos','backups'] as $key) { require_ok(!below($c[$key],$protected) && !below($protected,$c[$key]), 'Target overlaps protected existing installation.'); } }
    require_ok(!in_array($d['name'], $c['protected_databases'] ?? [], true), 'Protected database refused.');
    $policy=read_json($c['mail_file']); require_ok(($policy['site_url'] ?? '') === $c['url'] && in_array($policy['mode'] ?? '', ['blocked','capture','smtp'],true), 'Mail policy must bind this exact URL and mode.');
    require_ok(($policy['mode'] ?? '') !== 'capture' || ($c['local_http'] ?? false), 'Captured mail is local-only.');
    require_ok(in_array($policy['recipient_policy'] ?? 'allowlist',['allowlist','any'],true) && (($policy['recipient_policy'] ?? 'allowlist')==='allowlist' || (($policy['mode'] ?? '')==='smtp' && isset($c['http_basic']) && !($c['local_http'] ?? false))), 'Open recipients need SMTP mode on a hosted site behind private HTTP access.');
    $manifest=read_json($c['bundle'].'/manifest.json');
    require_ok(hash_equals($c['manifest_sha256'] ?? '', hash_file('sha256',$c['bundle'].'/manifest.json')), 'Pinned manifest hash mismatch.');
    require_ok(($manifest['format'] ?? null) === 1 && ($manifest['installer_version'] ?? '') === LATOC_INSTALLER_VERSION, 'Unsupported package format/installer version.');
    foreach ($manifest['files'] as $name=>$sha) { require_ok(basename($name)===$name && is_file($c['bundle'].'/'.$name) && hash_equals($sha,hash_file('sha256',$c['bundle'].'/'.$name)), 'Package file checksum mismatch.'); }
    $profile=read_json($c['bundle'].'/profile.json'); require_ok(is_string($profile['rights_review'] ?? null) && trim($profile['rights_review'])!=='' && ($profile['approved_for_this_deployment'] ?? false) === true, 'Separate deployment content/asset rights review required.');
    foreach (array_merge($profile['seed_scripts'],$profile['reading_plans']) as $name) { require_ok(isset($manifest['files'][$name]) && basename($name)===$name, 'Unpinned profile input.'); }
    $core=inventory($c['core_source']); require_ok(tree_hash($core)===$manifest['core_sha256'], 'Core source fingerprint mismatch.');
    require_ok(!isset($core['wp-config.php']) && isset($core['wp-includes/version.php']), 'Supply pristine WordPress core without configuration.');
    require_ok(preg_match('/\$wp_version\s*=\s*[\x27\x22]'.preg_quote($manifest['core_version'],'/').'[\x27\x22]/',file_get_contents($c['core_source'].'/wp-includes/version.php'))===1, 'Pinned core version mismatch.');
    $c['_manifest']=$manifest; $c['_profile']=$profile; $c['_core']=$core;
    $c['_config_hash']=hash_file('sha256',$file); return $c;
}
function journal(array $c): ?array { $f=$c['state'].'/installation.json'; return is_file($f)?read_json($f):null; }
function check_owned(array $c, array $j): void {
    require_ok(($j['installation_id'] ?? '')===$c['installation_id'] && ($j['config_sha256'] ?? '')===$c['_config_hash'] && ($j['manifest_sha256'] ?? '')===$c['manifest_sha256'], 'Installation/configuration/build mismatch; no adoption or implicit upgrade.');
    if(isset($j['installer_code_sha256'])) { require_ok($j['installer_code_sha256']===installer_hash(),'Installer code changed; reviewed recovery/upgrade required.'); }
    $marker=$c['root'].'/.latoc-owner.json';
    $initial=$c['_apache_preamble']!==''?['.htaccess'=>hash('sha256',$c['_apache_preamble'])]:[];
    if(!is_file($marker) && ($j['status'] ?? '')==='installing' && !($j['completed'] ?? []) && inventory($c['root'])===$initial && table_count($c)===0) { return; }
    require_ok(is_file($marker) && read_json($marker) === ['installation_id'=>$c['installation_id'],'state'=>$c['state']], 'Document-root ownership marker mismatch.');
}
function expected_files(array $c): array {
    $files=$c['_core'];
    foreach ($c['_manifest']['plugins'] as $plugin=>$zip) { foreach(zip_files($c['bundle'].'/'.$zip,$plugin) as $name=>$sha) { $files['wp-content/plugins/'.$name]=$sha; } }
    $files['wp-config.php']=hash('sha256',configuration_php($c));
    $files['.htaccess']=hash('sha256',rewrites($c));
    $files['.latoc-owner.json']=hash('sha256',json_encode(['installation_id'=>$c['installation_id'],'state'=>$c['state']],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
    $files['wp-content/mu-plugins/latoc-operator.php']=hash_file('sha256',__DIR__.'/runtime.php'); return $files;
}
function check_code(array $c, bool $complete): void {
    $expected=expected_files($c); $actual=inventory($c['root'],['wp-content/uploads']);
    foreach($actual as $name=>$sha) { if(!$complete && $name==='.htaccess' && $c['_apache_preamble']!=='' && $sha===hash('sha256',$c['_apache_preamble'])) { continue; } require_ok(isset($expected[$name]) && hash_equals($expected[$name],$sha),'Unexpected/modified installed code; refused before WordPress load.'); }
    if($complete) { require_ok(count($expected)===count($actual),'Installed code missing; explicit recovery needed.'); }
}
function preflight(array $c): ?array {
    $j=journal($c);
    if($j) { check_owned($c,$j); check_code($c,($j['status'] ?? '')==='complete'); }
    else {
        $existing=inventory($c['root']);
        $approved=$c['_apache_preamble']!==''?['.htaccess'=>hash('sha256',$c['_apache_preamble'])]:[];
        require_ok($existing===[] || $existing===$approved,'Unknown nonempty document root refused before WordPress load.');
        require_ok(count(iterator_to_array(new FilesystemIterator($c['state'])))===0,'Unknown nonempty state directory refused.');
        require_ok(count(iterator_to_array(new FilesystemIterator($c['photos'])))===0,'Unknown nonempty photo directory refused.');
        require_ok(table_count($c)===0,'Database is nonempty; existing single-site/network adoption refused.');
    }
    foreach(['root','state','photos','backups'] as $key) { require_ok(is_writable($c[$key]),'CLI cannot write configured directory: '.$key); }
    foreach([['tar','--help'],['gzip','--help'],['mysql','--version'],['mysqldump','--version']] as $binary) { process_run($binary); }
    wp($c,['--info']); return $j;
}
function configuration_php(array $c): string {
    $config=var_export($c['_file'],true); $state=var_export($c['state'],true);
    return "<?php\n// Installer-owned pointer. Secrets remain outside the document root.\n".
    '$c=json_decode(file_get_contents('.$config.'),true,512,JSON_THROW_ON_ERROR);' . "\n" .
    '$keys=json_decode(file_get_contents('.$state.'.\'/salts.json\'),true,512,JSON_THROW_ON_ERROR);foreach($keys as $k=>$v){define($k,$v);}' . "\n" .
    'define("DB_NAME",$c["database"]["name"]);define("DB_USER",$c["database"]["user"]);define("DB_PASSWORD",$c["database"]["password"]);define("DB_HOST",$c["database"]["host"].":".$c["database"]["port"]);define("DB_CHARSET","utf8mb4");define("DB_COLLATE","");$table_prefix=$c["database"]["prefix"];' . "\n" .
    'define("WP_ALLOW_MULTISITE",true);define("MULTISITE",true);define("SUBDOMAIN_INSTALL",false);define("DOMAIN_CURRENT_SITE",parse_url($c["url"],PHP_URL_HOST).(parse_url($c["url"],PHP_URL_PORT)?":".parse_url($c["url"],PHP_URL_PORT):""));define("PATH_CURRENT_SITE","/");define("SITE_ID_CURRENT_SITE",1);define("BLOG_ID_CURRENT_SITE",1);' . "\n" .
    'define("DISABLE_WP_CRON",true);define("AUTOMATIC_UPDATER_DISABLED",true);define("DISALLOW_FILE_MODS",true);define("WP_DEBUG",false);define("WP_ENVIRONMENT_TYPE",$c["local_http"]?"local":"staging");define("JLIFE_PHOTO_DIR",$c["photos"]);define("JLIFE_MAIL_ENABLED",false);define("JLIFE_INSTALL_STATE",$c["state"]);define("JLIFE_INSTALL_MAIL",$c["mail_file"]);' . "\n" .
    'if(!defined("ABSPATH")){define("ABSPATH",__DIR__."/");}' . "\n" .
    // WP-CLI only accepts a config whose wp-settings.php require starts its own line.
    'require_once ABSPATH."wp-settings.php";' . "\n";
}
function rewrite_rules(): string {
    return "RewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?wp-admin$ \$1wp-admin/ [R=301,L]\nRewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content|admin|includes).*) \$2 [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?(.*\\.php)$ \$2 [L]\nRewriteRule . index.php [L]\n";
}
function rewrites(array $c): string { return ($c['_apache_preamble']!==''?$c['_apache_preamble']."\n":'').rewrite_rules(); }
function install_rewrites(array $c): void {
    $file=$c['root'].'/.htaccess';
    if($c['_apache_preamble']!=='' && is_file($file) && hash_file('sha256',$file)===hash('sha256',$c['_apache_preamble'])) {
        require_ok(file_put_contents($file,rewrites($c),LOCK_EX)!==false,'Cannot preserve approved Apache preamble.');
    } else { put_known($file,rewrites($c)); }
}
function put_known(string $file, string $content, int $mode=0644): void {
    if(is_file($file)) { require_ok(hash_equals(hash('sha256',$content),hash_file('sha256',$file)),'Existing managed file differs: '.basename($file)); return; }
    if(!is_dir(dirname($file))) { create_managed_directory(dirname($file),$mode===0600?0700:0755); }
    require_ok(file_put_contents($file,$content,LOCK_EX)!==false,'Cannot write managed file.'); chmod($file,$mode);
}
function create_managed_directory(string $directory, int $mode): void {
    require_ok(!is_link($directory),'Managed directory cannot be a symlink.');
    if(is_dir($directory)) { return; }
    create_managed_directory(dirname($directory),$mode);
    require_ok(mkdir($directory,$mode),'Cannot create managed directory.');
    // mkdir is filtered by the installer's 0077 mask. Set only directories this
    // operation just created; never normalize an operator's existing ancestors.
    require_ok(chmod($directory,$mode),'Cannot set new managed directory mode.');
}
function http_request(array $c, string $path): string {
    $origin=$c['probe_origin'] ?? $c['url'];
    require_ok($origin===$c['url'] || ($c['local_http'] ?? false),'Alternate probe origin is local-only.');
    $headers='Host: '.parse_url($c['url'],PHP_URL_HOST).(parse_url($c['url'],PHP_URL_PORT)?':'.parse_url($c['url'],PHP_URL_PORT):'')."\r\n";
    if(isset($c['http_basic'])) { $headers.='Authorization: Basic '.base64_encode($c['http_basic']['username'].':'.$c['http_basic']['password'])."\r\n"; }
    $context=stream_context_create(['http'=>['timeout'=>15,'follow_location'=>0,'ignore_errors'=>false,'header'=>$headers],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $body=@file_get_contents($origin.$path,false,$context); require_ok(is_string($body),'Web probe failed: check private access, TLS, document root and rewrite configuration.'); return $body;
}
function web_probe(array $c): array {
    $name='latoc-probe-'.bin2hex(random_bytes(16)).'.php'; $nonce=bin2hex(random_bytes(32));
    $paths=var_export([$c['state'].'/mail',$c['photos'].'/site-1'],true); $config=var_export($c['_file'],true); $salts=var_export($c['state'].'/salts.json',true);
    $code='<?php ini_set("display_errors","0");if(time()>'.(time()+60).'||!hash_equals('.var_export(hash('sha256',$nonce),true).',hash("sha256",$_GET["token"]??""))){http_response_code(404);exit;} $ok=is_readable('.$config.')&&is_readable('.$salts.'); foreach('.$paths.' as $dir){$f=$dir."/probe-".bin2hex(random_bytes(12));$h=@fopen($f,"x");if(!$h){$ok=false;continue;}fwrite($h,"synthetic");fclose($h);$ok=$ok&&file_get_contents($f)==="synthetic";unlink($f);} $ext=[];foreach(["mysqli","gd","exif","fileinfo","openssl"] as $e){$ext[$e]=extension_loaded($e);}header("Content-Type: application/json");echo json_encode(["php"=>PHP_VERSION,"storage"=>$ok,"extensions"=>$ext]);';
    put_known($c['root'].'/'.$name,$code);
    try { $result=json_decode(http_request($c,'/'.$name.'?token='.$nonce),true,512,JSON_THROW_ON_ERROR); }
    finally { unlink($c['root'].'/'.$name); }
    require_ok(($result['storage'] ?? false) && str_starts_with($result['php'] ?? '',$c['php_branch'].'.') && !in_array(false,$result['extensions'] ?? [false],true),'Web PHP branch/extensions/config-read/private-storage permissions failed. Ask operator to fix identity/ACLs; no blanket chmod/chown.'); return $result;
}
function prepare(array $c): array {
    $j=['installation_id'=>$c['installation_id'],'config_sha256'=>$c['_config_hash'],'manifest_sha256'=>$c['manifest_sha256'],'installer_version'=>LATOC_INSTALLER_VERSION,'installer_code_sha256'=>installer_hash(),'status'=>'installing','completed'=>[]];
    atomic_json($c['state'].'/installation.json',$j);
    ensure_prepared($c); return $j;
}
function ensure_prepared(array $c): void {
    atomic_json($c['root'].'/.latoc-owner.json',['installation_id'=>$c['installation_id'],'state'=>$c['state']]);
    foreach([$c['state'].'/mail',$c['photos'].'/site-1'] as $dir) { if(!is_dir($dir)) { mkdir($dir,0700); } }
    if(!is_file($c['state'].'/salts.json')) { $salts=[]; foreach(['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $key) { $salts[$key]=bin2hex(random_bytes(64)); } atomic_json($c['state'].'/salts.json',$salts); }
}
function phase(array $c, array &$j, string $name, callable $run): void {
    if(in_array($name,$j['completed'],true)) { return; }
    $j['phase']=$name; atomic_json($c['state'].'/installation.json',$j); echo 'Phase: '.$name."\n";
    $run(); $j['completed'][]=$name; unset($j['phase']); atomic_json($c['state'].'/installation.json',$j);
}
function complete(array $c, array &$j): void {
    check_code($c,true); $web=web_probe($c); [, $wp]=wp($c,['eval-file',__DIR__.'/wordpress.php',$c['_file'],'verify']);
    require_ok(is_array(json_decode(http_request($c,'/wp-json/'),true)),'REST/rewrite verification failed.');
    $j['status']='complete'; $j['web']=$web; $j['wordpress']=json_decode($wp,true,512,JSON_THROW_ON_ERROR); $j['code_sha256']=tree_hash(inventory($c['root'],['wp-content/uploads'])); $j['installer_code_sha256']=installer_hash(); $j['application_commit']=$c['_manifest']['application_commit']; $j['content_version']=$c['_profile']['version']; $j['verified_at']=gmdate('c'); atomic_json($c['state'].'/installation.json',$j);
}
function installer_hash(): string { $files=[];foreach(['installer.php','wordpress.php','runtime.php'] as $name){$files[$name]=hash_file('sha256',__DIR__.'/'.$name);}return tree_hash($files); }
function install(array $c, bool $resume): void {
    $j=preflight($c);
    if($j && $j['status']==='complete') { complete($c,$j); echo "Matching completed installation: no content/account changes.\n"; return; }
    require_ok(!$j || $resume,'Interrupted installation: inspect phase, then use resume explicitly.');
    $j ??= prepare($c);
    ensure_prepared($c);
    phase($c,$j,'core',function() use($c) { foreach($c['_core'] as $name=>$hash) { if($name!=='.htaccess') { put_known($c['root'].'/'.$name,file_get_contents($c['core_source'].'/'.$name)); } } put_known($c['root'].'/wp-config.php',configuration_php($c),0600);install_rewrites($c);put_known($c['root'].'/wp-content/mu-plugins/latoc-operator.php',file_get_contents(__DIR__.'/runtime.php')); });
    phase($c,$j,'web-permissions',static fn()=>web_probe($c));
    phase($c,$j,'network',function() use($c) {
        [$code]=wp($c,['core','is-installed','--network'],null,true);
        if($code!==0) { require_ok(table_count($c)===0,'Partially installed database: retain it and use a fresh generation or reviewed manual repair; never auto-reset.'); wp($c,['core','multisite-install','--url='.$c['url'],'--title='.$c['_profile']['title'],'--admin_user='.$c['administrator']['login'],'--admin_email='.$c['administrator']['email'],'--skip-email','--skip-config','--prompt=admin_password'],$c['administrator']['password']."\n"); }
        wp($c,['eval-file',__DIR__.'/wordpress.php',$c['_file'],'bind']);
    });
    foreach($c['_manifest']['plugins'] as $plugin=>$archive) {
        phase($c,$j,'plugin-'.$plugin,function() use($c,$plugin,$archive) {
            $zip=new ZipArchive();$zip->open($c['bundle'].'/'.$archive);foreach(zip_files($c['bundle'].'/'.$archive,$plugin) as $name=>$hash) { put_known($c['root'].'/wp-content/plugins/'.$name,$zip->getFromName($name)); }$zip->close();
            wp($c,['plugin','activate',$plugin]);
        });
    }
    phase($c,$j,'content',static fn()=>wp($c,['eval-file',__DIR__.'/wordpress.php',$c['_file'],'content']));
    complete($c,$j); echo "Installation verified; pages remain drafts, reminders off.\n";
}
function archive(string $dir, string $file): void { process_run(['tar','-czf',$file,'-C',$dir,'.']); chmod($file,0600); }
function export_database(array $c, string $file): void { wp($c,['db','export',$file,'--single-transaction','--skip-comments','--compact','--skip-extended-insert','--order-by-primary','--skip-add-locks']); chmod($file,0600); }
function backup(array $c, string $name): void {
    $j=preflight($c); require_ok($j && $j['status']==='complete','Verified complete installation required.');
    require_ok(preg_match('/^[a-zA-Z0-9-]{1,60}$/',$name)===1,'Use a new backup name, not a path.'); $dest=$c['backups'].'/'.$name; require_ok(!file_exists($dest),'Backup exists; retain it and choose another name.'); mkdir($dest,0700);
    put_known($c['state'].'/maintenance','Installer snapshot in progress',0600);
    try {
        $before=inventory($c['root']); $photos=inventory($c['photos']); $state=inventory($c['state']); $configuration_hash=hash_file('sha256',$c['_file']); $mail_hash=hash_file('sha256',$c['mail_file']);
        export_database($c,$dest.'/database.sql'); archive($c['root'],$dest.'/wordpress.tar.gz'); archive($c['photos'],$dest.'/photos.tar.gz'); archive($c['state'],$dest.'/state.tar.gz');
        require_ok($before===inventory($c['root']) && $photos===inventory($c['photos']) && $state===inventory($c['state']),'Files changed during snapshot; retain incomplete backup and retry during controlled maintenance.');
        $second=$dest.'/database-check.sql'; export_database($c,$second);require_ok(hash_file('sha256',$dest.'/database.sql')===hash_file('sha256',$second),'Database changed during snapshot; retain incomplete backup and retry.');unlink($second);
        require_ok($configuration_hash===hash_file('sha256',$c['_file']) && $mail_hash===hash_file('sha256',$c['mail_file']),'Private configuration changed during snapshot.');
        copy($c['_file'],$dest.'/configuration.json');copy($c['mail_file'],$dest.'/mail.json');chmod($dest.'/configuration.json',0600);chmod($dest.'/mail.json',0600);
        atomic_json($dest.'/manifest.json',['format'=>1,'installer_version'=>LATOC_INSTALLER_VERSION,'url'=>$c['url'],'prefix'=>$c['database']['prefix'],'receipt'=>$j,'files'=>inventory($dest),'wordpress_files'=>$before,'photo_files'=>$photos,'state_files'=>$state]);
        echo 'Backup complete. Pin manifest SHA256: '.hash_file('sha256',$dest.'/manifest.json')."\n";
    } finally { unlink($c['state'].'/maintenance'); }
}
function extract_archive(string $archive, string $dest, array $expected): void {
    [, $types]=process_run(['tar','-tvzf',$archive]); foreach(explode("\n",trim($types)) as $line) { require_ok(in_array($line[0] ?? '',['-','d'],true),'Backup links/special members refused before extraction.'); }
    [, $names]=process_run(['tar','-tzf',$archive]); foreach(explode("\n",trim($names)) as $name) { require_ok(!str_starts_with($name,'/') && !str_contains($name,'..') && !str_contains($name,'\\'),'Unsafe backup archive member.'); }
    mkdir($dest,0700); process_run(['tar','-xzf',$archive,'--no-same-owner','-C',$dest]); require_ok(inventory($dest)===$expected,'Restored archive file hashes differ.');
}
function restore(array $c, string $source, string $sha): void {
    require_ok(preflight($c)===null,'Restore target must be fresh and empty.'); $source=directory($source);
    require_ok(hash_equals($sha,hash_file('sha256',$source.'/manifest.json')),'Backup manifest pin mismatch.'); $m=read_json($source.'/manifest.json');
    require_ok(($m['format'] ?? null)===1 && ($m['installer_version'] ?? '')===LATOC_INSTALLER_VERSION && $m['prefix']===$c['database']['prefix'] && $m['receipt']['manifest_sha256']===$c['manifest_sha256'],'Backup version/package/prefix mismatch.');
    foreach($m['files'] as $name=>$hash) { require_ok(basename($name)===$name && hash_equals($hash,hash_file('sha256',$source.'/'.$name)),'Backup checksum mismatch.'); }
    $source_configuration=read_json($source.'/configuration.json');
    require_ok($source_configuration['administrator']['login']===$c['administrator']['login'],'Restore keeps the source administrator login; supply new target password/email explicitly.');
    require_ok((read_json($c['mail_file'])['mode'] ?? '')!=='smtp','Real delivery must remain blocked during restore.');
    require_ok($m['receipt']['installation_id']!==$c['installation_id'],'Scratch/recovery generation needs a new installation ID and independent target.');
    $j=prepare($c); $j['status']='restoring'; atomic_json($c['state'].'/installation.json',$j); $work=$c['state'].'/recovery-source';mkdir($work,0700);
    extract_archive($source.'/wordpress.tar.gz',$work.'/wordpress',$m['wordpress_files']);extract_archive($source.'/photos.tar.gz',$work.'/photos',$m['photo_files']);extract_archive($source.'/state.tar.gz',$work.'/state',$m['state_files']);
    foreach($m['wordpress_files'] as $name=>$hash) { if(!in_array($name,['wp-config.php','.latoc-owner.json','.htaccess'],true)) { put_known($c['root'].'/'.$name,file_get_contents($work.'/wordpress/'.$name)); } }
    put_known($c['root'].'/wp-config.php',configuration_php($c),0600);
    install_rewrites($c);
    foreach($m['photo_files'] as $name=>$hash) { put_known($c['photos'].'/'.$name,file_get_contents($work.'/photos/'.$name),0600); }
    check_code($c,true); web_probe($c);
    wp($c,['db','import',$source.'/database.sql']); $test=$c['state'].'/restored-database.sql'; export_database($c,$test);
    require_ok(hash_equals($m['files']['database.sql'],hash_file('sha256',$test)),'Raw restored database differs before URL/identity rebind; retain target for inspection.');
    if($m['url']!==$c['url']) {
        // Bind network routing before loading WordPress at the scratch hostname.
        $db=database($c); $prefix=$c['database']['prefix'];
        $domain=parse_url($c['url'],PHP_URL_HOST).(parse_url($c['url'],PHP_URL_PORT)?':'.parse_url($c['url'],PHP_URL_PORT):'');
        foreach([$prefix.'site'=>'id',$prefix.'blogs'=>'blog_id'] as $table=>$id_column) { $statement=$db->prepare("UPDATE `$table` SET domain=? WHERE `$id_column`=1"); $statement->bind_param('s',$domain); $statement->execute(); }
        $statement=$db->prepare("UPDATE `{$prefix}options` SET option_value=? WHERE option_name IN ('home','siteurl')");$statement->bind_param('s',$c['url']);$statement->execute();$db->close();
        wp($c,['search-replace',$m['url'],$c['url'],'--all-tables-with-prefix','--precise','--skip-columns=guid','--report-changed-only']);
    }
    wp($c,['eval-file',__DIR__.'/wordpress.php',$c['_file'],'restore-bind']);
    wp($c,['user','update',$c['administrator']['login'],'--user_email='.$c['administrator']['email'],'--prompt=user_pass'],$c['administrator']['password']."\n");
    $j['restore']=['source_manifest_sha256'=>$sha,'raw_database_match'=>true,'all_archive_files_match'=>true,'url_rebound'=>$m['url']!==$c['url'],'independent_salts'=>true,'administrator_credentials_rebound'=>true]; complete($c,$j); echo "Matched restore verified in new independent generation; prior installation untouched.\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    umask(0077); $lock=null;
    try {
        require_ok(PHP_VERSION_ID>=80200 && DIRECTORY_SEPARATOR==='/', 'PHP8.2+ on POSIX required.');
        $command=$argv[1] ?? ''; $options=[];
        foreach(array_slice($argv,2) as $arg) { require_ok(preg_match('/^--([a-z][a-z0-9_-]*)=(.+)$/s',$arg,$match)===1 && !isset($options[$match[1]]),'Use unique --key=value arguments.');$options[$match[1]]=$match[2]; }
        $c=load_configuration($options['config'] ?? '');
        if($command==='preflight') { $j=preflight($c); echo json_encode(['target'=>$j?'owned':'fresh','status'=>$j['status'] ?? 'empty','php'=>PHP_VERSION,'web_check'=>'required during install/verify','writes'=>false])."\n"; exit; }
        // Lock before a mutation; do not create files in an unrecognized target.
        preflight($c); $lock=fopen($c['_file'],'r');require_ok(flock($lock,LOCK_EX|LOCK_NB),'Another installer operation holds this configuration lock.');
        if($command==='install'||$command==='resume') { require_ok((journal($c)['status'] ?? '')!=='restoring','Interrupted restore: retain it and restore into a new empty generation.');install($c,$command==='resume'); }
        elseif($command==='verify') { $j=preflight($c);require_ok($j && $j['status']==='complete','Complete installation required.');complete($c,$j);echo "Installation verified.\n"; }
        elseif($command==='backup') { backup($c,$options['name'] ?? ''); }
        elseif($command==='restore') { restore($c,$options['source'] ?? '',$options['sha256'] ?? ''); }
        else { throw new RuntimeException('Use preflight, install, resume, verify, backup --name, or restore --source --sha256.'); }
    } catch(Throwable $error) { fwrite(STDERR,'Refused: '.$error->getMessage()."\n"); exit(1); }
    finally { if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);} }
}
