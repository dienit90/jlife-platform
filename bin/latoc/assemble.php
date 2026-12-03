<?php
/** Assemble operator-approved inputs; build tool only. GPL-2.0-or-later. */
declare(strict_types=1);
require __DIR__ . '/installer.php';
try {
    require_ok(count($argv)===5,'Use assemble.php INPUT_DIRECTORY CORE_DIRECTORY PROFILE_JSON NEW_OUTPUT_DIRECTORY');
    [, $input, $core, $profile_file, $output]=$argv;
    $input=directory($input);$core=directory($core);$profile=read_json($profile_file);
    require_ok(!file_exists($output),'Output exists; choose a new build directory.');
    require_ok(($profile['approved_for_this_deployment'] ?? false)===true && is_string($profile['rights_review'] ?? null) && trim($profile['rights_review'])!=='','Separate content/asset rights review is required; software GPL does not grant content rights.');
    require_ok(is_string($profile['version'] ?? null) && is_string($profile['title'] ?? null),'Profile needs version and title.');
    $old=read_json($input.'/manifest.json');
    $plugins=['jlife-studies'=>'jlife-studies.zip','jlife-huddles'=>'jlife-huddles.zip','jlife-challenges'=>'jlife-challenges.zip','jlife-auth'=>'jlife-auth.zip','jlife-scripture'=>'jlife-scripture.zip','polylang'=>'polylang.3.9.2.zip'];
    $names=array_unique(array_merge(array_values($plugins),$profile['seed_scripts'],$profile['reading_plans'],$profile['support_files'] ?? []));
    foreach($names as $name) { require_ok(basename($name)===$name && isset($old['files'][$name]) && hash_equals($old['files'][$name],hash_file('sha256',$input.'/'.$name)),'Unpinned or changed input.'); }
    foreach($plugins as $name=>$zip) { zip_files($input.'/'.$zip,$name); }
    require_ok(mkdir($output,0755,true),'Cannot create build directory.');
    foreach($names as $name) { copy($input.'/'.$name,$output.'/'.$name); }
    atomic_json($output.'/profile.json',$profile);
    $repo=dirname(__DIR__,2);
    foreach(['LICENSE','THIRD_PARTY_NOTICES.md'] as $notice) { copy($repo.'/'.$notice,$output.'/'.$notice); }
    $files=inventory($output);$manifest=['format'=>1,'installer_version'=>LATOC_INSTALLER_VERSION,'application_commit'=>$old['commit'],'core_version'=>$profile['core_version'],'core_sha256'=>tree_hash(inventory($core)),'plugins'=>$plugins,'files'=>$files];
    atomic_json($output.'/manifest.json',$manifest);
    echo 'Bundle assembled. Pin manifest SHA256: '.hash_file('sha256',$output.'/manifest.json')."\n";
} catch(Throwable $e) { fwrite(STDERR,'Refused: '.$e->getMessage()."\n");exit(1); }
