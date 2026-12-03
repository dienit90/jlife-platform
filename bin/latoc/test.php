<?php
/** Dependency-free installer safety checks, no WordPress/database. GPL-2.0-or-later. */
declare(strict_types=1);
require __DIR__.'/installer.php';
$filters=[];
function add_filter($name,$callback,$priority=10,$args=1): void { global $filters; $filters[$name][]=$callback; }
function add_action($name,$callback,$priority=10,$args=1): void {}
function home_url(): string { return 'https://example.test'; }
function untrailingslashit($value): string { return rtrim($value,'/'); }
function is_email($value) { return filter_var($value,FILTER_VALIDATE_EMAIL); }
function wp_json_encode($value): string { return json_encode($value); }
$count=0;
function check(bool $ok,string $name): void { global $count;require_ok($ok,$name);++$count;echo 'PASS '.$name."\n"; }
function refuses(callable $run,string $name): void { try{$run();}catch(RuntimeException $e){check(true,$name);return;}throw new RuntimeException('Expected refusal: '.$name); }
$dir=sys_get_temp_dir().'/latoc-tool-test-'.bin2hex(random_bytes(10));mkdir($dir,0700);
try {
    check(below('/a/b','/a')&&!below('/ab','/a'),'path boundary is component-based');
    check(tree_hash(['b'=>'2','a'=>'1'])===tree_hash(['a'=>'1','b'=>'2']),'fingerprint order independent');
    mkdir($dir.'/root');mkdir($dir.'/state');
    file_put_contents($dir.'/root/index.php','<?php throw new Exception("MUST NEVER EXECUTE");');
    refuses(static fn()=>preflight(['root'=>$dir.'/root','state'=>$dir.'/state','_apache_preamble'=>'']),'unknown nonempty root refused without WordPress/database load');
    put_known($dir.'/managed','first');put_known($dir.'/managed','first');
    refuses(static fn()=>put_known($dir.'/managed','second'),'managed bytes never overwritten on drift');
    check(file_get_contents($dir.'/managed')==='first','drift refusal preserves bytes');
    $zip=new ZipArchive();$zip->open($dir.'/valid.zip',ZipArchive::CREATE);$zip->addFromString('example/example.php','<?php // synthetic');$zip->close();
    check(count(zip_files($dir.'/valid.zip','example'))===1,'valid pinned layout accepted');
    foreach(['example/../escape.php','wrong/example.php','/example/root.php','example\\escape.php'] as $i=>$member){$zip=new ZipArchive();$zip->open($dir.'/bad'.$i.'.zip',ZipArchive::CREATE);$zip->addFromString($member,'synthetic');$zip->close();refuses(static fn()=>zip_files($dir.'/bad'.$i.'.zip','example'),'unsafe ZIP layout '.$i);}
    symlink($dir.'/root',$dir.'/link');refuses(static fn()=>directory($dir.'/link'),'symlink directory refused');
    refuses(static fn()=>inventory($dir),'symlink in archive source refused');unlink($dir.'/link');
    atomic_json($dir.'/receipt.json',['format'=>1]);check((fileperms($dir.'/receipt.json')&0077)===0,'private receipt permissions');
    check(read_json($dir.'/receipt.json')===['format'=>1],'atomic receipt round trip');
    define('ABSPATH',$dir.'/root/');define('WP_CLI',true);define('JLIFE_INSTALL_STATE',$dir.'/state');define('JLIFE_INSTALL_MAIL',$dir.'/mail.json');mkdir($dir.'/state/mail',0700);
    require __DIR__.'/runtime.php';
    $guard=$filters['pre_wp_mail'][0];$message=['to'=>['tester@example.test'],'subject'=>'synthetic','message'=>'synthetic','headers'=>[]];
    atomic_json($dir.'/mail.json',['site_url'=>'https://example.test','mode'=>'blocked']);check($guard(null,$message)===false,'blocked mode cannot dispatch');
    atomic_json($dir.'/mail.json',['site_url'=>'https://wrong.test','mode'=>'capture']);check($guard(null,$message)===false,'wrong site binding cannot dispatch');
    atomic_json($dir.'/mail.json',['site_url'=>'https://example.test','mode'=>'capture']);check($guard(null,$message)===true,'local capture accepts synthetic mail');
    check((fileperms($dir.'/state/mail/messages.jsonl')&0077)===0,'captured codes owner-only');
    $outside=$message;$outside['to']=['tester@example.org'];check($guard(null,$outside)===false,'capture rejects real-domain recipient');
    $cc=$message;$cc['headers']="  BcC : outsider@example.test";check($guard(null,$cc)===false,'hidden Bcc cannot bypass roster');
    $policy=['site_url'=>'https://example.test','mode'=>'smtp','approved_recipients'=>['tester@example.test'],'host'=>'smtp.example.test','port'=>465,'encryption'=>'ssl','username'=>'synthetic','password'=>'synthetic','from_email'=>'sender@example.test','from_name'=>'Synthetic'];
    atomic_json($dir.'/mail.json',$policy);check($guard(null,$message)===null,'approved SMTP recipient reaches configured transport');
    $outside['to']=['other@example.test'];check($guard(null,$outside)===false,'SMTP blocks non-roster recipient');
    check($guard(false,$message)===false,'mail guard preserves earlier refusal');
    $policy['encryption']='';atomic_json($dir.'/mail.json',$policy);check($guard(null,$message)===false,'unencrypted SMTP refused');
    file_put_contents($dir.'/mail.json','{broken');check($guard(null,$message)===false,'broken mail policy fails closed');
    echo $count." safety checks passed.\n";
} finally {
    // Only the random test directory created above; no operator cleanup/reset.
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $item){if($item->isDir()&&!$item->isLink()){rmdir($item->getPathname());}else{unlink($item->getPathname());}}rmdir($dir);
}
