<?php
declare(strict_types=1);

require_once __DIR__.'/media_capture_synthetic_fixture.php';

function smokeUsage(): void
{
    fwrite(STDERR,"Usage: php tests/generate_media_capture_smoke_archive.php /absolute/outside/repository/archive.zip [recording-name] [source-id]\n");
}

$output=$argv[1]??'';
if ($output==='' || $output[0]!=='/' || strpos($output,"\0")!==false || strlen($output)>4096) {
    smokeUsage(); exit(2);
}
$parent=realpath(dirname($output));
if ($parent===false || !is_dir($parent) || is_link(dirname($output))) {
    fwrite(STDERR,"Output parent must already exist and must not be a symlink.\n"); exit(2);
}
$repository=realpath(dirname(__DIR__));
$resolvedOutput=$parent.DIRECTORY_SEPARATOR.basename($output);
if ($repository!==false && ($resolvedOutput===$repository || strpos($resolvedOutput,$repository.DIRECTORY_SEPARATOR)===0)) {
    fwrite(STDERR,"Output archive must be outside the repository.\n"); exit(2);
}
$parentStat=@lstat($parent);
if (!is_array($parentStat) || ($parentStat['mode']&0170000)!==0040000 || ($parentStat['mode']&0022)!==0) {
    fwrite(STDERR,"Output parent must not be group/world writable.\n"); exit(2);
}
if (file_exists($resolvedOutput) || is_link($resolvedOutput)) {
    fwrite(STDERR,"Output path already exists; archives are exclusive and never overwritten.\n"); exit(2);
}
$recordingName=$argv[2]??('Smoke Recording '.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)));
$sourceId=$argv[3]??(string)random_int(1000000000,1999999999);
if (!preg_match('/^[0-9]{1,10}$/D',$sourceId) || (int)$sourceId<1 || (int)$sourceId>2147483647) {
    fwrite(STDERR,"Source recording ID must be a positive signed MariaDB INT (1–2147483647).\n"); exit(2);
}
$scratch=sys_get_temp_dir().'/orchestrator-media-smoke-'.bin2hex(random_bytes(12));
if (!mkdir($scratch,0700)) { fwrite(STDERR,"Unable to create private synthetic workspace.\n"); exit(1); }
try {
    $result=mediaFixtureBuildArchive($scratch.'/sounds',$resolvedOutput,$recordingName,$sourceId,
        'synthetic-smoke-'.bin2hex(random_bytes(6)));
    printf("Archive: %s\n",basename($result['path']));
    printf("SHA-256: %s\n",hash_file('sha256',$result['path']));
    printf("Recording: %s\n",$result['recording_name']);
    printf("Source recording ID: %s\n",$result['source_recording_id']);
} finally {
    $remove=function(string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) { @unlink($path); return; }
        if (!is_dir($path)) { return; }
        foreach (scandir($path)?:[] as $entry) {
            if ($entry!=='.' && $entry!=='..') { $remove($path.DIRECTORY_SEPARATOR.$entry); }
        }
        @rmdir($path);
    };
    $remove($scratch);
}
