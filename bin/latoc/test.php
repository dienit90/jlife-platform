<?php
/** Dependency-free installer safety checks, no WordPress/database. GPL-2.0-or-later. */
declare(strict_types=1);
require __DIR__.'/installer.php';
$filters=[];
function add_filter($name,$callback,$priority=10,$args=1): void { global $filters; $filters[$name][]=$callback; }
function remove_filter($name,$callback,$priority=10): void { global $filters; $filters[$name]=array_values(array_filter($filters[$name] ?? [],static fn($f)=>$f!==$callback)); }
function add_action($name,$callback,$priority=10,$args=1): void { global $actions; $actions[$name][$priority][]=$callback; }
function remove_action($name,$callback,$priority=10): void { global $actions; $actions[$name][$priority]=array_values(array_filter($actions[$name][$priority] ?? [],static fn($f)=>$f!==$callback)); }
#[AllowDynamicProperties]
class Synthetic_Mailer {
    public $Mailer='mail';
    public static $smtp=0,$mail=0,$before=null,$fail=false;
    public function __construct($exceptions=true) {}
    public function isSMTP(): void { $this->Mailer='smtp'; }
    public function setFrom($address,$name,$automatic): void {}
    public function clearReplyTos(): void {}
    public function addReplyTo($address): void {}
    public function smtpClose(): void {}
}
function wp_mail($to,$subject,$message,$headers=[],$attachments=[],$embeds=[]): bool {
    global $phpmailer,$actions;
    if(Synthetic_Mailer::$before){(Synthetic_Mailer::$before)();}
    if(!$phpmailer){$phpmailer=new Synthetic_Mailer();}
    $hooks=$actions['phpmailer_init'] ?? [];ksort($hooks);foreach($hooks as $callbacks){foreach($callbacks as $callback){$callback($phpmailer);}}
    if($phpmailer->Mailer==='smtp'){++Synthetic_Mailer::$smtp;return !Synthetic_Mailer::$fail;}
    ++Synthetic_Mailer::$mail;return true;
}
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
    $mask=umask(0077);
    try {
        put_known($dir.'/public/one/two/asset.css','synthetic');
        foreach(['public','public/one','public/one/two'] as $new){check((fileperms($dir.'/'.$new)&0777)===0755,'public directory survives restrictive mask: '.$new);}
        check((fileperms($dir.'/public/one/two/asset.css')&0777)===0644,'public asset mode remains0644');
        mkdir($dir.'/existing-private',0700);put_known($dir.'/existing-private/new/asset.css','synthetic');
        check((fileperms($dir.'/existing-private')&0777)===0700,'existing ancestor permissions preserved');
        put_known($dir.'/private-new/nested/photo','synthetic',0600);
        check((fileperms($dir.'/private-new/nested')&0777)===0700,'private directory remains0700');
        check((fileperms($dir.'/private-new/nested/photo')&0777)===0600,'private file remains0600');
        check(umask()===0077,'directory creation preserves caller umask');
    } finally { umask($mask); }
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
    $phpmailer=new Synthetic_Mailer();$previous=$phpmailer;
    atomic_json($dir.'/mail.json',$policy);check($guard(null,$message)===true&&Synthetic_Mailer::$smtp===1&&Synthetic_Mailer::$mail===0,'approved recipient uses isolated SMTP only');
    check($phpmailer===$previous,'previous global mailer restored');
    $outside['to']=['other@example.test'];check($guard(null,$outside)===false,'SMTP blocks non-roster recipient');
    $open=$policy;$open['recipient_policy']='any';atomic_json($dir.'/mail.json',$open);
    $before=Synthetic_Mailer::$smtp;check($guard(null,$outside)===true&&Synthetic_Mailer::$smtp===$before+1&&Synthetic_Mailer::$mail===0,'open recipients send any address over isolated SMTP');
    $cc['to']=['other@example.test'];check($guard(null,$cc)===false,'open recipients still refuse hidden Bcc');
    $open['recipient_policy']='everyone';atomic_json($dir.'/mail.json',$open);check($guard(null,$outside)===false,'unknown recipient policy fails closed');
    $open['recipient_policy']='any';$open['mode']='capture';atomic_json($dir.'/mail.json',$open);$real=$message;$real['to']=['tester@example.org'];check($guard(null,$real)===false,'open recipients never widen local capture');
    atomic_json($dir.'/mail.json',$policy);
    check($guard(false,$message)===false,'mail guard preserves earlier refusal');
    $policy['encryption']='';atomic_json($dir.'/mail.json',$policy);check($guard(null,$message)===false,'unencrypted SMTP refused');
    file_put_contents($dir.'/mail.json','{broken');check($guard(null,$message)===false,'broken mail policy fails closed');
    $policy['encryption']='ssl';
    foreach(['blocked','missing','malformed','wrong-site','unencrypted'] as $race){
        atomic_json($dir.'/mail.json',$policy);
        Synthetic_Mailer::$before=static function() use($race,$dir,$policy){
            if($race==='missing'){unlink($dir.'/mail.json');return;}
            if($race==='malformed'){file_put_contents($dir.'/mail.json','{broken');return;}
            $changed=$policy;if($race==='blocked'){$changed['mode']='blocked';}elseif($race==='wrong-site'){$changed['site_url']='https://wrong.test';}else{$changed['encryption']='';}atomic_json($dir.'/mail.json',$changed);
        };
        $before=Synthetic_Mailer::$smtp;check($guard(null,$message)===true&&Synthetic_Mailer::$smtp===$before+1&&Synthetic_Mailer::$mail===0,'policy race stays on validated SMTP snapshot: '.$race);
        Synthetic_Mailer::$before=null;check($guard(null,$message)===false,'next send sees changed policy: '.$race);
    }
    atomic_json($dir.'/mail.json',$policy);Synthetic_Mailer::$fail=true;
    check($guard(null,$message)===false&&Synthetic_Mailer::$mail===0,'SMTP failure cannot fall back to PHP mail');
    check($phpmailer===$previous,'failed send restores previous mailer');
    echo $count." safety checks passed.\n";
} finally {
    // Only the random test directory created above; no operator cleanup/reset.
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $item){if($item->isDir()&&!$item->isLink()){rmdir($item->getPathname());}else{unlink($item->getPathname());}}rmdir($dir);
}
