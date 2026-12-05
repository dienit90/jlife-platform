<?php
/** Assemble operator-approved inputs; build tool only. GPL-2.0-or-later. */
declare(strict_types=1);
require __DIR__ . '/installer.php';
try {
    require_ok(count($argv)===5,'Use assemble.php INPUT_DIRECTORY CORE_DIRECTORY PROFILE_JSON NEW_OUTPUT_DIRECTORY');
    [, $input, $core, $profile_file, $output]=$argv;
    $input=directory($input);$core=directory($core);$profile=read_json($profile_file);
    $sha=assemble_bundle($input,$core,$profile,$output,dirname(__DIR__,2));
    echo 'Bundle assembled. Pin manifest SHA256: '.$sha."\n";
} catch(Throwable $e) { fwrite(STDERR,'Refused: '.$e->getMessage()."\n");exit(1); }
