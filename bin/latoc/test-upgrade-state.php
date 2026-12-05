<?php
/** CI helper: fingerprint a disposable installation (hashes/counts only). GPL-2.0-or-later. */
declare(strict_types=1);
require __DIR__ . '/installer.php';
$c = load_configuration($argv[1] ?? '');
$uploads = $c['root'] . '/wp-content/uploads';
$backups = array_values(array_diff(scandir($c['backups']), ['.', '..']));
echo json_encode([
    'config' => hash_file('sha256', $c['_file']),
    'journal' => hash_file('sha256', $c['state'] . '/installation.json'),
    'code' => tree_hash(inventory($c['root'], ['wp-content/uploads'])),
    'uploads' => is_dir($uploads) ? tree_hash(inventory($uploads)) : null,
    'photos' => tree_hash(inventory($c['photos'])),
    'mail' => hash_file('sha256', $c['mail_file']),
    'backups' => $backups,
    'maintenance' => is_file($c['state'] . '/maintenance'),
    'data' => data_fingerprint($c),
    'schema' => installed_schema($c),
], JSON_UNESCAPED_SLASHES) . "\n";
